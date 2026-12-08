<?php

namespace Tests\Feature\Admin;

use App\Enums\DiscountScope;
use App\Enums\DiscountType;
use App\Enums\OrderType;
use App\Enums\Plan;
use App\Enums\Role;
use App\Filament\Pages\Reports as ReportsPage;
use App\Filament\Widgets\BestSellers;
use App\Filament\Widgets\TodaySales;
use App\Models\Branch;
use App\Models\Business;
use App\Models\DiscountPreset;
use App\Models\Modifier;
use App\Models\ModifierGroup;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\RestaurantSetting;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\User;
use App\Reports\ReportFilters;
use App\Reports\Reports;
use App\Reports\ReportTable;
use App\Sales\Till;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['acronym' => 'KKB', 'currency' => 'MYR', 'timezone' => 'Asia/Kuala_Lumpur']);
        $this->branch = $this->branchIn($this->business, ['name' => 'Bangsar', 'code' => 'BGR']);
        $this->owner = $this->userWithRole(Role::Owner, $this->business);
    }

    /**
     * Two paid orders and a refund at the branch, and one at a second
     * branch, made through the till.
     */
    private function sales(): void
    {
        $cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);
        $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
        $other = $this->branchIn($this->business, ['name' => 'Cheras', 'code' => 'CHR']);
        $terminal = $this->terminalIn($this->business, $this->branch);
        $otherTerminal = $this->terminalIn($this->business, $other);

        $this->actingAs($cashier);

        $this->business->run(function () use ($cashier, $manager, $terminal, $otherTerminal): void {
            RestaurantSetting::current()->update(['round_to_five_sen' => false]);
            $till = app(Till::class);
            $cash = PaymentMethod::available()->firstWhere('name', 'Cash');
            $card = PaymentMethod::available()->firstWhere('name', 'Card');

            $size = ModifierGroup::factory()->create(['name' => 'Size', 'min_select' => 1, 'max_select' => 1]);
            $large = Modifier::factory()->create(['modifier_group_id' => $size->id, 'name' => 'Large', 'price_delta' => '2.00']);
            $latte = Product::factory()->create(['name' => 'Latte', 'price' => '10.60']);
            $latte->modifierGroups()->attach($size);
            $nasi = Product::factory()->create(['name' => 'Nasi Lemak', 'price' => '21.20']);

            $terminal = Terminal::find($terminal->id);
            $shift = $till->openShift($terminal, $cashier, '100.00');

            // Order 1: two large lattes, paid in cash.
            $first = $till->startOrder($terminal, $cashier, OrderType::Takeaway);
            $till->addItem($first, $cashier, Product::find($latte->id), 2, [$large->id]);
            $till->takePayment($first, $cashier, $shift, $cash, $first->refresh()->total, null, (string) Str::ulid());

            // Order 2: a nasi lemak with a staff discount, paid by card; then
            // part of it refunded.
            $staff = DiscountPreset::create(['name' => 'Staff', 'type' => DiscountType::Percent, 'value' => '50', 'scope' => DiscountScope::Order]);
            $second = $till->startOrder($terminal, $cashier, OrderType::DineIn);
            $till->addItem($second, $cashier, Product::find($nasi->id));
            $till->applyDiscount($second, $cashier, null, $staff);
            $till->takePayment($second, $cashier, $shift, $card, $second->refresh()->total, 'APPR-1', (string) Str::ulid());
            $till->refund($second->refresh(), $manager, $shift, 'Cold', amount: '2.00');

            // An order still open is not a sale.
            $open = $till->startOrder($terminal, $cashier, OrderType::DineIn);
            $till->addItem($open, $cashier, Product::find($nasi->id));

            // Order 3, at the other branch.
            $otherTerminal = Terminal::find($otherTerminal->id);
            $otherShift = $till->openShift($otherTerminal, $manager, '0');
            $third = $till->startOrder($otherTerminal, $manager, OrderType::Takeaway);
            $till->addItem($third, $manager, Product::find($nasi->id));
            $till->takePayment($third, $manager, $otherShift, $cash, $third->refresh()->total, null, (string) Str::ulid());
        });
    }

    private function report(string $report, ?int $branch = null): ReportTable
    {
        $this->actingAs($this->owner);

        return $this->business->run(fn () => app(Reports::class)->run($report, ReportFilters::for($this->owner, today()->toDateString(), today()->toDateString(), $branch)));
    }

    public function test_the_sales_summary_adds_up(): void
    {
        $this->sales();

        $totals = $this->report('summary', $this->branch->id)->totals;

        // 2 × (10.60 + 2.00) = 25.20; 21.20 less 50% = 10.60; both include SST.
        $this->assertSame(2, $totals['orders']);
        $this->assertSame('46.40', $totals['gross']);
        $this->assertSame('10.60', $totals['discounts']);
        $this->assertSame('35.80', $totals['total']);
        $this->assertSame('2.00', $totals['refunds']);
        $this->assertSame('33.80', $totals['net']);
        // SST inside 25.20 is 1.43, inside 10.60 is 0.60.
        $this->assertSame('2.03', $totals['sst']);

        // All branches together include the other branch's sale.
        $this->assertSame(3, $this->report('summary')->totals['orders']);
    }

    public function test_products_categories_modifiers_and_payments(): void
    {
        $this->sales();

        $products = collect($this->report('products', $this->branch->id)->rows)->keyBy('product');
        $this->assertSame(2, $products['Latte']['sold']);
        $this->assertSame('25.20', $products['Latte']['sales']);
        $this->assertSame(1, $products['Nasi Lemak']['sold']);

        $modifiers = $this->report('modifiers', $this->branch->id)->rows;
        $this->assertSame([['group' => 'Size', 'option' => 'Large', 'times' => 2, 'added' => '4.00']], $modifiers);

        $payments = collect($this->report('payments', $this->branch->id)->rows)->keyBy('method');
        $this->assertSame('25.20', $payments['Cash']['amount']);
        $this->assertSame('10.60', $payments['Card']['amount']);
        $this->assertSame('-2.00', $payments['Cash refunds']['amount']);

        $this->assertNotEmpty($this->report('categories', $this->branch->id)->rows);
        $this->assertSame(2, array_sum(array_column($this->report('hours', $this->branch->id)->rows, 'orders')));
    }

    public function test_staff_corrections_sst_and_shifts(): void
    {
        $this->sales();

        $staff = collect($this->report('staff', $this->branch->id)->rows);
        $this->assertSame(2, $staff->firstWhere('orders', 2)['orders']);
        $this->assertSame('2.00', $staff->firstWhere('refunds', '2.00')['refunds']);

        $corrections = collect($this->report('corrections', $this->branch->id)->rows)->pluck('kind')->sort()->values()->all();
        $this->assertSame(['Discount (preset)', 'Refund'], $corrections);

        $sst = $this->report('sst', $this->branch->id)->totals;
        $this->assertSame('2.03', $sst['sst']);
        $this->assertSame('33.77', $sst['taxable']);

        $shifts = $this->report('shifts', $this->branch->id)->rows;
        $this->assertCount(1, $shifts);
        // Float 100 plus 25.20 cash, less the 2.00 cash refund.
        $this->assertSame('123.20', $shifts[0]['expected']);
    }

    public function test_branches_compared_and_the_group_report_follow_the_plan(): void
    {
        $this->sales();

        $branches = collect($this->report('branches')->rows)->keyBy('branch');
        $this->assertSame('33.80', $branches['Bangsar']['net']);
        $this->assertSame('21.20', $branches['Cheras']['net']);

        $this->actingAs($this->owner);
        $available = $this->business->run(fn () => array_keys(Reports::available($this->owner)));
        $this->assertContains('branches', $available);
        // The group report is for Enterprise.
        $this->assertNotContains('group', $available);

        // As on the next request, when the business is loaded afresh.
        $this->business->subscription->update(['plan' => Plan::Enterprise]);
        app(TenantContext::class)->business()->unsetRelation('subscription');
        $this->assertContains('group', $this->business->run(fn () => array_keys(Reports::available($this->owner))));
        $this->assertSame('55.00', $this->report('group')->totals['net']);
    }

    public function test_the_reports_page_shows_the_report_and_switches_between_them(): void
    {
        $this->sales();
        $this->actingAs($this->owner);

        $this->get('/admin/reports')->assertOk()->assertSee('Sales summary')->assertSee('Net takings');

        Livewire::test(ReportsPage::class)
            ->call('range', 'today')
            ->assertSee('55.00')
            ->call('show', 'products')
            ->assertSee('Latte')
            ->set('branch', $this->branch->id)
            ->assertSee('Bangsar · ')
            ->assertDontSee('2 branches · ')
            ->call('show', 'payments')
            ->assertSee('Cash refunds');
    }

    public function test_reports_download_as_excel_and_pdf(): void
    {
        $this->sales();
        $this->actingAs($this->owner);

        $xlsx = $this->get(route('reports.export', ['report' => 'products', 'format' => 'xlsx', 'from' => today()->toDateString(), 'to' => today()->toDateString()]));
        $xlsx->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($xlsx->baseResponse->getFile()->getPathname()));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('Latte', $sheet);
        $this->assertStringContainsString('<v>25.2</v>', $sheet);
        $this->assertNotFalse($zip->getFromName('xl/workbook.xml'));

        $pdf = $this->get(route('reports.export', ['report' => 'summary', 'format' => 'pdf', 'from' => today()->toDateString(), 'to' => today()->toDateString()]));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->baseResponse->getContent());
    }

    public function test_who_sees_which_reports(): void
    {
        $supervisor = $this->userWithRole(Role::Supervisor, $this->business, [$this->branch]);
        $cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);

        $this->actingAs($supervisor);
        $this->assertSame(['shifts'], $this->business->run(fn () => array_keys(Reports::available($supervisor))));
        $this->get('/admin/reports')->assertOk();
        $this->get(route('reports.export', ['report' => 'summary', 'format' => 'pdf']))->assertForbidden();
        $this->get(route('reports.export', ['report' => 'shifts', 'format' => 'xlsx']))->assertOk();

        $this->actingAs($cashier);
        $this->get(route('reports.export', ['report' => 'shifts', 'format' => 'xlsx']))->assertForbidden();

        auth()->logout();
        $this->get(route('reports.export', ['report' => 'summary', 'format' => 'pdf']))->assertForbidden();
    }

    public function test_a_manager_sees_only_their_own_branches(): void
    {
        $this->sales();
        $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
        $this->actingAs($manager);

        $totals = $this->business->run(fn () => app(Reports::class)->run('summary', ReportFilters::for($manager, today()->toDateString(), today()->toDateString(), null))->totals);
        $this->assertSame(2, $totals['orders']);

        // Asking for a branch they do not work in falls back to their own.
        $cheras = $this->business->run(fn () => Branch::where('code', 'CHR')->value('id'));
        $this->assertSame(2, $this->business->run(fn () => app(Reports::class)->run('summary', ReportFilters::for($manager, today()->toDateString(), today()->toDateString(), $cheras))->totals['orders']));
    }

    public function test_the_dashboard_shows_todays_sales(): void
    {
        $this->sales();
        $this->actingAs($this->owner);

        $this->get('/admin')->assertOk();
        Livewire::test(TodaySales::class)->assertSee('Net takings today')->assertSee('MYR 55.00');
        Livewire::test(BestSellers::class)->assertSee('Nasi Lemak');
    }

    public function test_an_x_report_prints_while_the_shift_is_open(): void
    {
        $this->sales();
        $this->actingAs($this->owner);

        $shift = $this->business->run(fn () => Shift::whereNull('closed_at')->first());

        $this->get(route('pos.shift-report', $shift->ulid))
            ->assertOk()
            ->assertSee('X REPORT')
            ->assertSee('Shift still open');
    }

    public function test_today_is_the_branchs_business_day_not_the_servers_date(): void
    {
        $this->actingAs($this->owner);

        // 05:00 on 1 November in Kuala Lumpur, after the 04:00 start of the
        // business day, is still 31 October on the server's UTC clock.
        $this->travelTo(CarbonImmutable::parse('2026-11-01 05:00', 'Asia/Kuala_Lumpur'));

        $this->assertSame('2026-10-31', now()->toDateString());
        $this->assertSame('2026-11-01', $this->business->run(fn () => ReportFilters::today($this->owner)->toDateString()));

        Livewire::test(ReportsPage::class)->call('range', 'yesterday')->assertSet('from', '2026-10-31')->assertSet('to', '2026-10-31');
    }
}
