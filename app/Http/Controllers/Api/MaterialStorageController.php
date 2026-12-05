<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * How much uploaded-material storage this organization uses, so staff can see what to clean up.
 * Totals come from the sizes saved with each material, so no storage requests are made.
 */
class MaterialStorageController extends Controller
{
    private const LARGEST_FILES = 10;

    public function index(Request $request): JsonResponse
    {
        $tenantId = $request->attributes->get('tenant')->id;

        $classes = DB::table('classes')
            ->join('courses', 'classes.course_id', '=', 'courses.id')
            ->where('courses.tenant_id', $tenantId)
            ->whereNotNull('classes.materials')
            ->select(['classes.id', 'classes.class_name', 'classes.materials', 'courses.title as course_title'])
            ->get();

        $files = $classes->flatMap(fn (object $class) => collect(json_decode($class->materials ?: '[]', true) ?: [])
            ->filter(fn ($material): bool => is_array($material) && ! empty($material['fileKey']))
            ->map(fn (array $material): array => [
                'class_id' => (int) $class->id,
                'class_name' => $class->class_name,
                'course_title' => $class->course_title,
                'title' => $material['title'] ?? 'Material',
                'file_name' => $material['fileName'] ?? basename($material['fileKey']),
                'type' => $material['type'] ?? null,
                'size' => (int) ($material['size'] ?? 0),
            ]));

        return response()->json([
            'total_bytes' => $files->sum('size'),
            'file_count' => $files->count(),
            'max_file_bytes' => ClassMaterialUploadController::MAX_BYTES,
            'largest_files' => $files->sortByDesc('size')->take(self::LARGEST_FILES)->values(),
        ]);
    }
}
