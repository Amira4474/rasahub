<?php

namespace Tests\Feature\Sales;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Enums\ProductType;
use App\Enums\Role;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\FloorArea;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\SetGroup;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\User;
use App\Sales\SaleException;
use App\Sales\Till;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TillTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private Terminal $terminal;

    private User $cashier;

    private Till $till;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['timezone' => 'Asia/Kuala_Lumpur']);
        $this->branch = $this->branchIn($this->business, ['code' => 'BGR']);
        $this->terminal = $this->terminalIn($this->business, $this->branch);
        $this->cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);
        $this->till = app(Till::class);
    }

    /**
     * Run inside the business, signed in as the cashier, as the POS does.
     */
    private function atTill(callable $callback): mixed
    {
        $this->actingAs($this->cashier);

        return $this->business->run($callback);
    }

    private function product(string $price, array $attributes = []): Product
    {
        return Product::factory()->create(['price' => $price, ...$attributes]);
    }

    private function method(string $type): PaymentMethod
    {
        return PaymentMethod::available()->first(fn (PaymentMethod $method): bool => $method->type->value === $type);
    }

    private function cash(): PaymentMethod
    {
        return $this->method('cash');
    }

    private function terminal(): Terminal
    {
        return Terminal::find($this->terminal->id);
    }

    public function test_orders_are_numbered_per_branch_per_business_day_with_the_branch_code(): void
    {
        $this->atTill(function (): void {
            $first = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $second = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            $this->assertSame('BGR-0001', $first->number_label);
            $this->assertSame('BGR-0002', $second->number_label);

            $this->travel(1)->days();
            $this->assertSame('BGR-0001', $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway)->number_label);
        });
    }

    public function test_totals_with_sst_included_service_charge_and_rounding(): void
    {
        $this->atTill(function (): void {
            Branch::find($this->branch->id)->update(['service_charge_rate' => '10']);

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, $this->product('10.60'));

            $order->refresh();
            // 10.60 includes 0.60 SST; the service charge is 10% of 10.00,
            // with 6% SST on it; 11.66 rounds to 11.65.
            $this->assertSame('10.60', $order->subtotal);
            $this->assertSame('1.00', $order->service_charge);
            $this->assertSame('0.66', $order->sst);
            $this->assertSame('-0.01', $order->rounding);
            $this->assertSame('11.65', $order->total);

            // Takeaway is not charged the dine-in service charge.
            $takeaway = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $this->till->addItem($takeaway, $this->cashier, $this->product('10.60'));
            $this->assertSame('10.60', $takeaway->refresh()->total);
            $this->assertSame('0.60', $takeaway->sst);
        });
    }

    public function test_totals_when_prices_exclude_sst_or_sst_is_off(): void
    {
        $this->atTill(function (): void {
            RestaurantSetting::current()->update(['prices_include_sst' => false, 'round_to_five_sen' => false]);

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $this->till->addItem($order, $this->cashier, $this->product('4.45'), 2);

            // 8.90 plus 6% SST (0.534 → 0.53).
            $this->assertSame('0.53', $order->refresh()->sst);
            $this->assertSame('9.43', $order->total);

            // A change of settings never touches an order already open.
            RestaurantSetting::current()->update(['sst_enabled' => false]);
            $this->till->addItem($order, $this->cashier, $this->product('1.00'));
            $this->assertTrue($order->refresh()->sst_enabled);

            $new = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $this->till->addItem($new, $this->cashier, $this->product('8.90'));
            $this->assertSame('0.00', $new->refresh()->sst);
            $this->assertSame('8.90', $new->total);
        });
    }

    public function test_modifiers_are_checked_and_priced(): void
    {
        $this->atTill(function (): void {
            $size = ModifierGroup::factory()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1]);
            $regular = Modifier::factory()->create(['modifier_group_id' => $size->id, 'name' => 'Regular']);
            $large = Modifier::factory()->create(['modifier_group_id' => $size->id, 'name' => 'Large', 'price_delta' => '2.00']);
            $other = Modifier::factory()->create(['name' => 'Not offered']);

            $latte = $this->product('9.00', ['name' => 'Latte']);
            $latte->modifierGroups()->attach($size);

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            foreach ([[], [$regular->id, $large->id], [$large->id, $other->id]] as $wrong) {
                try {
                    $this->till->addItem($order, $this->cashier, Product::find($latte->id), 1, $wrong);
                    $this->fail('Wrong modifiers were accepted.');
                } catch (SaleException) {
                }
            }

            $item = $this->till->addItem($order, $this->cashier, Product::find($latte->id), 2, [$large->id], note: 'Less ice');

            $this->assertSame('2.00', $item->modifiers_total);
            $this->assertSame('22.00', $item->line_total);
            $this->assertSame('Less ice', $item->note);
            $this->assertSame(['Size: Large'], $item->modifiers->map(fn ($m) => "{$m->group_name}: {$m->name}")->all());
            $this->assertSame(1, $order->items()->count());
        });
    }

    public function test_a_set_meal_is_sold_with_its_chosen_parts(): void
    {
        $this->atTill(function (): void {
            $nasi = $this->product('8.00', ['name' => 'Nasi Lemak']);
            $teh = $this->product('3.00', ['name' => 'Teh Tarik']);
            $kopi = $this->product('3.00', ['name' => 'Kopi']);
            $set = $this->product('12.90', ['name' => 'Breakfast Set', 'type' => ProductType::Set]);

            $main = SetGroup::create(['product_id' => $set->id, 'name' => 'Main']);
            $main->items()->create(['product_id' => $nasi->id]);
            $drink = SetGroup::create(['product_id' => $set->id, 'name' => 'Drink']);
            $drink->items()->create(['product_id' => $teh->id]);
            $drink->items()->create(['product_id' => $kopi->id, 'extra_price' => '1.00']);

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            try {
                $this->till->addItem($order, $this->cashier, Product::find($set->id), 1, [], [$main->id => [$nasi->id]]);
                $this->fail('A set without its drink was accepted.');
            } catch (SaleException $exception) {
                $this->assertStringContainsString('Drink', $exception->getMessage());
            }

            $line = $this->till->addItem($order, $this->cashier, Product::find($set->id), 2, [], [$main->id => [$nasi->id], $drink->id => [$kopi->id]]);

            $this->assertSame(['Nasi Lemak', 'Kopi'], $line->parts->pluck('name')->all());
            $this->assertSame([2, 2], $line->parts->pluck('quantity')->all());
            // Two sets at 12.90, plus 1.00 each for Kopi.
            $this->assertSame('27.80', $order->refresh()->subtotal);
        });
    }

    public function test_sold_out_or_inactive_products_cannot_be_added_and_branch_prices_apply(): void
    {
        $this->atTill(function (): void {
            $soldOut = $this->product('5.00');
            $soldOut->branchSettings()->create(['branch_id' => $this->branch->id, 'is_available' => false]);
            $inactive = $this->product('5.00', ['is_active' => false]);

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            foreach ([$soldOut, $inactive] as $product) {
                try {
                    $this->till->addItem($order, $this->cashier, Product::find($product->id));
                    $this->fail('An unavailable product was added.');
                } catch (SaleException) {
                }
            }

            $branchPriced = $this->product('5.00');
            $branchPriced->branchSettings()->create(['branch_id' => $this->branch->id, 'price' => '6.50']);
            $this->assertSame('6.50', $this->till->addItem($order, $this->cashier, Product::find($branchPriced->id))->unit_price);
        });
    }

    public function test_lines_can_change_until_they_are_sent_to_the_kitchen(): void
    {
        $this->atTill(function (): void {
            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::DineIn);
            $item = $this->till->addItem($order, $this->cashier, $this->product('5.00'));

            $this->till->setQuantity($item, $this->cashier, 3);
            $this->assertSame('15.00', $order->refresh()->subtotal);

            $this->assertSame(1, $this->till->sendToKitchen($order, $this->cashier));
            $this->assertSame(OrderStatus::Confirmed, $order->refresh()->status);
            $this->assertSame(KitchenStatus::Sent, $item->refresh()->kitchen_status);

            $this->expectException(SaleException::class);
            $this->till->removeItem($item, $this->cashier);
        });
    }

    public function test_payment_in_parts_with_change_completes_the_order(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '100.00');
            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $this->till->addItem($order, $this->cashier, $this->product('23.40'));

            // Card for part, then cash with change for the rest.
            $this->till->takePayment($order, $this->cashier, $shift, $this->method('card'), '10.00', 'APPR-123', (string) Str::ulid());
            $this->assertSame(PaymentStatus::PartiallyPaid, $order->refresh()->payment_status);
            $this->assertSame(OrderStatus::Draft, $order->status);

            $payment = $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '20.00', null, (string) Str::ulid());

            $this->assertSame('13.40', $payment->amount);
            $this->assertSame('6.60', $payment->change);

            $order->refresh();
            $this->assertSame(OrderStatus::Completed, $order->status);
            $this->assertSame(PaymentStatus::Paid, $order->payment_status);
            $this->assertSame('23.40', $order->paid);
            $this->assertSame('BGR-R000001', $order->receiptLabel());
            // A takeaway paid before it was sent goes to the kitchen now.
            $this->assertSame([KitchenStatus::Sent], $order->items->pluck('kitchen_status')->unique()->values()->all());

            // The drawer expects the float plus the cash kept.
            $this->assertSame('113.40', $shift->expectedCash());
        });
    }

    public function test_a_payment_sent_twice_is_recorded_once(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '0');
            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $this->till->addItem($order, $this->cashier, $this->product('20.00'));

            $key = (string) Str::ulid();
            $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '5.00', null, $key);
            $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '5.00', null, $key);

            $this->assertSame('5.00', $order->refresh()->paid);
            $this->assertSame(1, $order->payments()->count());
        });
    }

    public function test_payment_rules(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '0');
            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            $attempts = [
                // Nothing on the order yet.
                fn () => $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '5.00', null, (string) Str::ulid()),
            ];

            $this->till->addItem($order, $this->cashier, $this->product('10.00'));

            $attempts = [
                ...$attempts,
                // More than the balance by card.
                fn () => $this->till->takePayment($order, $this->cashier, $shift, $this->method('card'), '50.00', 'X', (string) Str::ulid()),
                // Card without its reference.
                fn () => $this->till->takePayment($order, $this->cashier, $shift, $this->method('card'), '5.00', null, (string) Str::ulid()),
                fn () => $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '0', null, (string) Str::ulid()),
            ];

            foreach (array_slice($attempts, 1) as $attempt) {
                try {
                    $attempt();
                    $this->fail('The payment was accepted.');
                } catch (SaleException) {
                }
            }

            $this->assertSame('0.00', $order->refresh()->paid);
        });
    }

    public function test_nothing_can_be_paid_for_an_empty_order(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '0');
            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            $this->expectException(SaleException::class);
            $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '5.00', null, (string) Str::ulid());
        });
    }

    public function test_waiters_take_orders_but_not_payments(): void
    {
        $waiter = $this->userWithRole(Role::Waiter, $this->business, [$this->branch]);
        $this->actingAs($waiter);

        $this->business->run(function () use ($waiter): void {
            $order = $this->till->startOrder($this->terminal(), $waiter, OrderType::DineIn);
            $this->till->addItem($order, $waiter, $this->product('5.00'));

            $this->expectException(AuthorizationException::class);
            $this->till->openShift($this->terminal(), $waiter, '0');
        });
    }

    public function test_one_open_shift_per_terminal_and_closing_counts_the_cash(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '50.00');

            try {
                $this->till->openShift($this->terminal(), $this->cashier, '50.00');
                $this->fail('A second shift was opened.');
            } catch (SaleException) {
            }

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);
            $this->till->addItem($order, $this->cashier, $this->product('10.00'));
            $this->till->takePayment($order, $this->cashier, $shift, $this->cash(), '10.00', null, (string) Str::ulid());

            $this->till->closeShift($shift, $this->cashier, '58.00', 'Short by two');

            $shift->refresh();
            $this->assertSame('60.00', $shift->expected_cash);
            $this->assertSame('-2.00', $shift->variance);
            $this->assertNull(Shift::openOn($this->terminal));

            // A new shift can be opened afterwards.
            $this->assertTrue($this->till->openShift($this->terminal(), $this->cashier, '50.00')->isOpen());
        });
    }

    public function test_tables_hold_one_open_order_which_can_move_or_merge(): void
    {
        $this->atTill(function (): void {
            $area = FloorArea::factory()->create(['branch_id' => $this->branch->id]);
            $t1 = DiningTable::factory()->create(['floor_area_id' => $area->id, 'name' => 'T1']);
            $t2 = DiningTable::factory()->create(['floor_area_id' => $area->id, 'name' => 'T2']);
            $t3 = DiningTable::factory()->create(['floor_area_id' => $area->id, 'name' => 'T3']);

            $first = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::DineIn, $t1, 2);
            $this->till->addItem($first, $this->cashier, $this->product('5.00'));

            try {
                $this->till->startOrder($this->terminal(), $this->cashier, OrderType::DineIn, $t1);
                $this->fail('A second order was opened at an occupied table.');
            } catch (SaleException) {
            }

            $this->till->moveToTable($first, $this->cashier, $t2);
            $this->assertNull($this->till->openOrderAt($t1));
            $this->assertTrue($this->till->openOrderAt($t2)->is($first));

            $second = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::DineIn, $t3, 3);
            $this->till->addItem($second, $this->cashier, $this->product('7.00'));

            $this->till->merge($first, $second, $this->cashier);

            $first->refresh();
            $this->assertSame('12.00', $first->subtotal);
            $this->assertSame(5, $first->guests);
            $this->assertSame(OrderStatus::Cancelled, $second->refresh()->status);
            $this->assertNull($this->till->openOrderAt($t3));
        });
    }

    public function test_a_customer_is_attached_by_phone_number(): void
    {
        $this->atTill(function (): void {
            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

            $customer = $this->till->attachCustomer($order, $this->cashier, '012-345 6789', 'Aisyah');
            $this->assertSame('0123456789', $customer->phone);

            // The same number typed differently is the same customer.
            $again = $this->till->attachCustomer($this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway), $this->cashier, '0123456789');
            $this->assertTrue($again->is($customer));
            $this->assertSame(1, Customer::count());

            $this->expectException(SaleException::class);
            $this->till->attachCustomer($order, $this->cashier, '123');
        });
    }

    public function test_the_payment_methods_start_with_the_defaults(): void
    {
        $this->atTill(function (): void {
            $this->assertSame(['Cash', 'Card', 'QR payment', 'Other'], PaymentMethod::available()->pluck('name')->all());
            $this->assertSame(4, PaymentMethod::count());
        });
    }

    public function test_one_tenants_orders_are_never_seen_by_another(): void
    {
        $other = Business::factory()->create();

        $this->atTill(fn () => $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway));

        $this->assertSame(0, $other->run(fn (): int => Order::count()));
        $this->assertSame(1, $this->business->run(fn (): int => Order::count()));
    }
}
