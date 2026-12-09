<?php

namespace Tests\Feature\Sales;

use App\Enums\OrderStatus;
use App\Enums\Plan;
use App\Enums\Role;
use App\Http\Middleware\EnsurePosTerminal;
use App\Livewire\Pos\Register;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\DiningTable;
use App\Models\FloorArea;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Terminal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PosScreenTest extends TestCase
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
        $this->branch = $this->branchIn($this->business, ['name' => 'Bangsar', 'code' => 'BGR']);
        $this->terminal = $this->terminalIn($this->business, $this->branch, ['name' => 'Counter 1']);
        $this->cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);
    }

    private function in(callable $callback): mixed
    {
        return $this->business->run($callback);
    }

    private function screen(?User $user = null)
    {
        $this->actingAs($user ?? $this->cashier);

        return Livewire::test(Register::class, ['terminal' => $this->in(fn () => Terminal::find($this->terminal->id))]);
    }

    public function test_choosing_between_terminals_at_sign_in(): void
    {
        $second = $this->terminalIn($this->business, $this->branch, ['name' => 'Counter 2']);
        $elsewhere = $this->terminalIn($this->business, $this->branchIn($this->business, ['name' => 'Cheras']), ['name' => 'Cheras 1']);

        $this->actingAs($this->cashier);

        $this->get('/pos')->assertRedirect('/pos/terminal');
        $this->get('/pos/terminal')->assertOk()->assertSee('Counter 1')->assertSee('Counter 2')->assertDontSee('Cheras 1');

        // A terminal at a branch the cashier does not work in is refused.
        $this->post('/pos/terminal', ['terminal' => $elsewhere->id])->assertSessionHasErrors('terminal');

        $this->post('/pos/terminal', ['terminal' => $second->id])->assertRedirect('/pos');
        $this->get('/pos')->assertOk()->assertSee('Bangsar · Counter 2');
        $this->assertSame($second->id, session(EnsurePosTerminal::SESSION_KEY));
    }

    public function test_the_header_shows_the_version(): void
    {
        $this->screen()->assertSeeHtml('title="RasaHub version">'.config('app.version').'</span>');
    }

    public function test_a_takeaway_from_first_tap_to_receipt(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['name' => 'Nasi Lemak', 'price' => '12.60']));

        $screen = $this->screen()
            ->assertSee('Open shift')
            ->assertSee('aria-label="Current time"', escape: false)
            // Opening the shift is a button in the header with a pop-up.
            ->assertDontSee('Opening float')
            ->set('shiftPanel', true)
            ->assertSee('Opening float')
            ->assertSee('Switch terminal')
            ->set('openingFloat', '100')
            ->call('openShift')
            ->assertSet('shiftPanel', false)
            ->assertSee('Shift opened.')
            ->call('startTakeaway')
            ->assertSee('BGR-0001')
            ->call('pick', $product->id)
            ->assertSee('1 × Nasi Lemak')
            ->assertSee('MYR 12.60');

        $cash = $this->in(fn () => PaymentMethod::available()->firstWhere('name', 'Cash'));

        // One Pay button opens the payment pop-up with the methods in it.
        $screen->assertSee('Pay MYR 12.60')
            ->call('openPayment')
            ->assertSee('Pay order BGR-0001')
            ->assertSee('To pay')
            ->assertSee('QR payment')
            ->call('startPayment', $cash->id)
            ->assertSet('payAmount', '12.60')
            ->assertSee('Cash received')
            ->set('payAmount', '20')
            ->call('takePayment')
            // The payment pop-up closes.
            ->assertSet('paying', false)
            ->assertDontSee('Cash received')
            ->assertSee('Order BGR-0001 paid in full.')
            ->assertSee('Change: MYR 7.40.')
            ->assertDispatched('print-receipt');

        $order = $this->in(fn () => Order::sole());
        $this->assertSame(OrderStatus::Completed, $order->status);

        $this->get(route('pos.receipt', $order->ulid))
            ->assertOk()
            ->assertSee('BGR-R000001')
            ->assertSee('Nasi Lemak')
            ->assertSee('SST 6% (included)')
            ->assertSee('7.40');
    }

    public function test_a_product_with_options_opens_the_picker(): void
    {
        [$latte, $large] = $this->in(function (): array {
            $size = ModifierGroup::factory()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1]);
            Modifier::factory()->create(['modifier_group_id' => $size->id, 'name' => 'Regular', 'is_default' => true]);
            $large = Modifier::factory()->create(['modifier_group_id' => $size->id, 'name' => 'Large', 'price_delta' => '2.00']);
            $latte = Product::factory()->create(['name' => 'Latte', 'price' => '9.00']);
            $latte->modifierGroups()->attach($size);

            return [$latte, $large];
        });

        $this->screen()
            ->call('startTakeaway')
            ->call('pick', $latte->id)
            ->assertSet('pickingProductId', $latte->id)
            ->assertSee('Choose 1')
            ->call('toggleModifier', $this->in(fn () => $large->group->id), $large->id)
            ->set('pickNote', 'Oat milk')
            ->assertSee('Add to order')
            ->call('confirmPick')
            ->assertSet('message', '')
            ->assertSet('pickingProductId', null)
            // The picker closes.
            ->assertDontSee('Add to order')
            ->assertSee('Large')
            ->assertSee('(+2.00)')
            ->assertSee('Oat milk')
            ->assertSee('MYR 11.00');
    }

    public function test_a_qr_payment_shows_the_restaurants_qr_code(): void
    {
        $qr = $this->in(function (): PaymentMethod {
            PaymentMethod::available();
            $qr = PaymentMethod::where('type', 'qr')->sole();
            $qr->update(['name' => 'DuitNow QR', 'qr_image_path' => 'tenants/kkb/payment-qr/duitnow.png']);

            Product::factory()->create(['price' => '5.00']);

            return $qr;
        });

        $product = $this->in(fn () => Product::sole());

        $this->screen()
            ->set('openingFloat', '0')
            ->call('openShift')
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('startPayment', $qr->id)
            ->assertSee('Pay order BGR-0001')
            ->assertSee('DuitNow QR')
            ->assertSee('storage/tenants/kkb/payment-qr/duitnow.png')
            ->assertSee('Ask the customer to scan the code');
    }

    public function test_tables_show_whether_they_are_free_and_open_their_order(): void
    {
        [$t1, $product] = $this->in(fn () => [
            DiningTable::factory()->create(['floor_area_id' => FloorArea::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Indoor'])->id, 'name' => 'T1', 'seats' => 2]),
            Product::factory()->create(['price' => '5.00']),
        ]);

        $screen = $this->screen()
            ->assertSet('tab', 'tables')
            ->assertSee('Indoor')
            ->call('selectTable', $t1->id)
            ->assertSet('seatingTableId', $t1->id)
            ->assertSet('guests', 2)
            ->call('seat')
            ->assertSee('Table T1')
            ->call('pick', $product->id)
            ->call('sendToKitchen')
            ->assertSee('Order BGR-0001: 1 line sent to the kitchen.')
            ->call('closeOrder')
            ->assertSee('BGR-0001');

        // Tapping the occupied table opens its order again.
        $order = $this->in(fn () => Order::sole());
        $screen->call('selectTable', $t1->id)->assertSet('orderId', $order->id);
    }

    public function test_a_waiter_takes_orders_but_cannot_pay(): void
    {
        $waiter = $this->userWithRole(Role::Waiter, $this->business, [$this->branch]);
        $product = $this->in(fn () => Product::factory()->create(['price' => '5.00']));

        $this->screen($waiter)
            ->assertDontSee('Open shift')
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->assertSee('A cashier takes payment.')
            ->call('startPayment', 1)
            ->assertSee('Open a shift before taking payment.');
    }

    public function test_the_shift_pop_up_shows_the_drawer_and_closes_the_shift(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['price' => '12.00']));
        $cash = $this->in(fn () => PaymentMethod::available()->firstWhere('name', 'Cash'));

        $screen = $this->screen()
            // The header no longer carries these buttons.
            ->assertDontSee('Close shift')
            ->assertDontSee('Switch terminal')
            ->set('openingFloat', '100')
            ->call('openShift')
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('startPayment', $cash->id)
            ->call('takePayment')
            ->set('message', '')
            ->set('shiftPanel', true)
            ->assertSee($this->cashier->name)
            ->assertSee('MYR 100.00')
            // The float plus the cash taken.
            ->assertSee('MYR 112.00')
            ->assertSee('1 payment')
            ->assertSee('Switch terminal')
            ->assertSee('Close shift');

        $screen->set('closingShift', true)
            ->assertSee('It should hold')
            ->set('countedCash', '107')
            ->call('closeShift')
            ->assertSet('shiftPanel', false)
            ->assertSee('The drawer is short by MYR 5.00.')
            ->assertSee('Open shift');
    }

    public function test_the_screen_refuses_a_terminal_of_a_branch_the_user_does_not_work_in(): void
    {
        $elsewhere = $this->terminalIn($this->business, $this->branchIn($this->business), ['name' => 'Elsewhere']);

        $this->actingAs($this->cashier);

        Livewire::test(Register::class, ['terminal' => $this->in(fn () => Terminal::find($elsewhere->id))])->assertForbidden();
    }

    public function test_the_menu_shows_product_photos_or_the_initial(): void
    {
        $this->in(function (): void {
            $category = Category::factory()->create();
            Product::factory()->create(['category_id' => $category->id, 'name' => 'Australian Steak', 'image_path' => 'tenants/kkb/products/steak.jpg']);
            Product::factory()->create(['category_id' => $category->id, 'name' => 'Laksa']);
        });

        $this->screen()
            ->set('tab', 'menu')
            ->assertSee('storage/tenants/kkb/products/steak.jpg')
            ->assertSee('Laksa');
    }

    public function test_the_menu_opens_on_all_products_in_category_order(): void
    {
        [$drinks, $food] = $this->in(function (): array {
            $drinks = Category::factory()->create(['name' => 'Drinks', 'sort_order' => 2]);
            $food = Category::factory()->create(['name' => 'Food', 'sort_order' => 1]);
            Product::factory()->create(['category_id' => $drinks->id, 'name' => 'Teh Tarik']);
            Product::factory()->create(['category_id' => $food->id, 'name' => 'Laksa']);

            return [$drinks, $food];
        });

        $screen = $this->screen()->set('tab', 'menu')
            ->assertSeeInOrder(['All', 'Food', 'Drinks'])
            ->assertSeeInOrder(['Laksa', 'Teh Tarik']);

        $screen->set('categoryId', $drinks->id)->assertSee('Teh Tarik')->assertDontSee('Laksa');
        $screen->set('categoryId', null)->assertSee('Teh Tarik')->assertSee('Laksa');
    }

    public function test_transactions_list_the_days_orders_and_open_one(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['name' => 'Teh Tarik', 'price' => '3.00']));

        $screen = $this->screen()
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('closeOrder')
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('closeOrder')
            ->call('showScreen', 'transactions')
            ->assertSee('BGR-0001')
            ->assertSee('BGR-0002')
            ->assertSee('2 orders')
            ->set('transactionsSearch', '0002')
            ->assertSee('BGR-0002')
            ->assertDontSee('BGR-0001');

        $second = $this->in(fn () => Order::where('number_label', 'BGR-0002')->sole());

        $screen->call('showTransaction', $second->id)
            ->assertSet('screen', 'transactions')
            ->assertSet('orderId', $second->id)
            ->assertSee('1 × Teh Tarik')
            // Another business day has none.
            ->set('transactionsDate', now()->subDays(3)->toDateString())
            ->assertSee('No orders on this day.');
    }

    public function test_the_kitchen_display_moves_an_order_from_new_to_served(): void
    {
        $product = $this->in(fn () => Product::factory()->create(['name' => 'Mee Goreng', 'price' => '9.00']));

        $screen = $this->screen()
            ->call('startTakeaway')
            ->call('pick', $product->id)
            ->call('sendToKitchen')
            ->call('showScreen', 'kitchen')
            ->assertSee('Mee Goreng')
            ->assertSee('Start preparing');

        $order = $this->in(fn () => Order::sole());

        $screen->call('advanceKitchen', $order->id, 'sent')
            ->assertSee('Order BGR-0001 is being prepared.');
        $this->assertSame(OrderStatus::Preparing, $this->in(fn () => $order->fresh()->status));

        $screen->call('advanceKitchen', $order->id, 'preparing')
            ->assertSee('Order BGR-0001 is ready.');
        $this->assertSame(OrderStatus::Ready, $this->in(fn () => $order->fresh()->status));

        $screen->call('advanceKitchen', $order->id, 'ready')
            ->assertSee('Order BGR-0001 is served.')
            ->assertDontSee('Mee Goreng');
    }

    public function test_kitchen_staff_start_at_the_kitchen_display_and_cannot_sell(): void
    {
        $kitchen = $this->userWithRole(Role::Kitchen, $this->business, [$this->branch]);

        $this->screen($kitchen)
            ->assertSet('screen', 'kitchen')
            ->assertSee('Kitchen display')
            ->assertDontSee('Transactions')
            ->call('startTakeaway')
            ->assertSee('Your role does not allow that.');
    }

    public function test_the_kitchen_display_is_for_growth_and_above(): void
    {
        $this->business->subscription->update(['plan' => Plan::Starter]);

        $this->screen()
            ->call('showScreen', 'kitchen')
            ->assertSee('part of the Growth and Enterprise plans');
    }
}
