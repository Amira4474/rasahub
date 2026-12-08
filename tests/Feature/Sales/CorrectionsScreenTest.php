<?php

namespace Tests\Feature\Sales;

use App\Enums\DiscountScope;
use App\Enums\DiscountType;
use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\Plan;
use App\Enums\Role;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Livewire\Pos\Register;
use App\Models\Branch;
use App\Models\Business;
use App\Models\DiscountPreset;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Terminal;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CorrectionsScreenTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private Terminal $terminal;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['acronym' => 'KKB', 'currency' => 'MYR']);
        $this->branch = $this->branchIn($this->business, ['code' => 'BGR']);
        $this->terminal = $this->terminalIn($this->business, $this->branch);
        $this->cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);

        $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
        $manager->forceFill(['approval_pin' => '2468'])->save();
    }

    private function in(callable $callback): mixed
    {
        return $this->business->run($callback);
    }

    private function screen()
    {
        $this->actingAs($this->cashier);

        return Livewire::test(Register::class, ['terminal' => $this->in(fn () => Terminal::find($this->terminal->id))]);
    }

    public function test_a_preset_discount_is_one_tap(): void
    {
        [$product, $preset] = $this->in(fn () => [
            Product::factory()->create(['price' => '20.00']),
            DiscountPreset::create(['name' => 'Staff', 'type' => DiscountType::Percent, 'value' => '20', 'scope' => DiscountScope::Order]),
        ]);

        $this->screen()
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('openDiscount', 'order')
            ->assertSee('Staff · 20%')
            ->call('applyPreset', $preset->id)
            ->assertSet('discounting', null)
            ->assertSee('Staff (20%)')
            ->assertSee('MYR 16.00');
    }

    public function test_a_typed_discount_asks_for_a_supervisor_pin_in_place(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['price' => '20.00']));

        $screen = $this->screen()
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('openDiscount', 'order')
            ->set('discountType', 'amount')
            ->set('discountValue', '5')
            ->set('discountReason', 'Complaint')
            ->call('applyManualDiscount')
            ->assertSet('needsApproval', true)
            ->assertSee('Supervisor PIN')
            ->set('approvalPin', '2468')
            ->call('applyManualDiscount')
            ->assertSet('discounting', null)
            ->assertSee('MYR 15.00');

        $this->assertSame('5.00', $this->in(fn () => Order::sole()->discount_total));
    }

    public function test_a_sent_item_is_voided_and_shown_struck_through(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['name' => 'Laksa', 'price' => '12.00']));

        $screen = $this->screen()
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('sendToKitchen');

        $line = $this->in(fn () => Order::sole()->lines()->first());

        $screen->call('openVoid', $line->id)
            ->set('voidReason', 'Wrong order')
            ->call('confirmVoid')
            ->assertSet('needsApproval', true)
            ->set('approvalPin', '2468')
            ->call('confirmVoid')
            ->assertSee('Void · Wrong order')
            ->assertSee('MYR 0.00');

        $this->assertSame(KitchenStatus::Voided, $this->in(fn () => $line->fresh()->kitchen_status));
    }

    public function test_cancelling_an_order_from_the_screen(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['price' => '8.00']));

        $this->screen()
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('openCancel')
            ->set('cancelReason', 'Customer left')
            ->call('confirmCancel')
            ->assertSee('Order BGR-0001 cancelled.')
            ->assertSee('Cancelled · Customer left');

        $this->assertSame(OrderStatus::Cancelled, $this->in(fn () => Order::sole()->status));
    }

    public function test_a_refund_is_paid_in_cash_and_prints_a_slip(): void
    {
        [$product, $cash] = $this->in(fn () => [Product::factory()->create(['name' => 'Nasi Lemak', 'price' => '10.00']), PaymentMethod::available()->first()]);

        $screen = $this->screen()
            ->set('openingFloat', '50')
            ->call('openShift')
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('startPayment', $cash->id)
            ->call('takePayment')
            ->set('message', '')
            ->assertSee('Refund');

        $line = $this->in(fn () => Order::sole()->lines()->first());

        $screen->call('openRefund')
            ->call('changeRefundQuantity', $line->id, 1)
            ->set('refundReason', 'Cold')
            ->call('confirmRefund')
            ->assertSet('needsApproval', true)
            ->set('approvalPin', '2468')
            ->call('confirmRefund')
            ->assertSee('Refund BGR-RF000001: give the customer MYR 10.00 in cash.')
            ->assertDispatched('print-receipt');

        $refund = $this->in(fn () => Refund::sole());

        $this->get(route('pos.refund-slip', $refund->ulid))
            ->assertOk()
            ->assertSee('REFUND')
            ->assertSee('BGR-RF000001')
            ->assertSee('1 Nasi Lemak')
            ->assertSee('Cold');
    }

    public function test_an_approval_pin_is_set_on_the_staff_record_and_is_unique(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Siti', 'email' => 'siti@example.com', 'password' => 'correct-horse-battery', 'approval_pin' => '2468'])
            ->call('create')
            ->assertHasFormErrors(['approval_pin']);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Siti', 'email' => 'siti@example.com', 'password' => 'correct-horse-battery', 'approval_pin' => '12'])
            ->call('create')
            ->assertHasFormErrors(['approval_pin']);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Siti', 'email' => 'siti@example.com', 'password' => 'correct-horse-battery', 'approval_pin' => '1357'])
            ->call('create')
            ->assertHasNoFormErrors();

        $siti = User::acrossBusinesses()->where('email', 'siti@example.com')->sole();
        $this->assertNotSame('1357', $siti->approval_pin);
        $this->assertTrue($siti->matchesApprovalPin('1357'));
    }

    public function test_managers_set_up_discounts_in_the_admin(): void
    {
        $this->actingAs($this->userWithRole(Role::Manager, $this->business));
        $this->get('/admin/discount-presets')->assertOk();

        $this->actingAs($this->userWithRole(Role::Supervisor, $this->business));
        $this->get('/admin/discount-presets')->assertForbidden();
    }
}
