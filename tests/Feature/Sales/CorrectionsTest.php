<?php

namespace Tests\Feature\Sales;

use App\Enums\AuditEvent;
use App\Enums\DiscountScope;
use App\Enums\DiscountType;
use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Enums\Plan;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Business;
use App\Models\DiscountPreset;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\User;
use App\Sales\ApprovalRequired;
use App\Sales\SaleException;
use App\Sales\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private Terminal $terminal;

    private User $cashier;

    private User $supervisor;

    private Till $till;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['timezone' => 'Asia/Kuala_Lumpur']);
        $this->branch = $this->branchIn($this->business, ['code' => 'BGR']);
        $this->terminal = $this->terminalIn($this->business, $this->branch);
        $this->cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);
        $this->supervisor = $this->userWithRole(Role::Supervisor, $this->business, [$this->branch]);
        $this->supervisor->forceFill(['approval_pin' => '4321'])->save();
        $this->till = app(Till::class);
    }

    private function atTill(callable $callback): mixed
    {
        $this->actingAs($this->cashier);

        return $this->business->run($callback);
    }

    private function terminal(): Terminal
    {
        return Terminal::find($this->terminal->id);
    }

    private function orderWith(string ...$prices): Order
    {
        $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::Takeaway);

        foreach ($prices as $price) {
            $this->till->addItem($order, $this->cashier, Product::factory()->create(['price' => $price]));
        }

        return $order->refresh();
    }

    private function payInFull(Order $order, Shift $shift): void
    {
        $this->till->takePayment($order->refresh(), $this->cashier, $shift, PaymentMethod::available()->first(), $order->total, null, (string) Str::ulid());
    }

    public function test_a_preset_discount_comes_off_before_sst(): void
    {
        $this->atTill(function (): void {
            $staff = DiscountPreset::create(['name' => 'Staff', 'type' => DiscountType::Percent, 'value' => '20', 'scope' => DiscountScope::Order]);
            $order = $this->orderWith('10.60', '10.60');

            $this->till->applyDiscount($order, $this->cashier, null, $staff);

            $order->refresh();
            // 21.20 less 20% is 16.96, which includes 0.96 SST; 16.96 rounds to 16.95.
            $this->assertSame('21.20', $order->subtotal);
            $this->assertSame('4.24', $order->discount_total);
            $this->assertSame('0.96', $order->sst);
            $this->assertSame('16.95', $order->total);

            // A discount follows the order as it changes.
            $this->till->addItem($order, $this->cashier, Product::factory()->create(['price' => '10.60']));
            $this->assertSame('6.36', $order->refresh()->discount_total);
        });
    }

    public function test_a_line_discount_and_an_order_discount_together(): void
    {
        $this->atTill(function (): void {
            RestaurantSetting::current()->update(['round_to_five_sen' => false]);
            $order = $this->orderWith('20.00', '10.00');
            $line = $order->lines->first();

            $this->till->applyDiscount($order, $this->supervisor, $line, null, DiscountType::Amount, '5.00', 'Burnt edge');
            $this->till->applyDiscount($order, $this->supervisor, null, null, DiscountType::Percent, '10', 'Regular');

            $order->refresh();
            // The line goes from 20 to 15; then 10% of the 25 left.
            $this->assertSame('7.50', $order->discount_total);
            $this->assertSame('22.50', $order->total);
            $this->assertSame('5.00', $line->fresh()->discount_total);
        });
    }

    public function test_a_typed_discount_needs_a_reason_and_a_supervisors_pin(): void
    {
        $this->atTill(function (): void {
            $order = $this->orderWith('10.00');

            try {
                $this->till->applyDiscount($order, $this->cashier, null, null, DiscountType::Percent, '50', '');
                $this->fail('A discount without a reason was accepted.');
            } catch (SaleException $exception) {
                $this->assertStringContainsString('reason', $exception->getMessage());
            }

            try {
                $this->till->applyDiscount($order, $this->cashier, null, null, DiscountType::Percent, '50', 'Complaint');
                $this->fail('A cashier gave a manual discount alone.');
            } catch (ApprovalRequired) {
            }

            try {
                $this->till->applyDiscount($order, $this->cashier, null, null, DiscountType::Percent, '50', 'Complaint', '0000');
                $this->fail('A wrong PIN was accepted.');
            } catch (SaleException $exception) {
                $this->assertSame('That PIN cannot approve this.', $exception->getMessage());
            }

            $discount = $this->till->applyDiscount($order, $this->cashier, null, null, DiscountType::Percent, '50', 'Complaint', '4321');

            $this->assertSame($this->supervisor->id, $discount->approved_by);
            $this->assertSame('5.00', $order->refresh()->discount_total);

            $audit = AuditLog::where('event', AuditEvent::DiscountGiven)->sole();
            $this->assertSame($this->supervisor->name, $audit->properties['approved_by']);
            $this->assertSame('Complaint', $audit->properties['reason']);
        });
    }

    public function test_a_cashiers_own_pin_cannot_approve(): void
    {
        $this->cashier->forceFill(['approval_pin' => '1111'])->save();

        $this->atTill(function (): void {
            $order = $this->orderWith('10.00');

            $this->expectException(SaleException::class);
            $this->till->applyDiscount($order, $this->cashier, null, null, DiscountType::Amount, '1', 'Test', '1111');
        });
    }

    public function test_a_sent_line_is_voided_with_approval_and_counts_for_nothing(): void
    {
        $this->atTill(function (): void {
            $order = $this->orderWith('10.00', '5.00');
            $this->till->sendToKitchen($order, $this->cashier);
            $line = $order->lines()->first();

            try {
                $this->till->voidItem($line, $this->cashier, 'Customer changed mind');
                $this->fail('A cashier voided a sent line alone.');
            } catch (ApprovalRequired) {
            }

            $this->till->voidItem($line->fresh(), $this->cashier, 'Customer changed mind', '4321');

            $line->refresh();
            $this->assertSame(KitchenStatus::Voided, $line->kitchen_status);
            $this->assertSame($this->supervisor->id, $line->void_approved_by);
            $this->assertSame('5.00', $order->refresh()->subtotal);
            $this->assertSame(1, AuditLog::where('event', AuditEvent::ItemVoided)->count());
        });
    }

    public function test_cancelling_an_unpaid_order(): void
    {
        $this->atTill(function (): void {
            // Nothing sent: the cashier may cancel alone.
            $draft = $this->orderWith('10.00');
            $this->till->cancelOrder($draft, $this->cashier, 'Walked out');
            $this->assertSame(OrderStatus::Cancelled, $draft->refresh()->status);

            // Something sent: it needs approval.
            $sent = $this->orderWith('10.00');
            $this->till->sendToKitchen($sent, $this->cashier);

            try {
                $this->till->cancelOrder($sent, $this->cashier, 'Walked out');
                $this->fail('A sent order was cancelled without approval.');
            } catch (ApprovalRequired) {
            }

            $this->till->cancelOrder($sent->refresh(), $this->cashier, 'Walked out', '4321');
            $this->assertSame($this->supervisor->id, $sent->refresh()->cancel_approved_by);
            $this->assertSame('0.00', $sent->total);
        });
    }

    public function test_an_order_with_payments_cannot_be_cancelled(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '0');
            $order = $this->orderWith('10.00');
            $this->till->takePayment($order, $this->cashier, $shift, PaymentMethod::available()->first(), '5.00', null, (string) Str::ulid());

            $this->expectException(SaleException::class);
            $this->till->cancelOrder($order->refresh(), $this->supervisor, 'Test');
        });
    }

    public function test_refunding_some_lines_in_cash_from_the_drawer(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '100.00');
            $order = $this->orderWith('10.00', '20.00');
            $this->payInFull($order, $shift);

            $order->refresh();
            $line = $order->lines->first();

            try {
                $this->till->refund($order, $this->cashier, $shift, 'Cold food', [$line->id => 1]);
                $this->fail('A cashier refunded alone.');
            } catch (ApprovalRequired) {
            }

            // Supervisors may approve refunds only if they hold the permission;
            // Managers and Owners do.
            $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
            $manager->forceFill(['approval_pin' => '9999'])->save();

            $refund = $this->till->refund($order, $this->cashier, $shift, 'Cold food', [$line->id => 1], pin: '9999');

            $this->assertSame('10.00', $refund->amount);
            $this->assertSame('BGR-RF000001', $refund->number_label);
            $this->assertSame([['id' => $line->id, 'name' => $line->name, 'quantity' => 1]], $refund->items);
            $this->assertSame(PaymentStatus::PartiallyRefunded, $order->refresh()->payment_status);
            $this->assertSame(1, $line->fresh()->refunded_quantity);
            // The cash came out of the drawer.
            $this->assertSame('120.00', $shift->expectedCash());

            // The same line cannot be refunded twice.
            try {
                $this->till->refund($order, $manager, $shift, 'Again', [$line->id => 1]);
                $this->fail('A line was refunded twice.');
            } catch (SaleException) {
            }

            $this->till->refund($order->refresh(), $manager, $shift, 'Goodwill', amount: '20.00');
            $this->assertSame(PaymentStatus::Refunded, $order->refresh()->payment_status);
            $this->assertSame(2, AuditLog::where('event', AuditEvent::RefundIssued)->count());
        });
    }

    public function test_a_refund_takes_its_share_of_tax_service_and_discounts(): void
    {
        $this->atTill(function (): void {
            Branch::find($this->branch->id)->update(['service_charge_rate' => '10']);
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '0');

            $order = $this->till->startOrder($this->terminal(), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, Product::factory()->create(['price' => '10.60']));
            $this->till->addItem($order, $this->cashier, Product::factory()->create(['price' => '10.60']));
            $this->payInFull($order, $shift);

            $order->refresh();
            // Paid 23.30 for two equal items: one is half, rounded to 5 sen.
            $this->assertSame('23.30', $order->paid);

            $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
            $refund = $this->till->refund($order, $manager, $shift, 'Wrong dish', [$order->lines->first()->id => 1]);

            $this->assertSame('11.65', $refund->amount);
        });
    }

    public function test_refunds_are_only_for_paid_orders_within_the_refund_period(): void
    {
        $this->atTill(function (): void {
            $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '0');

            $open = $this->orderWith('10.00');

            try {
                $this->till->refund($open, $manager, $shift, 'Test', amount: '1.00');
                $this->fail('An unpaid order was refunded.');
            } catch (SaleException) {
            }

            $paid = $this->orderWith('10.00');
            $this->payInFull($paid, $shift);
            $paid->refresh()->forceFill(['completed_at' => now()->subDays(31)])->save();

            try {
                $this->till->refund($paid, $manager, $shift, 'Late', amount: '1.00');
                $this->fail('An order paid 31 days ago was refunded.');
            } catch (SaleException $exception) {
                $this->assertStringContainsString('30 days', $exception->getMessage());
            }

            RestaurantSetting::current()->update(['refund_days' => 60]);
            $this->assertSame('1.00', $this->till->refund($paid, $manager, $shift, 'Late', amount: '1.00')->amount);
        });
    }

    public function test_a_drawer_difference_is_audited(): void
    {
        $this->atTill(function (): void {
            $shift = $this->till->openShift($this->terminal(), $this->cashier, '50.00');
            $this->till->closeShift($shift, $this->cashier, '45.00', 'Short');

            $audit = AuditLog::where('event', AuditEvent::CashDrawerDifference)->sole();
            $this->assertSame('-5.00', $audit->properties['difference']);
        });
    }
}
