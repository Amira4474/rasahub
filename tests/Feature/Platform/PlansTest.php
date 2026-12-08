<?php

namespace Tests\Feature\Platform;

use App\Enums\Plan;
use App\Enums\Role;
use App\Filament\Resources\Branches\BranchResource;
use App\Filament\Resources\Branches\Pages\CreateBranch;
use App\Filament\Resources\Terminals\TerminalResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Branch;
use App\Models\Business;
use App\Tenancy\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlansTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_each_plan_has_its_limits_and_features(): void
    {
        $this->assertSame(1, Plan::Starter->limit('branches'));
        $this->assertSame(2, Plan::Starter->limit('terminals'));
        $this->assertSame(5, Plan::Starter->limit('staff'));
        $this->assertSame(5, Plan::Growth->limit('branches'));
        $this->assertNull(Plan::Growth->limit('staff'));
        $this->assertNull(Plan::Enterprise->limit('branches'));

        $this->assertFalse(Plan::Starter->includes('multiple_branches'));
        $this->assertTrue(Plan::Growth->includes('multiple_branches'));
        $this->assertFalse(Plan::Growth->includes('inventory'));
        $this->assertTrue(Plan::Enterprise->includes('inventory'));

        // Every plan named in the configuration is a real plan.
        foreach ([...config('plans.limits'), ...config('plans.features')] as $entry) {
            foreach (array_is_list($entry['plans']) ? $entry['plans'] : array_keys($entry['plans']) as $plan) {
                $this->assertNotNull(Plan::tryFrom($plan));
            }
        }
    }

    public function test_the_plans_page_compares_the_plans(): void
    {
        Business::factory()->onPlan(Plan::Growth)->count(2)->create();

        $this->actingAs($this->platformUser(Role::PlatformSupport));

        $this->get('/platform/plans')
            ->assertOk()
            ->assertSeeInOrder(['Starter', 'Growth', 'Enterprise'])
            ->assertSee('2 tenants')
            ->assertSee('Branches')
            ->assertSee('Unlimited')
            ->assertSee('More than one branch')
            ->assertSee('Dedicated account manager');
    }

    public function test_tenant_users_cannot_open_the_plans_page(): void
    {
        $business = Business::factory()->create();

        $this->actingAs($this->userWithRole(Role::Owner, $business));

        $this->get('/platform/plans')->assertForbidden();
    }

    public function test_a_starter_tenant_cannot_add_a_second_branch(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $business = Business::factory()->create();
        $owner = $this->userWithRole(Role::Owner, $business);

        $this->actingAs($owner);

        $this->assertTrue(BranchResource::canCreate());
        $this->get('/admin/branches/create')->assertOk();

        $this->branchIn($business);

        $this->assertFalse(BranchResource::canCreate());
        $this->get('/admin/branches/create')->assertForbidden();
        $this->get('/admin/branches')->assertOk()->assertSee('The Starter plan allows 1 branch');
    }

    public function test_the_limit_is_checked_again_when_saving(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $business = Business::factory()->create();

        $this->actingAs($this->userWithRole(Role::Owner, $business));

        // The page was opened with room for one, which was then used up.
        $page = Livewire::test(CreateBranch::class)->fillForm(['name' => 'Second', 'code' => 'B2']);

        $this->branchIn($business);

        $page->call('create')->assertForbidden();

        $this->assertSame(1, $business->run(fn (): int => Branch::count()));
    }

    public function test_changing_plan_lifts_the_limit(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $business = Business::factory()->create();
        $this->branchIn($business);

        $this->actingAs($this->userWithRole(Role::Owner, $business));
        $this->assertFalse(BranchResource::canCreate());

        // As on the next request, when the business is loaded afresh.
        $business->subscription->update(['plan' => Plan::Growth]);
        app(TenantContext::class)->business()->unsetRelation('subscription');

        $this->assertTrue(BranchResource::canCreate());
    }

    public function test_terminals_and_staff_are_limited_on_starter_too(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $business = Business::factory()->create();
        $branch = $this->branchIn($business);

        // The owner is the first of five staff accounts.
        $this->actingAs($this->userWithRole(Role::Owner, $business));

        $this->terminalIn($business, $branch);
        $this->assertTrue(TerminalResource::canCreate());
        $this->terminalIn($business, $branch);
        $this->assertFalse(TerminalResource::canCreate());

        foreach (range(1, 3) as $i) {
            $this->userWithRole(Role::Cashier, $business);
        }
        $this->assertTrue(UserResource::canCreate());
        $this->userWithRole(Role::Cashier, $business);
        $this->assertFalse(UserResource::canCreate());
    }

    public function test_super_impose_does_not_get_round_the_limit(): void
    {
        $business = Business::factory()->create();
        $this->branchIn($business);

        $this->superImpose($this->platformUser(Role::PlatformAdmin), $business);

        $this->get('/admin/branches/create')->assertForbidden();
    }
}
