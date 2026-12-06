<?php

namespace Tests\Feature;

use App\Models\Central\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenantSchool;
use Tests\TestCase;

/** Le super admin parcourt et exporte la base d'une école, en lecture seule et sans secrets. */
class TenantDatabaseExplorerTest extends TestCase
{
    use InteractsWithTenantSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchool();
        $this->seedSchoolData();
    }

    protected function tearDown(): void
    {
        $this->tearDownSchool();
        parent::tearDown();
    }

    protected function platform(): PlatformAdmin
    {
        return PlatformAdmin::create(['name' => 'Platform', 'email' => 'p@example.test', 'password' => 'platform-test-password']);
    }

    public function test_it_requires_a_platform_admin(): void
    {
        $this->getJson('/api/v1/platform/tenants/'.$this->tenant->id.'/database')->assertUnauthorized();
    }

    public function test_it_lists_tables_and_hides_internal_ones(): void
    {
        $names = collect($this->actingAs($this->platform(), 'platform')
            ->getJson('/api/v1/platform/tenants/'.$this->tenant->id.'/database')
            ->assertOk()->json('data'))->pluck('name');

        $this->assertTrue($names->contains('students'));
        $this->assertFalse($names->contains('sessions'));
        $this->assertFalse($names->contains('personal_access_tokens'));
    }

    public function test_it_masks_secret_columns(): void
    {
        $rows = $this->actingAs($this->platform(), 'platform')
            ->getJson('/api/v1/platform/tenants/'.$this->tenant->id.'/database/users')
            ->assertOk()->json('data.rows');

        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertSame('[masqué]', $row['password']);
        }
    }

    public function test_unknown_table_is_404_and_exports_work(): void
    {
        $this->actingAs($this->platform(), 'platform');
        $base = '/api/v1/platform/tenants/'.$this->tenant->id.'/database';

        $this->getJson($base.'/inexistante')->assertNotFound();
        $this->get($base.'/students/export')->assertOk()->assertHeader('content-disposition');
        $this->get($base.'/export')->assertOk();
    }
}
