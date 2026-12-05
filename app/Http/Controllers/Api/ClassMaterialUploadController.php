<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Uploaded class materials live in the private R2 bucket. The browser uploads each file straight to
 * R2 with a short-lived signed link from this controller, then saves the material on the class with
 * the file's key, which updateClass checks with verifiedNewFile() before storing it.
 */
class ClassMaterialUploadController extends Controller
{
    public const DISK = 'r2';

    public const MAX_MEGABYTES = 10;

    public const MAX_BYTES = self::MAX_MEGABYTES * 1024 * 1024;

    private const UPLOAD_LINK_MINUTES = 10;

    /**
     * Allowed file extensions, with the content type each must be uploaded as and the material type it becomes.
     *
     * @var array<string, array{mime: string, type: string}>
     */
    public const ALLOWED_FILES = [
        'pdf' => ['mime' => 'application/pdf', 'type' => 'pdf'],
        'jpg' => ['mime' => 'image/jpeg', 'type' => 'image'],
        'jpeg' => ['mime' => 'image/jpeg', 'type' => 'image'],
        'png' => ['mime' => 'image/png', 'type' => 'image'],
        'webp' => ['mime' => 'image/webp', 'type' => 'image'],
        'doc' => ['mime' => 'application/msword', 'type' => 'document'],
        'docx' => ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'type' => 'document'],
        'ppt' => ['mime' => 'application/vnd.ms-powerpoint', 'type' => 'document'],
        'pptx' => ['mime' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'type' => 'document'],
    ];

    /**
     * A signed link the browser can PUT one file to. Upload links only sign the bucket and key (S3
     * signing never covers Content-Type or Content-Length, and R2 has no POST policy), so the real
     * size is checked in verifiedNewFile() when the material is saved, and view links force the
     * content type from the extension.
     */
    public function store(Request $request, int $classId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $className = $this->tenantClassName($classId, $tenant->id);
        if ($className === null) {
            return response()->json(['message' => 'Class not found in this organization.'], 404);
        }

        $data = $request->validate([
            'file_name' => ['required', 'string', 'max:255'],
            'size' => ['required', 'integer', 'min:1', 'max:'.self::MAX_BYTES],
        ], [
            'size.max' => self::tooLargeMessage(),
        ]);

        $extension = strtolower(pathinfo($data['file_name'], PATHINFO_EXTENSION));
        $allowed = self::ALLOWED_FILES[$extension] ?? null;
        if (! $allowed) {
            throw ValidationException::withMessages(['file_name' => ['Upload a PDF, JPG, PNG, WebP, Word or PowerPoint file.']]);
        }

        $baseName = Str::slug(pathinfo($data['file_name'], PATHINFO_FILENAME)) ?: 'file';
        $fileKey = self::keyPrefix(self::tenantFolder($tenant), $classId, $className).Str::uuid()->toString().'-'.Str::limit($baseName, 80, '').'.'.$extension;

        $upload = Storage::disk(self::DISK)->temporaryUploadUrl($fileKey, now()->addMinutes(self::UPLOAD_LINK_MINUTES), [
            'ContentType' => $allowed['mime'],
        ]);

        return response()->json([
            'upload_url' => $upload['url'],
            'headers' => ['Content-Type' => $allowed['mime']],
            'file_key' => $fileKey,
            'type' => $allowed['type'],
        ]);
    }

    /**
     * The organization's folder: its slug, which is unique and what staff sign in with.
     */
    public static function tenantFolder(object $tenant): string
    {
        return Str::slug((string) $tenant->slug) ?: 'tenant-'.$tenant->id;
    }

    /**
     * Where new uploads for a class go, e.g. tenants/lingofy/classes/6-english-basics/materials/.
     * The class ID keeps the folder unique; the name only makes the bucket readable.
     */
    public static function keyPrefix(string $tenantFolder, int $classId, string $className): string
    {
        $classFolder = rtrim($classId.'-'.Str::limit(Str::slug($className), 60, ''), '-');

        return "tenants/{$tenantFolder}/classes/{$classFolder}/materials/";
    }

    /**
     * The trusted details of a newly uploaded file, or a validation error when the key isn't in this
     * organization's folder for this class ID, the file never arrived, or it is too large. Only the ID part
     * of the class folder is checked, so renaming a class doesn't break files uploaded under its old name.
     *
     * @return array{fileKey: string, fileName: string, type: string, mimeType: string, size: int}
     */
    public static function verifiedNewFile(string $fileKey, string $tenantFolder, int $classId): array
    {
        $extension = strtolower(pathinfo($fileKey, PATHINFO_EXTENSION));
        $allowed = self::ALLOWED_FILES[$extension] ?? null;
        $belongsToClass = preg_match('#^tenants/'.preg_quote($tenantFolder, '#').'/classes/'.$classId.'(-[a-z0-9-]+)?/materials/[^/]+$#', $fileKey) === 1;

        if (! $belongsToClass || str_contains($fileKey, '..') || ! $allowed) {
            throw ValidationException::withMessages(['materials' => ['An uploaded file doesn\'t belong to this class.']]);
        }

        $disk = Storage::disk(self::DISK);
        if (! $disk->exists($fileKey)) {
            throw ValidationException::withMessages(['materials' => ['An uploaded file is missing. Upload it again.']]);
        }

        $size = $disk->size($fileKey);
        if ($size > self::MAX_BYTES) {
            $disk->delete($fileKey);

            throw ValidationException::withMessages(['materials' => [self::tooLargeMessage()]]);
        }

        return [
            'fileKey' => $fileKey,
            'fileName' => substr(basename($fileKey), 37) ?: basename($fileKey),
            'type' => $allowed['type'],
            'mimeType' => $allowed['mime'],
            'size' => $size,
        ];
    }

    private static function tooLargeMessage(): string
    {
        return 'Files can be up to '.self::MAX_MEGABYTES.' MB.';
    }

    /**
     * The class's name when it belongs to this organization, or null.
     */
    private function tenantClassName(int $classId, int $tenantId): ?string
    {
        return DB::table('classes')
            ->where('id', $classId)
            ->whereIn('course_id', DB::table('courses')->select('id')->where('tenant_id', $tenantId))
            ->value('class_name');
    }
}
