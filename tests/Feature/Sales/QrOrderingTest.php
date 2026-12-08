<?php

namespace Tests\Feature\Sales;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Plan;
use App\Enums\Role;
use App\Filament\Pages\QrOrderingPage;
use App\Livewire\Pos\QrInbox;
use App\Livewire\Qr\Menu;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\FloorArea;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\TableRequest;
use App\Models\Terminal;
use App\Models\User;
use App\Sales\QrOrdering;
use App\Sales\SaleException;
use App\Sales\Till;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class QrOrderingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private DiningTable $table;

    private Terminal $terminal;

    private User $cashier;

    private Product $teh;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['acronym' => 'KKB', 'name' => 'Kopi Kita']);
        $this->branch = $this->branchIn($this->business, ['code' => 'BGR', 'name' => 'Bangsar']);
        $this->terminal = $this->terminalIn($this->business, $this->branch);
        $this->cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);

        [$this->table, $this->teh] = $this->business->run(fn () => [
            DiningTable::factory()->create(['floor_area_id' => FloorArea::factory()->create(['branch_id' => $this->branch->id])->id, 'name' => 'T5']),
            Product::factory()->create(['name' => 'Teh Tarik', 'price' => '4.50']),
        ]);
    }

    private function in(callable $callback): mixed
    {
        return $this->business->run($callback);
    }

    private function url(): string
    {
        return $this->in(fn () => DiningTable::find($this->table->id)->qrUrl('KKB'));
    }

    private function token(): string
    {
        $this->url();

        return $this->in(fn () => DiningTable::find($this->table->id)->qr_token);
    }

    private function menu()
    {
        return Livewire::test(Menu::class, ['business' => 'kkb', 'token' => $this->token()]);
    }

    public function test_the_table_link_opens_the_menu_with_the_restaurants_design(): void
    {
        $this->in(fn () => RestaurantSetting::current()->update([
            'qr_heading' => 'Kopi Kita Bangsar',
            'qr_welcome_text' => 'Selamat datang!',
            'qr_primary_color' => '#123456',
            'qr_footer_text' => 'Halal certified',
            'qr_banner_path' => 'tenants/kkb/qr/banner.jpg',
        ]));

        $this->get($this->url())
            ->assertOk()
            ->assertSee('Kopi Kita Bangsar')
            ->assertSee('Selamat datang!')
            ->assertSee('Halal certified')
            ->assertSee('--qr-primary: #123456', escape: false)
            ->assertSee('storage/tenants/kkb/qr/banner.jpg')
            ->assertSee('Table')
            ->assertSee('T5')
            ->assertSee('Teh Tarik');

        // A made-up code, or one replaced, leads nowhere.
        $this->get('/order/kkb/'.str_repeat('x', 40))->assertNotFound();

        $old = $this->url();
        $this->in(fn () => DiningTable::find($this->table->id)->newQrCode());
        $this->get($old)->assertNotFound();
    }

    public function test_qr_ordering_is_for_growth_and_above_and_can_be_switched_off(): void
    {
        $url = $this->url();

        $this->in(fn () => Branch::find($this->branch->id)->update(['qr_ordering_enabled' => false]));
        $this->get($url)->assertNotFound();

        $this->in(fn () => Branch::find($this->branch->id)->update(['qr_ordering_enabled' => true]));
        $this->business->subscription->update(['plan' => Plan::Starter]);
        $this->get($url)->assertNotFound();
    }

    public function test_a_customer_orders_and_staff_confirm_it_to_the_kitchen(): void
    {
        [$size, $large] = $this->in(function (): array {
            $size = ModifierGroup::factory()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1]);
            $large = Modifier::factory()->create(['modifier_group_id' => $size->id, 'name' => 'Large', 'price_delta' => '1.00']);
            Product::find($this->teh->id)->modifierGroups()->attach($size);

            return [$size, $large];
        });

        $this->menu()
            ->call('pick', $this->teh->id)
            ->assertSee('Size')
            ->call('toggleModifier', $size->id, $large->id, 1)
            ->set('pickNote', 'Kurang manis')
            ->set('pickQuantity', 2)
            ->call('confirmPick')
            ->assertSee('View basket')
            ->set('basketOpen', true)
            ->assertSee('MYR 11.00')
            ->set('name', 'Aisyah')
            ->set('phone', '012-345 6789')
            ->set('consent', true)
            ->call('send')
            ->assertSee('Order sent. Staff will confirm it in a moment.')
            ->assertSee('Waiting for staff to confirm');

        $order = $this->in(fn () => Order::sole());
        $this->assertSame('qr', $order->source);
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertNull($order->terminal_id);
        $this->assertSame('11.00', $order->total);
        $this->in(function () use ($order): void {
            $this->assertSame(['Large'], $order->lines()->first()->modifiers->pluck('name')->all());
            $this->assertTrue(Customer::where('phone', '0123456789')->sole()->marketing_consent);
            // Nothing reaches the kitchen before staff confirm.
            $this->assertSame([KitchenStatus::Pending], $order->items()->pluck('kitchen_status')->unique()->values()->all());
        });

        $this->actingAs($this->cashier);
        Livewire::test(QrInbox::class, ['terminal' => $this->in(fn () => Terminal::find($this->terminal->id))])->set('open', true)
            ->assertSee('Table T5')
            ->assertSee('Kurang manis')
            ->call('confirm', $order->id)
            ->assertSee('Sent to the kitchen on BGR-0001.');

        $order = $this->in(fn () => $order->fresh());
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame($this->terminal->id, $order->terminal_id);
        $this->assertSame($this->cashier->id, $order->opened_by);
        $this->assertSame([KitchenStatus::Sent], $this->in(fn () => $order->items()->pluck('kitchen_status')->unique()->values()->all()));

        // The customer's phone follows it.
        $this->menu()->assertSee('Sent to the kitchen');
    }

    public function test_a_second_round_joins_the_tables_open_order(): void
    {
        $this->actingAs($this->cashier);

        $open = $this->in(function (): Order {
            $till = app(Till::class);
            $order = $till->startOrder(Terminal::find($this->terminal->id), $this->cashier, OrderType::DineIn, DiningTable::find($this->table->id));
            $till->addItem($order, $this->cashier, Product::find($this->teh->id));

            return $order;
        });

        $round = $this->in(fn () => app(QrOrdering::class)->place(DiningTable::with('area.branch')->find($this->table->id), [['product_id' => $this->teh->id, 'quantity' => 3]]));

        // Still waiting, it does not take the table.
        $this->assertTrue($this->in(fn () => app(Till::class)->openOrderAt(DiningTable::find($this->table->id))->is($open)));

        $joined = $this->in(fn () => app(Till::class)->confirmQrOrder(Order::find($round->id), $this->cashier, Terminal::find($this->terminal->id)));

        $this->assertTrue($joined->is($open));
        $this->assertSame(4, $this->in(fn () => (int) $open->items()->sum('quantity')));
        $this->assertSame(OrderStatus::Cancelled, $this->in(fn () => $round->fresh()->status));
    }

    public function test_staff_can_reject_with_a_reason_the_customer_sees(): void
    {
        $menu = $this->menu()->call('pick', $this->teh->id)->call('send');
        $order = $this->in(fn () => Order::sole());

        $this->actingAs($this->cashier);
        Livewire::test(QrInbox::class, ['terminal' => $this->in(fn () => Terminal::find($this->terminal->id))])->set('open', true)
            ->set('rejectingId', $order->id)
            ->set('rejectReason', 'Teh Tarik is sold out')
            ->call('reject');

        $this->assertSame(OrderStatus::Cancelled, $this->in(fn () => $order->fresh()->status));
        $menu->call('$refresh')->assertSee('Not accepted: Teh Tarik is sold out');
    }

    public function test_a_branch_can_send_qr_orders_straight_to_the_kitchen(): void
    {
        $this->in(fn () => Branch::find($this->branch->id)->update(['qr_auto_confirm' => true]));

        $this->menu()->call('pick', $this->teh->id)->call('send')->assertSee('Order sent to the kitchen.');

        $order = $this->in(fn () => Order::sole());
        $this->assertSame(OrderStatus::Confirmed, $order->status);
    }

    public function test_prices_and_availability_are_checked_again_when_sending(): void
    {
        $menu = $this->menu()->call('pick', $this->teh->id);

        // Sold out while the customer was choosing.
        $this->in(fn () => Product::find($this->teh->id)->branchSettings()->create(['branch_id' => $this->branch->id, 'is_available' => false]));

        $menu->call('send');
        $this->assertSame(0, $this->in(fn () => Order::count()));

        // A tampered basket is refused by the till.
        $this->expectException(SaleException::class);
        $this->in(fn () => app(QrOrdering::class)->place(DiningTable::with('area.branch')->find($this->table->id), [['product_id' => $this->teh->id, 'quantity' => 500]]));
    }

    public function test_sending_is_rate_limited(): void
    {
        $menu = $this->menu();

        foreach (range(1, 5) as $i) {
            $menu->call('pick', $this->teh->id)->call('send');
        }

        $menu->call('pick', $this->teh->id)->call('send')->assertSee('Please wait a few minutes');
        $this->assertSame(5, $this->in(fn () => Order::count()));
    }

    public function test_calling_staff_and_asking_for_the_bill_reach_the_pos(): void
    {
        $this->menu()
            ->call('callStaff', 'call_staff')
            ->assertSee('Staff have been called.')
            ->call('callStaff', 'bill')
            ->call('callStaff', 'bill');

        // One open call of each kind per table.
        $this->assertSame(2, $this->in(fn () => TableRequest::whereNull('resolved_at')->count()));

        $this->actingAs($this->cashier);
        $inbox = Livewire::test(QrInbox::class, ['terminal' => $this->in(fn () => Terminal::find($this->terminal->id))])->set('open', true)
            ->assertSee('asks for the bill');

        $request = $this->in(fn () => TableRequest::where('type', 'bill')->sole());
        $inbox->call('resolve', $request->id);

        $this->assertNotNull($this->in(fn () => $request->fresh()->resolved_at));
    }

    public function test_the_owner_designs_the_page_and_prints_the_codes(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $owner = $this->userWithRole(Role::Owner, $this->business);
        $this->actingAs($owner);

        // The design has its own page, with a preview that follows changes
        // before they are saved.
        $this->get('/admin/restaurant-settings')->assertOk()->assertDontSee('Main colour');
        $this->get('/admin/qr-ordering-page')->assertOk()->assertSee('Preview');

        Livewire::test(QrOrderingPage::class)
            ->fillForm(['qr_heading' => 'Kopi Kita!', 'qr_welcome_text' => 'Order here', 'qr_primary_color' => '#0F766E', 'qr_background_color' => '#FFFFFF', 'qr_footer_text' => 'Open 8am to 10pm'])
            ->assertSee('Kopi Kita!')
            ->assertSee('background-color: #0F766E', escape: false)
            ->assertSee('Open 8am to 10pm')
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = $this->in(fn () => RestaurantSetting::current());
        $this->assertSame('Kopi Kita!', $settings->qr_heading);
        $this->assertSame('#0F766E', $settings->qr_primary_color);

        $area = $this->in(fn () => FloorArea::sole());
        $pdf = $this->get(route('qr.codes', $area->ulid));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->baseResponse->getContent());
    }

    public function test_qr_codes_are_drawn_as_svg(): void
    {
        $this->assertStringStartsWith('<svg', QrOrdering::svg('https://example.com/order/kkb/abc'));
    }

    public function test_the_design_page_is_for_growth_and_above(): void
    {
        $starter = Business::factory()->create();
        $this->actingAs($this->userWithRole(Role::Owner, $starter));

        $this->get('/admin/qr-ordering-page')->assertForbidden();
    }
}
