<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The version from VERSION.md is shown in the header, next to the logo.
 */
class VersionInHeaderTest extends TestCase
{
    use RefreshDatabase;

    private function versionLabel(): string
    {
        return 'title="'.config('app.name').' version" style="margin-inline-start: 0.5rem; font-size: 0.75rem; line-height: 1rem; color: #6b7280; white-space: nowrap;">'.config('app.version').'</span>';
    }

    public function test_the_version_is_read_from_version_md(): void
    {
        $this->assertSame(trim(file_get_contents(base_path('VERSION.md'))), config('app.version'));
        $this->assertMatchesRegularExpression('/^v\d+\.\d+\.\d+$/', config('app.version'));
    }

    public function test_the_tenant_admin_header_shows_the_version(): void
    {
        $owner = $this->userWithRole(Role::Owner, Business::factory()->create());

        $this->actingAs($owner)->get('/admin')->assertOk()->assertSee($this->versionLabel(), false);
    }

    public function test_the_platform_header_shows_the_version(): void
    {
        $this->actingAs($this->platformUser())->get('/platform')->assertOk()->assertSee($this->versionLabel(), false);
    }
}
