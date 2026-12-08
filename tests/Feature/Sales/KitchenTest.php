<?php

namespace Tests\Feature\Sales;

use App\Enums\KitchenStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Plan;
use App\Enums\PrinterRole;
use App\Enums\PrintJobStatus;
use App\Enums\Role;
use App\Http\Middleware\EnsurePosTerminal;
use App\Livewire\Pos\KitchenBoard;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\KitchenScreen;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\Product;
use App\Models\Station;
use App\Models\Terminal;
use App\Models\User;
use App\Sales\Till;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class KitchenTest extends TestCase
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

        $this->withoutVite();

        $this->business = Business::factory()->onPlan(Plan::Growth)->create(['acronym' => 'KKB']);
        $this->branch = $this->branchIn($this->business, ['code' => 'BGR', 'name' => 'Bangsar']);
        $this->terminal = $this->terminalIn($this->business, $this->branch);
        $this->cashier = $this->userWithRole(Role::Cashier, $this->business, [$this->branch]);
        $this->till = app(Till::class);
    }

    private function in(callable $callback): mixed
    {
        $this->actingAs($this->cashier);

        return $this->business->run($callback);
    }

    /**
     * A kitchen and a bar, each with a printer, and a dish and a drink.
     *
     * @return array{kitchen: Station, bar: Station, dish: Product, drink: Product, kitchenPrinter: Printer, barPrinter: Printer}
     */
    private function kitchenSetUp(): array
    {
        $kitchen = Station::create(['name' => 'Kitchen']);
        $bar = Station::create(['name' => 'Bar']);

        $food = Category::factory()->create(['station_id' => $kitchen->id]);
        $drinks = Category::factory()->create(['station_id' => $bar->id]);

        $kitchenPrinter = Printer::create(['branch_id' => $this->branch->id, 'name' => 'Kitchen', 'role' => PrinterRole::Kitchen, 'host' => '192.168.1.50']);
        $kitchenPrinter->stations()->attach($kitchen);
        $barPrinter = Printer::create(['branch_id' => $this->branch->id, 'name' => 'Bar', 'role' => PrinterRole::Bar, 'host' => '192.168.1.51', 'paper_width' => 58]);
        $barPrinter->stations()->attach($bar);

        return [
            'kitchen' => $kitchen,
            'bar' => $bar,
            'dish' => Product::factory()->create(['category_id' => $food->id, 'name' => 'Mee Goreng', 'price' => '9.00']),
            'drink' => Product::factory()->create(['category_id' => $drinks->id, 'name' => 'Teh Tarik', 'price' => '3.00']),
            'kitchenPrinter' => $kitchenPrinter,
            'barPrinter' => $barPrinter,
        ];
    }

    public function test_each_line_goes_to_its_station_and_each_station_gets_a_ticket(): void
    {
        $this->in(function (): void {
            $setUp = $this->kitchenSetUp();
            // A product can choose another station than its category's.
            $special = Product::factory()->create(['category_id' => $setUp['dish']->category_id, 'station_id' => $setUp['bar']->id, 'name' => 'Cendol']);

            $order = $this->till->startOrder(Terminal::find($this->terminal->id), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, $setUp['dish'], 2, note: 'Less spicy');
            $this->till->addItem($order, $this->cashier, $setUp['drink']);
            $this->till->addItem($order, $this->cashier, $special);
            $this->till->sendToKitchen($order, $this->cashier);

            $this->assertSame(['Kitchen', 'Bar', 'Bar'], $order->lines()->pluck('station_name')->all());

            $kitchenTicket = PrintJob::where('printer_id', $setUp['kitchenPrinter']->id)->sole();
            $barTicket = PrintJob::where('printer_id', $setUp['barPrinter']->id)->sole();

            $this->assertSame('kitchen_ticket', $kitchenTicket->type);
            $this->assertSame('BGR-0001', $kitchenTicket->reference);
            $texts = collect($kitchenTicket->document['lines'])->pluck('text')->filter()->all();
            $this->assertContains('2 x Mee Goreng', $texts);
            $this->assertContains('   ** Less spicy **', $texts);
            $this->assertNotContains('1 x Teh Tarik', $texts);

            $barTexts = collect($barTicket->document['lines'])->pluck('text')->filter()->all();
            $this->assertContains('1 x Teh Tarik', $barTexts);
            $this->assertContains('1 x Cendol', $barTexts);

            // Sending again prints nothing new.
            $this->till->sendToKitchen($order, $this->cashier);
            $this->assertSame(2, PrintJob::count());
        });
    }

    public function test_a_void_prints_at_its_station(): void
    {
        $this->in(function (): void {
            $setUp = $this->kitchenSetUp();
            $order = $this->till->startOrder(Terminal::find($this->terminal->id), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, $setUp['dish']);
            $this->till->sendToKitchen($order, $this->cashier);

            $supervisor = $this->userWithRole(Role::Supervisor, $this->business, [$this->branch]);
            $this->till->voidItem($order->lines()->first(), $supervisor, 'Wrong table');

            $void = PrintJob::where('type', 'void_ticket')->sole();
            $this->assertSame($setUp['kitchenPrinter']->id, $void->printer_id);
            $this->assertContains('*** VOID ***', collect($void->document['lines'])->pluck('text')->all());
        });
    }

    public function test_receipts_refund_slips_and_shift_reports_print_at_the_terminals_printer(): void
    {
        $this->in(function (): void {
            $setUp = $this->kitchenSetUp();
            $counter = Printer::create(['branch_id' => $this->branch->id, 'name' => 'Counter', 'role' => PrinterRole::Receipt, 'host' => '192.168.1.60']);
            Terminal::find($this->terminal->id)->update(['receipt_printer_id' => $counter->id]);
            $terminal = Terminal::find($this->terminal->id);

            $shift = $this->till->openShift($terminal, $this->cashier, '50.00');
            $order = $this->till->startOrder($terminal, $this->cashier, OrderType::Takeaway);
            $this->till->addItem($order, $this->cashier, $setUp['dish']);
            $this->till->takePayment($order, $this->cashier, $shift, PaymentMethod::available()->first(), '10.00', null, (string) Str::ulid());

            // A takeaway paid before it was sent goes to the kitchen with its ticket.
            $this->assertSame(1, PrintJob::where('type', 'kitchen_ticket')->count());

            $receipt = PrintJob::where('type', 'receipt')->sole();
            $this->assertSame($counter->id, $receipt->printer_id);
            $this->assertSame('BGR-R000001', $receipt->reference);

            $manager = $this->userWithRole(Role::Manager, $this->business, [$this->branch]);
            $this->till->refund($order->refresh(), $manager, $shift, 'Cold', amount: '2.00');
            $this->assertSame($counter->id, PrintJob::where('type', 'refund_slip')->sole()->printer_id);

            $this->till->closeShift($shift, $this->cashier, '57.00');
            $report = PrintJob::where('type', 'shift_report')->sole();
            $this->assertContains('SHIFT REPORT (Z)', collect($report->document['lines'])->pluck('text')->all());
        });
    }

    public function test_without_printers_nothing_is_queued(): void
    {
        $this->in(function (): void {
            $order = $this->till->startOrder(Terminal::find($this->terminal->id), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, Product::factory()->create());
            $this->till->sendToKitchen($order, $this->cashier);

            $this->assertSame(0, PrintJob::count());
        });
    }

    public function test_the_gateway_collects_and_reports_its_branchs_jobs(): void
    {
        [$key, $job, $elsewhere] = $this->in(function (): array {
            $setUp = $this->kitchenSetUp();
            $branch = Branch::find($this->branch->id);
            $key = $branch->issueGatewayKey('KKB');

            $job = PrintJob::create(['branch_id' => $branch->id, 'printer_id' => $setUp['barPrinter']->id, 'type' => 'test', 'document' => ['version' => 1, 'lines' => []]]);

            // A job at another branch is never handed out.
            $other = $this->branchIn($this->business, ['code' => 'OTH']);
            $otherPrinter = Printer::create(['branch_id' => $other->id, 'name' => 'Other', 'role' => PrinterRole::Kitchen, 'host' => '10.0.0.1']);
            $elsewhere = PrintJob::create(['branch_id' => $other->id, 'printer_id' => $otherPrinter->id, 'type' => 'test', 'document' => ['version' => 1, 'lines' => []]]);

            return [$key, $job, $elsewhere];
        });

        $this->getJson('/api/gateway/v1/ping')->assertUnauthorized();
        $this->getJson('/api/gateway/v1/ping', ['Authorization' => 'Bearer kkb.'.$job->ulid.'.wrong'])->assertUnauthorized();

        $headers = ['Authorization' => "Bearer {$key}"];

        $this->getJson('/api/gateway/v1/ping', $headers)->assertOk()->assertJson(['branch' => 'Bangsar']);

        $this->postJson('/api/gateway/v1/jobs/claim', [], $headers)
            ->assertOk()
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.id', $job->ulid)
            ->assertJsonPath('jobs.0.printer.host', '192.168.1.51')
            ->assertJsonPath('jobs.0.printer.paper_width', 58);

        // Claimed jobs are not handed out twice.
        $this->postJson('/api/gateway/v1/jobs/claim', [], $headers)->assertJsonCount(0, 'jobs');

        $this->postJson("/api/gateway/v1/jobs/{$job->ulid}/printed", [], $headers)->assertOk();
        $this->assertSame(PrintJobStatus::Printed, $this->in(fn () => $job->fresh()->status));

        $this->postJson("/api/gateway/v1/jobs/{$elsewhere->ulid}/printed", [], $headers)->assertNotFound();
        $this->assertSame(PrintJobStatus::Queued, $this->in(fn () => $elsewhere->fresh()->status));
    }

    public function test_a_failed_or_abandoned_job_is_reported_and_offered_again(): void
    {
        [$key, $job] = $this->in(function (): array {
            $setUp = $this->kitchenSetUp();
            $key = Branch::find($this->branch->id)->issueGatewayKey('KKB');

            return [$key, PrintJob::create(['branch_id' => $this->branch->id, 'printer_id' => $setUp['kitchenPrinter']->id, 'type' => 'test', 'document' => ['version' => 1, 'lines' => []]])];
        });

        $headers = ['Authorization' => "Bearer {$key}"];

        $this->postJson('/api/gateway/v1/jobs/claim', [], $headers)->assertJsonCount(1, 'jobs');

        // Taken but never confirmed: offered again after two minutes.
        $this->travel(3)->minutes();
        $this->postJson('/api/gateway/v1/jobs/claim', [], $headers)->assertJsonCount(1, 'jobs');

        $this->postJson("/api/gateway/v1/jobs/{$job->ulid}/failed", ['error' => 'Paper out'], $headers)->assertOk();

        $job = $this->in(fn () => $job->fresh());
        $this->assertSame(PrintJobStatus::Failed, $job->status);
        $this->assertSame('Paper out', $job->error);
        $this->assertSame(2, $job->attempts);
    }

    public function test_a_new_gateway_key_stops_the_old_one(): void
    {
        [$old, $new] = $this->in(fn () => [Branch::find($this->branch->id)->issueGatewayKey('KKB'), Branch::find($this->branch->id)->issueGatewayKey('KKB')]);

        $this->getJson('/api/gateway/v1/ping', ['Authorization' => "Bearer {$old}"])->assertUnauthorized();
        $this->getJson('/api/gateway/v1/ping', ['Authorization' => "Bearer {$new}"])->assertOk();
    }

    public function test_kitchen_staff_choose_a_kitchen_screen_and_mark_lines_ready(): void
    {
        $kitchenStaff = $this->userWithRole(Role::Kitchen, $this->business, [$this->branch]);

        [$screen, $order] = $this->in(function (): array {
            $setUp = $this->kitchenSetUp();
            $screen = KitchenScreen::create(['branch_id' => $this->branch->id, 'name' => 'Hot kitchen', 'station_ids' => [$setUp['kitchen']->id]]);

            $order = $this->till->startOrder(Terminal::find($this->terminal->id), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, $setUp['dish']);
            $this->till->addItem($order, $this->cashier, $setUp['drink']);
            $this->till->sendToKitchen($order, $this->cashier);

            return [$screen, $order];
        });

        $this->actingAs($kitchenStaff);
        $this->get('/pos/terminal?switch=1')->assertOk()->assertSee('Hot kitchen')->assertSee('Kitchen screen');
        $this->post('/pos/terminal', ['device' => "screen:{$screen->id}"])->assertRedirect('/pos');
        $this->assertSame($screen->id, session(EnsurePosTerminal::SCREEN_SESSION_KEY));
        $this->get('/pos')->assertOk()->assertSee('Hot kitchen')->assertSee('Mee Goreng')->assertDontSee('Teh Tarik');

        $dish = $this->business->run(fn () => $order->lines()->where('name', 'Mee Goreng')->sole());

        $board = Livewire::test(KitchenBoard::class, ['screen' => $this->business->run(fn () => KitchenScreen::find($screen->id))])
            ->call('toggleLine', $dish->id)
            ->assertSet('message', '');

        $this->business->run(function () use ($dish, $order): void {
            $this->assertSame(KitchenStatus::Ready, $dish->fresh()->kitchen_status);
            // The drink is still being made at the bar, so the order is not ready yet.
            $this->assertSame(OrderStatus::Preparing, $order->fresh()->status);
        });

        $board->call('served', $order->id);
        $this->assertSame(KitchenStatus::Served, $this->business->run(fn () => $dish->fresh()->kitchen_status));

        // A bump made by mistake comes back.
        $board->assertSee('Recently served')->call('recall', $order->id);
        $this->assertSame(KitchenStatus::Ready, $this->business->run(fn () => $dish->fresh()->kitchen_status));
    }

    public function test_all_ready_makes_the_order_ready_when_every_station_is_done(): void
    {
        [$screen, $order] = $this->in(function (): array {
            $setUp = $this->kitchenSetUp();
            $order = $this->till->startOrder(Terminal::find($this->terminal->id), $this->cashier, OrderType::DineIn);
            $this->till->addItem($order, $this->cashier, $setUp['dish']);
            $this->till->addItem($order, $this->cashier, $setUp['drink']);
            $this->till->sendToKitchen($order, $this->cashier);

            return [KitchenScreen::create(['branch_id' => $this->branch->id, 'name' => 'Everything']), $order];
        });

        $this->actingAs($this->userWithRole(Role::Kitchen, $this->business, [$this->branch]));

        Livewire::test(KitchenBoard::class, ['screen' => $this->business->run(fn () => KitchenScreen::find($screen->id))])
            ->assertSee('Mee Goreng')
            ->assertSee('Teh Tarik')
            ->call('allReady', $order->id);

        $this->assertSame(OrderStatus::Ready, $this->business->run(fn () => $order->fresh()->status));
    }

    public function test_kitchen_screens_are_for_growth_and_above(): void
    {
        $starter = Business::factory()->create();
        $branch = $this->branchIn($starter);
        $starter->run(fn () => KitchenScreen::create(['branch_id' => $branch->id, 'name' => 'Starter screen']));
        $this->terminalIn($starter, $branch, ['name' => 'Till']);

        $this->actingAs($this->userWithRole(Role::Owner, $starter, [$branch]));

        $this->get('/pos/terminal?switch=1')->assertOk()->assertDontSee('Starter screen');
        $this->get('/admin/kitchen-screens')->assertForbidden();
        // Printers and stations are on every plan.
        $this->get('/admin/printers')->assertOk();
        $this->get('/admin/stations')->assertOk();
    }

    public function test_kitchen_set_up_pages_are_for_owners_and_managers(): void
    {
        $this->actingAs($this->userWithRole(Role::Manager, $this->business));
        foreach (['/admin/stations', '/admin/printers', '/admin/kitchen-screens', '/admin/print-jobs'] as $page) {
            $this->get($page)->assertOk();
        }

        $this->actingAs($this->userWithRole(Role::Supervisor, $this->business));
        $this->get('/admin/printers')->assertForbidden();
    }
}
