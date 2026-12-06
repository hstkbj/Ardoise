<?php

namespace Tests\Feature;

use App\Models\Tenant\AcademicYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenantSchool;
use Tests\TestCase;

/** Les codes parents expirent quand l'école change d'année scolaire active. */
class ParentCodeYearExpiryTest extends TestCase
{
    use InteractsWithTenantSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchool();
    }

    protected function tearDown(): void
    {
        $this->tearDownSchool();
        parent::tearDown();
    }

    public function test_activating_a_new_year_expires_parent_codes(): void
    {
        $data = $this->seedSchoolData();
        $code = $data['parent_code'];
        $this->codeToken($code); // le code fonctionne avant le changement

        $next = $this->inSchool(fn () => AcademicYear::create([
            'name' => '2099-2100', 'starts_on' => '2099-09-01', 'ends_on' => '2100-06-30',
            'period_type' => 'trimester', 'status' => 'upcoming',
        ]));

        $this->as($this->tokenFor())
            ->postJson('/api/v1/academic-years/'.$next->id.'/set_active')
            ->assertOk()
            ->assertJsonPath('meta.parent_codes_expired', 1);

        $this->flushHeaders();
        $this->postJson('/api/v1/parent/login', ['code' => $code])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
        $this->assertStringContainsString('expiré', $this->postJson('/api/v1/parent/login', ['code' => $code])->json('errors.code.0'));

        // L'établissement peut en redonner un nouveau
        $parent = $this->inSchool(fn () => \App\Models\Tenant\ParentProfile::first());
        $this->assertNull($parent->access_code);
        $fresh = $this->inSchool(fn () => app(\App\Services\ParentAccessService::class)->issue(\App\Models\Tenant\ParentProfile::first()));
        $this->assertNotSame($code, $fresh);
        $this->codeToken($fresh);
    }

    public function test_reactivating_the_current_year_keeps_codes(): void
    {
        $code = $this->seedSchoolData()['parent_code'];
        $current = $this->inSchool(fn () => AcademicYear::current());

        $this->as($this->tokenFor())
            ->postJson('/api/v1/academic-years/'.$current->id.'/set_active')
            ->assertOk()
            ->assertJsonPath('meta.parent_codes_expired', 0);

        $this->codeToken($code);
    }
}
