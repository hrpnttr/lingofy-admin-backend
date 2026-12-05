<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ClassMaterialUploadController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

class ClassMaterialUploadTest extends TenantApiTestCase
{
    private int $classId;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('classes', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->text('materials')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
        Schema::create('quizzes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id');
            $table->foreignId('class_id');
            $table->text('contens')->nullable();
        });

        $disk = Storage::fake(ClassMaterialUploadController::DISK);
        $disk->buildTemporaryUploadUrlsUsing(fn (string $path) => ['url' => "https://r2.test/upload/{$path}", 'headers' => []]);
        $disk->buildTemporaryUrlsUsing(fn (string $path) => "https://r2.test/view/{$path}");

        $this->classId = $this->classInTenant($this->tenantId);
        $this->headers = $this->signedInAs($this->staffMember('admin'));
    }

    public function test_staff_get_an_upload_link_in_a_folder_named_after_the_organization_and_class(): void
    {
        $response = $this->withHeaders($this->headers)
            ->postJson("/api/admin/classes/{$this->classId}/material-uploads", ['file_name' => 'Unit 1 Reading.PDF', 'size' => 1024])
            ->assertOk()
            ->assertJsonPath('type', 'pdf')
            ->assertJsonPath('headers.Content-Type', 'application/pdf');

        $prefix = "tenants/lingofy/classes/{$this->classId}-english-beginner-class/materials/";
        $this->assertMatchesRegularExpression('#^'.preg_quote($prefix, '#').'[0-9a-f-]{36}-unit-1-reading\.pdf$#', $response->json('file_key'));
        $this->assertSame('https://r2.test/upload/'.$response->json('file_key'), $response->json('upload_url'));
    }

    public function test_upload_links_are_refused_for_other_file_types_large_files_and_other_organizations(): void
    {
        $url = "/api/admin/classes/{$this->classId}/material-uploads";

        $this->withHeaders($this->headers)->postJson($url, ['file_name' => 'setup.exe', 'size' => 1024])->assertJsonValidationErrors('file_name');
        $this->withHeaders($this->headers)->postJson($url, ['file_name' => 'big.pdf', 'size' => 10 * 1024 * 1024 + 1])
            ->assertJsonValidationErrors(['size' => 'Files can be up to 10 MB.']);
        $this->withHeaders($this->headers)->postJson($url, ['file_name' => 'exactly-10mb.pdf', 'size' => 10 * 1024 * 1024])->assertOk();

        $otherClassId = $this->classInTenant($this->otherTenantId);
        $this->withHeaders($this->headers)->postJson("/api/admin/classes/{$otherClassId}/material-uploads", ['file_name' => 'a.pdf', 'size' => 10])->assertNotFound();
    }

    public function test_teachers_cannot_upload_class_materials(): void
    {
        $this->withHeaders($this->signedInAs($this->staffMember('teacher')))
            ->postJson("/api/admin/classes/{$this->classId}/material-uploads", ['file_name' => 'a.pdf', 'size' => 10])
            ->assertForbidden();
    }

    public function test_an_uploaded_file_is_saved_with_details_from_storage_not_the_browser(): void
    {
        $fileKey = $this->uploadedFile('worksheet.docx', 2048);

        $response = $this->saveMaterials([
            ['title' => 'Worksheet', 'type' => 'link', 'fileKey' => $fileKey, 'fileName' => 'fake.exe', 'url' => 'https://evil.test/x'],
        ])->assertOk();

        $saved = json_decode(DB::table('classes')->where('id', $this->classId)->value('materials'), true)[0];
        $this->assertSame([
            'title' => 'Worksheet',
            'fileKey' => $fileKey,
            'fileName' => 'worksheet.docx',
            'type' => 'document',
            'mimeType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'size' => 2048,
        ], $saved);
        $response->assertJsonPath('class.materials.0.url', "https://r2.test/view/{$fileKey}");
    }

    public function test_a_file_from_another_class_organization_or_one_never_uploaded_is_refused(): void
    {
        $otherClassId = $this->classInTenant($this->tenantId, 'Another class');
        $refused = [
            'another class' => ClassMaterialUploadController::keyPrefix('lingofy', $otherClassId, 'Another class'),
            'a class whose ID starts the same' => "tenants/lingofy/classes/{$this->classId}1-english-beginner-class/materials/",
            'another organization' => "tenants/other/classes/{$this->classId}-english-beginner-class/materials/",
        ];

        foreach ($refused as $case => $prefix) {
            $fileKey = $prefix.'11111111-1111-1111-1111-111111111111-notes.pdf';
            Storage::disk(ClassMaterialUploadController::DISK)->put($fileKey, 'pdf');

            $this->saveMaterials([['title' => 'Stolen', 'type' => 'pdf', 'fileKey' => $fileKey]])
                ->assertJsonValidationErrors(['materials' => 'An uploaded file doesn\'t belong to this class.'], 'errors', $case);
        }

        $neverUploaded = ClassMaterialUploadController::keyPrefix('lingofy', $this->classId, 'English Beginner Class').'22222222-2222-2222-2222-222222222222-missing.pdf';
        $this->saveMaterials([['title' => 'Missing', 'type' => 'pdf', 'fileKey' => $neverUploaded]])->assertJsonValidationErrors('materials');
    }

    public function test_a_file_uploaded_before_the_class_was_renamed_can_still_be_saved(): void
    {
        $fileKey = ClassMaterialUploadController::keyPrefix('lingofy', $this->classId, 'Old class name').'33333333-3333-3333-3333-333333333333-notes.pdf';
        Storage::disk(ClassMaterialUploadController::DISK)->put($fileKey, 'pdf');
        DB::table('classes')->where('id', $this->classId)->update(['class_name' => 'New class name']);

        $this->saveMaterials([['title' => 'Notes', 'type' => 'pdf', 'fileKey' => $fileKey]])->assertOk();
    }

    public function test_a_file_over_the_limit_is_refused_and_deleted(): void
    {
        $fileKey = $this->uploadedFile('huge.pdf', ClassMaterialUploadController::MAX_BYTES + 1);

        $this->saveMaterials([['title' => 'Huge', 'type' => 'pdf', 'fileKey' => $fileKey]])->assertJsonValidationErrors('materials');

        Storage::disk(ClassMaterialUploadController::DISK)->assertMissing($fileKey);
    }

    public function test_removing_a_material_deletes_its_file_and_keeps_the_others(): void
    {
        $keep = $this->uploadedFile('keep.png', 10);
        $remove = $this->uploadedFile('remove.pdf', 10);
        $this->saveMaterials([
            ['title' => 'Keep', 'type' => 'image', 'fileKey' => $keep],
            ['title' => 'Remove', 'type' => 'pdf', 'fileKey' => $remove],
        ])->assertOk();

        $this->saveMaterials([['title' => 'Keep', 'type' => 'image', 'fileKey' => $keep]])->assertOk();

        Storage::disk(ClassMaterialUploadController::DISK)->assertExists($keep);
        Storage::disk(ClassMaterialUploadController::DISK)->assertMissing($remove);
    }

    public function test_links_still_work_and_pictures_or_documents_need_an_uploaded_file(): void
    {
        $this->saveMaterials([['title' => 'Lesson video', 'type' => 'video', 'url' => 'https://www.youtube.com/embed/dQw4w9WgXcQ']])
            ->assertOk()
            ->assertJsonPath('class.materials.0.url', 'https://www.youtube.com/embed/dQw4w9WgXcQ');

        $this->saveMaterials([['title' => 'Picture', 'type' => 'image', 'url' => 'https://example.com/a.png']])->assertUnprocessable();
    }

    private function uploadedFile(string $name, int $size): string
    {
        $fileKey = ClassMaterialUploadController::keyPrefix('lingofy', $this->classId, 'English Beginner Class').fake()->uuid().'-'.$name;
        Storage::disk(ClassMaterialUploadController::DISK)->put($fileKey, str_repeat('x', $size));

        return $fileKey;
    }

    /**
     * @param  list<array<string, mixed>>  $materials
     */
    private function saveMaterials(array $materials): TestResponse
    {
        return $this->withHeaders($this->headers)->patchJson("/api/admin/classes/{$this->classId}", ['materials' => $materials]);
    }
}
