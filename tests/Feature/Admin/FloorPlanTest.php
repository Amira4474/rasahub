<?php

namespace Tests\Feature\Admin;

use App\Enums\Plan;
use App\Enums\Role;
use App\Enums\TableShape;
use App\Filament\Resources\Branches\Pages\EditBranch;
use App\Filament\Resources\FloorAreas\FloorAreaResource;
use App\Filament\Resources\FloorAreas\Pages\CreateFloorArea;
use App\Filament\Resources\FloorAreas\Pages\EditFloorArea;
use App\Filament\Resources\FloorAreas\Pages\FloorPlan;
use App\Filament\Resources\FloorAreas\RelationManagers\TablesRelationManager;
use App\Models\Branch;
use App\Models\Business;
use App\Models\DiningTable;
use App\Models\FloorArea;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FloorPlanTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['timezone' => 'Asia/Kuala_Lumpur']);
        $this->branch = $this->branchIn($this->business, ['name' => 'Bangsar']);
    }

    private function in(callable $callback): mixed
    {
        return $this->business->run($callback);
    }

    public function test_a_manager_builds_an_area_with_tables(): void
    {
        $this->actingAs($this->userWithRole(Role::Manager, $this->business, [$this->branch]));

        Livewire::test(CreateFloorArea::class)
            ->fillForm(['branch_id' => $this->branch->id, 'name' => 'Patio'])
            ->call('create')
            ->assertHasNoFormErrors();

        $area = $this->in(fn () => FloorArea::sole());

        Livewire::test(TablesRelationManager::class, ['ownerRecord' => $area, 'pageClass' => EditFloorArea::class])
            ->callTableAction('create', data: ['name' => 'T1', 'seats' => 2, 'shape' => TableShape::Round->value])
            ->assertHasNoTableActionErrors()
            ->callTableAction('create', data: ['name' => 'T2', 'seats' => 6, 'shape' => TableShape::Rectangle->value])
            ->assertHasNoTableActionErrors()
            // Names are unique within the area.
            ->callTableAction('create', data: ['name' => 'T1', 'seats' => 4, 'shape' => TableShape::Square->value])
            ->assertHasTableActionErrors(['name']);

        $tables = $this->in(fn () => DiningTable::orderBy('id')->get());

        $this->assertSame(['T1', 'T2'], $tables->pluck('name')->all());
        $this->assertSame(TableShape::Round, $tables[0]->shape);
        // New tables are placed apart from each other.
        $this->assertNotSame([$tables[0]->pos_x, $tables[0]->pos_y], [$tables[1]->pos_x, $tables[1]->pos_y]);
    }

    public function test_tables_are_dragged_into_place_on_the_floor_plan(): void
    {
        [$area, $table, $elsewhere] = $this->in(fn () => [
            $area = FloorArea::factory()->create(['branch_id' => $this->branch->id]),
            DiningTable::factory()->create(['floor_area_id' => $area->id, 'name' => 'T1']),
            DiningTable::factory()->create(['floor_area_id' => FloorArea::factory()->create(['branch_id' => $this->branch->id])->id]),
        ]);

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        $this->get(FloorAreaResource::getUrl('plan', ['record' => $area]))->assertOk()->assertSee('Save layout');

        Livewire::test(FloorPlan::class, ['record' => $area->id])
            ->call('savePositions', [
                $table->id => ['x' => 40, 'y' => 250],
                // A table of another area is not moved from here.
                $elsewhere->id => ['x' => 70, 'y' => 70],
            ])
            ->assertNotified('Layout saved');

        $this->assertSame([40, 100], $this->in(fn () => [$table->fresh()->pos_x, $table->fresh()->pos_y]));
        $this->assertSame([0, 0], $this->in(fn () => [$elsewhere->fresh()->pos_x, $elsewhere->fresh()->pos_y]));
    }

    public function test_a_supervisor_sees_the_layout_of_their_branch_only_and_cannot_change_it(): void
    {
        $other = $this->branchIn($this->business, ['name' => 'Other']);
        [$mine, $theirs] = $this->in(fn () => [
            FloorArea::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Mine']),
            FloorArea::factory()->create(['branch_id' => $other->id, 'name' => 'Theirs']),
        ]);

        $this->actingAs($this->userWithRole(Role::Supervisor, $this->business, [$this->branch]));

        $this->get('/admin/floor-areas')->assertOk()->assertSee('Mine')->assertDontSee('Theirs');
        $this->get(FloorAreaResource::getUrl('plan', ['record' => $mine]))->assertOk()->assertDontSee('Save layout');
        $this->get(FloorAreaResource::getUrl('plan', ['record' => $theirs]))->assertNotFound();
        $this->get('/admin/floor-areas/create')->assertForbidden();

        Livewire::test(FloorPlan::class, ['record' => $mine->id])
            ->call('savePositions', [])
            ->assertForbidden();
    }

    public function test_tables_are_on_every_plan_including_starter(): void
    {
        $starter = Business::factory()->create();
        $branch = $this->branchIn($starter);

        $this->assertSame(Plan::Starter, $starter->subscription->plan);
        $this->assertTrue(Plan::Starter->includes('table_management'));

        $this->actingAs($this->userWithRole(Role::Owner, $starter));

        $this->assertTrue(FloorAreaResource::canAccess());
        $this->get('/admin/floor-areas')->assertOk();

        Livewire::test(CreateFloorArea::class)
            ->fillForm(['branch_id' => $branch->id, 'name' => 'Indoor'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('Indoor', $starter->run(fn () => FloorArea::sole()->name));
    }

    public function test_a_branch_sets_its_service_charge_and_when_its_business_day_starts(): void
    {
        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(EditBranch::class, ['record' => $this->branch->id])
            ->fillForm(['service_charge_rate' => '10', 'service_charge_dine_in_only' => true, 'business_day_starts_at' => '05:30', 'address' => '1 Jalan Telawi'])
            ->call('save')
            ->assertHasNoFormErrors();

        $branch = $this->in(fn () => Branch::find($this->branch->id));

        $this->assertSame('10.00', $branch->service_charge_rate);
        $this->assertTrue($branch->chargesServiceCharge());
        $this->assertSame('1 Jalan Telawi', $branch->address);
        $this->assertStringStartsWith('05:30', $branch->business_day_starts_at);
    }

    public function test_a_sale_before_the_cut_off_belongs_to_the_previous_business_day(): void
    {
        $branch = $this->in(fn () => Branch::find($this->branch->id));

        // Times in Kuala Lumpur, the business timezone; the default cut-off is 04:00.
        $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse($time, 'Asia/Kuala_Lumpur');

        $this->assertSame('2026-10-30', $this->in(fn () => $branch->businessDateFor($at('2026-10-31 01:30'))->toDateString()));
        $this->assertSame('2026-10-30', $this->in(fn () => $branch->businessDateFor($at('2026-10-31 03:59'))->toDateString()));
        $this->assertSame('2026-10-31', $this->in(fn () => $branch->businessDateFor($at('2026-10-31 04:00'))->toDateString()));
        // A moment given in UTC is first turned into the branch's own time.
        $this->assertSame('2026-10-31', $this->in(fn () => $branch->businessDateFor(CarbonImmutable::parse('2026-10-30 22:00', 'UTC'))->toDateString()));

        $branch->business_day_starts_at = '00:00:00';
        $this->assertSame('2026-10-31', $this->in(fn () => $branch->businessDateFor($at('2026-10-31 01:30'))->toDateString()));
    }
}
