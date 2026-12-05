<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MaterialStorageTest extends TenantApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('classes', function (Blueprint $table) {
            $table->text('materials')->nullable();
        });
    }

    public function test_storage_totals_count_only_this_organizations_uploaded_files_largest_first(): void
    {
        $readingClass = $this->classWithMaterials($this->tenantId, 'Reading', [
            ['title' => 'Worksheet', 'type' => 'pdf', 'fileKey' => 'tenants/1/a.pdf', 'fileName' => 'a.pdf', 'size' => 3_000],
            ['title' => 'Lesson video', 'type' => 'video', 'url' => 'https://www.youtube.com/embed/dQw4w9WgXcQ'],
            ['title' => 'Unit quiz', 'type' => 'quiz'],
        ]);
        $speakingClass = $this->classWithMaterials($this->tenantId, 'Speaking', [
            ['title' => 'Slides', 'type' => 'document', 'fileKey' => 'tenants/1/b.pptx', 'fileName' => 'b.pptx', 'size' => 9_000],
        ]);
        $this->classWithMaterials($this->otherTenantId, 'Other school', [
            ['title' => 'Not ours', 'type' => 'pdf', 'fileKey' => 'tenants/2/c.pdf', 'fileName' => 'c.pdf', 'size' => 50_000],
        ]);

        $this->withHeaders($this->signedInAs($this->staffMember('admin')))
            ->getJson('/api/admin/material-storage')
            ->assertOk()
            ->assertJsonPath('total_bytes', 12_000)
            ->assertJsonPath('file_count', 2)
            ->assertJsonPath('max_file_bytes', 10 * 1024 * 1024)
            ->assertJsonPath('largest_files.0.title', 'Slides')
            ->assertJsonPath('largest_files.0.class_id', $speakingClass)
            ->assertJsonPath('largest_files.0.class_name', 'Speaking')
            ->assertJsonPath('largest_files.1.class_id', $readingClass)
            ->assertJsonCount(2, 'largest_files');
    }

    public function test_an_organization_without_uploads_uses_no_storage(): void
    {
        $this->classWithMaterials($this->tenantId, 'Links only', [['title' => 'Website', 'type' => 'link', 'url' => 'https://example.com']]);

        $this->withHeaders($this->signedInAs($this->staffMember('owner')))
            ->getJson('/api/admin/material-storage')
            ->assertOk()
            ->assertJson(['total_bytes' => 0, 'file_count' => 0, 'largest_files' => []]);
    }

    public function test_teachers_cannot_see_storage_usage(): void
    {
        $this->withHeaders($this->signedInAs($this->staffMember('teacher')))
            ->getJson('/api/admin/material-storage')
            ->assertForbidden();
    }

    /**
     * @param  list<array<string, mixed>>  $materials
     */
    private function classWithMaterials(int $tenantId, string $className, array $materials): int
    {
        $classId = $this->classInTenant($tenantId, $className);
        DB::table('classes')->where('id', $classId)->update(['materials' => json_encode($materials)]);

        return $classId;
    }
}
