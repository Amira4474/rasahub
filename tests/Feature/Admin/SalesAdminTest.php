<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderType;
use App\Enums\Plan;
use App\Enums\Role;
use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\PaymentMethods\Pages\CreatePaymentMethod;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Terminal;
use App\Sales\Till;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class SalesAdminTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['acronym' => 'KKB']);
    }

    /**
     * A paid takeaway at the given branch, made through the till.
     */
    private function sale(Branch $branch): Order
    {
        $cashier = $this->userWithRole(Role::Cashier, $this->business, [$branch]);
        $terminal = $this->terminalIn($this->business, $branch);
        $this->actingAs($cashier);

        return $this->business->run(function () use ($cashier, $terminal): Order {
            $till = app(Till::class);
            $terminal = Terminal::find($terminal->id);
            $shift = $till->openShift($terminal, $cashier, '0');
            $order = $till->startOrder($terminal, $cashier, OrderType::Takeaway);
            $till->addItem($order, $cashier, Product::factory()->create(['name' => 'Mee Goreng', 'price' => '9.00']));
            $till->takePayment($order, $cashier, $shift, PaymentMethod::available()->first(), '9.00', null, (string) Str::ulid());

            return $order->fresh();
        });
    }

    public function test_orders_shifts_and_customers_are_listed_for_the_users_branches_only(): void
    {
        $mine = $this->branchIn($this->business, ['name' => 'Mine', 'code' => 'MIN']);
        $theirs = $this->branchIn($this->business, ['name' => 'Theirs', 'code' => 'THR']);
        $myOrder = $this->sale($mine);
        $theirOrder = $this->sale($theirs);

        $this->actingAs($this->userWithRole(Role::Supervisor, $this->business, [$mine]));

        $this->get('/admin/orders')->assertOk()->assertSee('MIN-0001')->assertDontSee('THR-0001');
        $this->get("/admin/orders/{$myOrder->id}")->assertOk()->assertSee('Mee Goreng')->assertSee('MIN-R000001');
        $this->get("/admin/orders/{$theirOrder->id}")->assertNotFound();
        $this->get('/admin/shifts')->assertOk()->assertSee('Mine')->assertDontSee('Theirs');
        $this->get('/admin/customers')->assertOk();
        // Supervisors look; they do not edit customers.
        $this->get('/admin/customers/create')->assertForbidden();
    }

    public function test_an_owner_reprints_a_receipt_from_the_admin(): void
    {
        $order = $this->sale($this->branchIn($this->business, ['code' => 'BGR']));

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        $this->get(route('pos.receipt', $order->ulid))->assertOk()->assertSee('BGR-R000001');
    }

    public function test_the_owner_adds_a_qr_payment_method_with_its_image(): void
    {
        Storage::fake('public');

        $this->actingAs($this->userWithRole(Role::Owner, $this->business));

        $this->get('/admin/payment-methods')->assertOk()->assertSee('Cash')->assertSee('QR payment');

        Livewire::test(CreatePaymentMethod::class)
            ->fillForm([
                'name' => 'DuitNow QR',
                'type' => 'qr',
                'qr_image_path' => UploadedFile::fake()->image('duitnow.png'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $method = $this->business->run(fn () => PaymentMethod::where('name', 'DuitNow QR')->sole());

        $this->assertStringStartsWith('tenants/kkb/payment-qr/', $method->qr_image_path);
        Storage::disk('public')->assertExists($method->qr_image_path);
    }

    public function test_only_the_owner_manages_payment_methods(): void
    {
        $this->actingAs($this->userWithRole(Role::Manager, $this->business));

        $this->get('/admin/payment-methods')->assertOk();
        $this->get('/admin/payment-methods/create')->assertForbidden();
    }

    public function test_a_customer_phone_number_is_unique_however_it_is_typed(): void
    {
        $this->business->run(fn () => Customer::create(['phone' => '0123456789']));

        $this->actingAs($this->userWithRole(Role::Manager, $this->business));

        Livewire::test(CreateCustomer::class)
            ->fillForm(['phone' => '012-345 6789', 'name' => 'Duplicate'])
            ->call('create')
            ->assertHasFormErrors(['phone']);

        Livewire::test(CreateCustomer::class)
            ->fillForm(['phone' => '019-888 7777', 'name' => 'Aisyah', 'marketing_consent' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $customer = $this->business->run(fn () => Customer::where('name', 'Aisyah')->sole());
        $this->assertSame('0198887777', $customer->phone);
        $this->assertNotNull($customer->consented_at);
    }
}
