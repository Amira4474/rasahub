<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Filament\Pages\RestaurantSettings;
use App\Models\Business;
use App\Models\RestaurantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RestaurantSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_owner_can_change_their_own_business(): void
    {
        $business = Business::factory()->create(['acronym' => 'KKB']);
        $other = Business::factory()->create(['name' => 'Untouched']);
        $this->actingAs($this->userWithRole(Role::Owner, $business));

        Livewire::test(RestaurantSettings::class)
            ->assertFormSet(['name' => $business->name, 'acronym' => 'KKB'])
            ->fillForm(['name' => 'Kopi Kita', 'currency' => 'sgd', 'acronym' => 'HACKED'])
            ->call('save')
            ->assertHasNoFormErrors();

        $business->refresh();
        $this->assertSame('Kopi Kita', $business->name);
        $this->assertSame('SGD', $business->currency);
        // The acronym belongs to the platform and cannot be changed here.
        $this->assertSame('KKB', $business->acronym);
        $this->assertSame('Untouched', $other->refresh()->name);
    }

    public function test_a_manager_can_look_but_not_save(): void
    {
        $business = Business::factory()->create(['name' => 'Original']);
        $this->actingAs($this->userWithRole(Role::Manager, $business));

        $this->get('/admin/restaurant-settings')->assertOk();

        Livewire::test(RestaurantSettings::class)
            ->set('data.name', 'Changed')
            ->call('save')
            ->assertForbidden();

        $this->assertSame('Original', $business->refresh()->name);
    }

    public function test_a_supervisor_cannot_open_the_page(): void
    {
        $this->actingAs($this->userWithRole(Role::Supervisor, Business::factory()->create()))
            ->get('/admin/restaurant-settings')
            ->assertForbidden();
    }

    public function test_under_super_impose_it_edits_the_entered_business(): void
    {
        $business = Business::factory()->create();
        $this->superImpose($this->platformUser(), $business);

        Livewire::test(RestaurantSettings::class)
            ->fillForm(['name' => 'Renamed by platform'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Renamed by platform', $business->refresh()->name);
    }

    public function test_a_new_tenant_starts_with_sst_on_at_six_percent_included_and_rounding_on(): void
    {
        $business = Business::factory()->create();

        $settings = $business->run(fn (): RestaurantSetting => RestaurantSetting::current());

        $this->assertTrue($settings->sst_enabled);
        $this->assertSame('6.00', $settings->sst_rate);
        $this->assertTrue($settings->prices_include_sst);
        $this->assertTrue($settings->round_to_five_sen);
        $this->assertTrue($settings->lacksSstNumber());
    }

    public function test_an_owner_can_change_tax_rounding_and_receipts(): void
    {
        $business = Business::factory()->create();
        $this->actingAs($this->userWithRole(Role::Owner, $business));

        Livewire::test(RestaurantSettings::class)
            ->assertSee('Add your SST registration number')
            ->assertSee('includes MYR 0.60 SST')
            ->fillForm([
                'sst_rate' => '8',
                'prices_include_sst' => false,
                'sst_registration_number' => 'W10-1808-32000001',
                'round_to_five_sen' => false,
                'receipt_footer' => 'Thank you, come again!',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertDontSee('Add your SST registration number');

        $settings = $business->run(fn (): RestaurantSetting => RestaurantSetting::current());

        $this->assertSame('8.00', $settings->sst_rate);
        $this->assertFalse($settings->prices_include_sst);
        $this->assertFalse($settings->round_to_five_sen);
        $this->assertSame('W10-1808-32000001', $settings->sst_registration_number);
        $this->assertSame('Thank you, come again!', $settings->receipt_footer);
        $this->assertFalse($settings->lacksSstNumber());
        // Still one row of settings.
        $this->assertSame(1, $business->run(fn (): int => RestaurantSetting::count()));
    }

    public function test_a_business_not_registered_for_sst_can_switch_it_off(): void
    {
        $business = Business::factory()->create();
        $this->actingAs($this->userWithRole(Role::Owner, $business));

        Livewire::test(RestaurantSettings::class)
            ->fillForm(['sst_enabled' => false])
            ->assertFormFieldIsHidden('sst_rate')
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = $business->run(fn (): RestaurantSetting => RestaurantSetting::current());

        $this->assertFalse($settings->sst_enabled);
        $this->assertFalse($settings->lacksSstNumber());
    }

    public function test_the_dashboard_reminds_the_owner_to_add_the_sst_number(): void
    {
        $business = Business::factory()->create();
        $this->actingAs($this->userWithRole(Role::Owner, $business));

        $this->get('/admin')->assertSee('Add your SST registration number');

        $business->run(fn () => RestaurantSetting::current()->update(['sst_registration_number' => 'W10-1']));

        $this->get('/admin')->assertDontSee('Add your SST registration number');
    }

    public function test_the_old_address_still_leads_here(): void
    {
        $this->get('/admin/business-settings')->assertRedirect('/admin/restaurant-settings');
    }
}
