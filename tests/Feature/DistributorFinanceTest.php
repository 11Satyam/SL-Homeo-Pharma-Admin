<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Distributor;
use App\Models\DistributorInvoice;
use App\Models\DistributorPayment;
use App\Models\DistributorPaymentReminder;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use App\Services\DistributorAccounts;
use App\Services\DistributorBilling;
use App\Services\StockService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** Company → distributor receivables: invoices from dispatched transfers, payments, allocation, advances, reversals, reports. */
class DistributorFinanceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Location $wh;

    /** @var array<string, Product> A ₹500, B ₹600, C ₹500 — no GST, so the figures read like the spec's examples. */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Admin', 'email' => 'admin@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($this->admin);
        $this->wh = Location::create(['name' => 'Main Warehouse', 'type' => 'warehouse']);
        foreach (['A' => 500, 'B' => 600, 'C' => 500] as $k => $price) {
            $this->p[$k] = Product::create(['name' => "Product {$k}", 'sku' => "SKU-{$k}", 'selling_price' => $price, 'tax_rate' => 0]);
            app(StockService::class)->move($this->p[$k]->id, Location::system('external'), $this->wh, 10000, 'opening', "open-{$k}");
        }
    }

    private function distributor(string $name, ?string $phone = '98765 43210'): Distributor
    {
        $d = Distributor::create(['business_name' => $name, 'phone' => $phone, 'payment_terms_days' => 30]);
        Location::create(['name' => $name, 'type' => 'distributor', 'distributor_id' => $d->id]);

        return $d;
    }

    /** Transfer → approve → dispatch; returns the invoice raised at dispatch. */
    private function ship(Distributor $d, array $qty, array $discounts = []): DistributorInvoice
    {
        $tr = app(TransferService::class);
        $lines = [];
        foreach ($qty as $k => $q) {
            $lines[$this->p[$k]->id] = $q;
        }
        $t = $tr->create($this->wh, $d->location()->first(), $lines, null, collect($discounts)->mapWithKeys(fn ($v, $k) => [$this->p[$k]->id => $v])->all());
        $tr->approve($t);
        $tr->dispatch($t);

        return DistributorInvoice::where('transfer_id', $t->id)->firstOrFail();
    }

    private function pay(Distributor $d, string $amount, array $alloc = [], bool $auto = false, array $extra = []): DistributorPayment
    {
        return app(DistributorBilling::class)->recordPayment($d, ['payment_date' => today()->toDateString(), 'amount' => $amount, 'method' => 'cash'] + $extra, $alloc, $auto)[0];
    }

    private function acc(Distributor $d): object
    {
        return app(DistributorAccounts::class)->account($d);
    }

    private function inv(DistributorInvoice $i): DistributorInvoice
    {
        return $i->fresh();
    }

    // 1
    public function test_new_distributor_receives_stock_worth_50000(): void
    {
        $d = $this->distributor('Sharma Medical');
        $i = $this->ship($d, ['A' => 100]);

        $this->assertSame('50000.00', (string) $i->total);
        $this->assertSame($i->transfer->invoiceNumber(), $i->number);
        $this->assertSame(today()->addDays(30)->toDateString(), $i->due_date->toDateString());
        $this->assertSame('50000.00', $i->pendingAmount());
        $this->assertSame('unpaid', $i->paymentStatus());
        $this->assertCount(1, $i->items);
        $this->assertSame(100, $i->items[0]->qty);
        $acc = $this->acc($d);
        $this->assertSame(['50000.00', '0.00', '50000.00', 'unpaid'], [$acc->invoiced, $acc->received, $acc->pending, $acc->status]);
        $this->assertTrue(AuditLog::where('action', 'finance.invoice.created')->where('entity_id', $i->id)->exists());
        // Stock logic untouched: warehouse down, transit up.
        $this->assertSame(9900, (int) $this->wh->balances()->where('product_id', $this->p['A']->id)->value('qty'));
    }

    public function test_spec_example_three_products_rates_discounts_and_gst_are_snapshotted(): void
    {
        $d = $this->distributor('Sharma Medical');
        $i = $this->ship($d, ['A' => 100, 'B' => 100, 'C' => 80]);
        $this->assertSame('150000.00', (string) $i->total); // 50,000 + 60,000 + 40,000
        $this->pay($d, '100000', auto: true);
        $this->assertSame('50000.00', $this->inv($i)->pendingAmount());

        // Discount and GST are carried from the transfer line: 10 × ₹600 = 6000, −10% = 5400, +12% GST = 6048.
        $this->p['B']->update(['tax_rate' => 12]);
        $j = $this->ship($d, ['B' => 10], ['B' => 10]);
        $this->assertSame(['6000.00', '600.00', '5400.00', '648.00', '6048.00'], [(string) $j->gross, (string) $j->discount, (string) $j->taxable, (string) $j->tax, (string) $j->total]);
        $this->p['B']->update(['selling_price' => 999]);
        $this->assertSame('6048.00', (string) $j->fresh()->total, 'later price changes never alter an invoice');
    }

    // 2
    public function test_distributor_pays_the_full_50000(): void
    {
        $d = $this->distributor('Gupta Pharma');
        $i = $this->ship($d, ['A' => 100]);
        $p = $this->pay($d, '50000', [$i->id => '50000']);

        $this->assertSame('paid', $this->inv($i)->paymentStatus());
        $this->assertSame('0.00', $p->unallocated());
        $acc = $this->acc($d);
        $this->assertSame(['50000.00', '0.00', 'paid'], [$acc->received, $acc->pending, $acc->status]);
        $this->assertMatchesRegularExpression('/^DP-\d{6}-\d{6}$/', $p->receipt_number);
    }

    // 3
    public function test_partial_payment_20000_against_50000(): void
    {
        $d = $this->distributor('Verma Distributors');
        $i = $this->ship($d, ['A' => 100]);
        $this->pay($d, '20000', [$i->id => '20000']);

        $i = $this->inv($i);
        $this->assertSame(['20000.00', '30000.00', 'partial'], [$i->paidAmount(), $i->pendingAmount(), $i->paymentStatus()]);
        $this->assertSame(['30000.00', 'partial'], [$this->acc($d)->pending, $this->acc($d)->status]);
    }

    // 4
    public function test_multiple_installments_settle_the_invoice(): void
    {
        $d = $this->distributor('City Medical');
        $i = $this->ship($d, ['A' => 100]);
        foreach (['20000', '10000.50', '19999.50'] as $amt) {
            $this->pay($d, $amt, [$i->id => $amt]);
        }
        $i = $this->inv($i);
        $this->assertCount(3, $i->allocations);
        $this->assertSame(['50000.00', '0.00', 'paid'], [$i->paidAmount(), $i->pendingAmount(), $i->paymentStatus()]);

        // Nothing more can be allocated to a settled invoice.
        $this->expectException(ValidationException::class);
        $this->pay($d, '1', [$i->id => '1']);
    }

    // 5
    public function test_advance_payment_without_an_invoice(): void
    {
        $d = $this->distributor('Advance Agency');
        $p = $this->pay($d, '30000');

        $this->assertSame('30000.00', $p->unallocated());
        $acc = $this->acc($d);
        $this->assertSame(['0.00', '30000.00', '30000.00', '0.00', '30000.00'], [$acc->invoiced, $acc->received, $acc->advance, $acc->pending, $acc->credit]);
        $this->assertSame('-30000.00', app(DistributorAccounts::class)->ledger($d)['closing']);
    }

    // 6
    public function test_advance_is_allocated_to_a_new_invoice(): void
    {
        $d = $this->distributor('Advance Agency');
        $p = $this->pay($d, '30000');
        $i = $this->ship($d, ['A' => 100]);

        // Before allocation the distributor already owes only the difference.
        $this->assertSame(['20000.00', '50000.00'], [$this->acc($d)->pending, $this->acc($d)->invoice_pending]);
        $this->assertSame('30000.00', app(DistributorBilling::class)->applyAdvances($d));

        $this->assertSame(['30000.00', '20000.00', 'partial'], [$this->inv($i)->paidAmount(), $this->inv($i)->pendingAmount(), $this->inv($i)->paymentStatus()]);
        $this->assertSame('0.00', $p->fresh()->unallocated());
        $this->assertSame(['20000.00', '0.00'], [$this->acc($d)->pending, $this->acc($d)->advance]);
    }

    // 7
    public function test_one_payment_split_across_two_invoices(): void
    {
        $d = $this->distributor('Split Pharma');
        $i1 = $this->ship($d, ['A' => 100]);   // 50,000
        $i2 = $this->ship($d, ['B' => 100]);   // 60,000
        $p = $this->pay($d, '80000', [$i1->id => '50000', $i2->id => '30000']);

        $this->assertSame('paid', $this->inv($i1)->paymentStatus());
        $this->assertSame(['30000.00', 'partial'], [$this->inv($i2)->pendingAmount(), $this->inv($i2)->paymentStatus()]);
        $this->assertCount(2, $p->allocations);
        $this->assertSame('30000.00', $this->acc($d)->pending);
    }

    public function test_auto_allocation_pays_oldest_due_first_and_keeps_the_rest_as_advance(): void
    {
        $d = $this->distributor('Fifo Pharma');
        $old = $this->ship($d, ['A' => 10]);  // 5,000
        $this->travel(2)->days();
        $new = $this->ship($d, ['A' => 10]);  // 5,000
        $p = $this->pay($d, '12000', auto: true);

        $this->assertSame(['paid', 'paid'], [$this->inv($old)->paymentStatus(), $this->inv($new)->paymentStatus()]);
        $this->assertSame('2000.00', $p->unallocated());
        $this->assertSame(['0.00', '2000.00'], [$this->acc($d)->pending, $this->acc($d)->credit]);
    }

    public function test_allocations_can_never_exceed_the_payment_or_the_invoice(): void
    {
        $d = $this->distributor('Guard Pharma');
        $i1 = $this->ship($d, ['A' => 100]);
        $i2 = $this->ship($d, ['A' => 10]); // 5,000

        try {
            $this->pay($d, '10000', [$i1->id => '6000', $i2->id => '5000']);
            $this->fail('over-allocation of the payment must be rejected');
        } catch (ValidationException) {
        }
        try {
            $this->pay($d, '10000', [$i2->id => '6000']);
            $this->fail('allocation above the invoice pending must be rejected');
        } catch (ValidationException) {
        }
        $this->assertSame(0, DistributorPayment::count(), 'a rejected allocation rolls back the whole payment');

        // Another distributor's invoice cannot be paid from this payment.
        $other = $this->distributor('Other Pharma');
        $foreign = $this->ship($other, ['A' => 1]);
        $p = $this->pay($d, '500');
        $this->expectException(ValidationException::class);
        app(DistributorBilling::class)->allocate($p, [$foreign->id => '500']);
    }

    // 8
    public function test_multiple_invoices_and_distributors_with_outstanding_balances(): void
    {
        $a = $this->distributor('Alpha');
        $b = $this->distributor('Beta');
        $a1 = $this->ship($a, ['A' => 100]);         // 50,000
        $this->ship($a, ['B' => 50]);                // 30,000
        $b1 = $this->ship($b, ['C' => 100]);         // 50,000
        $this->pay($a, '20000', [$a1->id => '20000']);
        $this->pay($b, '50000', [$b1->id => '50000']);

        $acc = app(DistributorAccounts::class);
        $this->assertSame(['60000.00', 2], [$acc->account($a)->pending, $acc->account($a)->open_invoices]);
        $this->assertSame(['0.00', 'paid'], [$acc->account($b)->pending, $acc->account($b)->status]);
        $k = $acc->kpis();
        $this->assertSame(['130000.00', '70000.00', '60000.00', 1], [$k['invoiced'], $k['received'], $k['pending'], $k['owing']]);
        $this->assertSame(250, $k['units']); // 100 A + 50 B + 100 C
    }

    // 9
    public function test_invoice_becomes_overdue_after_its_due_date(): void
    {
        $d = $this->distributor('Late Pharma');
        $i = $this->ship($d, ['A' => 100]);
        $this->pay($d, '10000', [$i->id => '10000']);

        $this->travel(30)->days();
        $this->assertFalse($this->inv($i)->isOverdue(), 'due today is not overdue');
        $this->travel(5)->days();

        $i = $this->inv($i);
        $this->assertSame(['overdue', 5], [$i->paymentStatus(), $i->daysOverdue()]);
        $this->assertSame(1, DistributorInvoice::overdue()->count());
        $acc = $this->acc($d);
        $this->assertSame(['40000.00', 'overdue', 5], [$acc->overdue, $acc->status, $acc->days_overdue]);
        $this->assertSame('40000.00', app(DistributorAccounts::class)->kpis()['overdue']);
    }

    // 10
    public function test_payment_reversal_restores_the_balance_with_an_audit_trail(): void
    {
        $d = $this->distributor('Bounce Pharma');
        $i = $this->ship($d, ['A' => 100]);
        $p = $this->pay($d, '20000', [$i->id => '20000'], extra: ['method' => 'cheque', 'transaction_ref' => 'CHQ-001']);

        app(DistributorBilling::class)->reversePayment($p, 'Cheque bounced');

        $p->refresh();
        $this->assertSame(['reversed', 'Cheque bounced', $this->admin->id], [$p->status, $p->reversal_reason, $p->reversed_by]);
        $this->assertSame(['50000.00', 'unpaid'], [$this->inv($i)->pendingAmount(), $this->inv($i)->paymentStatus()]);
        $this->assertNotNull($p->allAllocations()->first()->reversed_at, 'allocations are kept, flagged reversed');
        $this->assertSame(['0.00', '50000.00'], [$this->acc($d)->received, $this->acc($d)->pending]);
        $this->assertTrue(AuditLog::where('action', 'finance.payment.reversed')->where('entity_id', $p->id)->exists());

        $ledger = app(DistributorAccounts::class)->ledger($d);
        $this->assertSame(['invoice', 'payment', 'payment_reversed'], $ledger['entries']->pluck('kind')->all());
        $this->assertSame(['50000.00', '30000.00', '50000.00'], $ledger['entries']->pluck('balance')->all());

        // The cheque number is free again for the re-presented cheque, and a reversal cannot be repeated.
        $this->pay($d, '20000', [$i->id => '20000'], extra: ['method' => 'cheque', 'transaction_ref' => 'CHQ-001']);
        $this->expectException(RuntimeException::class);
        app(DistributorBilling::class)->reversePayment($p, 'Again');
    }

    public function test_released_allocation_returns_to_advance_and_invoice_can_then_be_cancelled(): void
    {
        $d = $this->distributor('Fix Pharma');
        $i = $this->ship($d, ['A' => 100]);
        $p = $this->pay($d, '20000', [$i->id => '20000']);
        $billing = app(DistributorBilling::class);

        try {
            $billing->cancelInvoice($i, 'Wrong distributor');
            $this->fail('an invoice with payments allocated cannot be cancelled');
        } catch (RuntimeException) {
        }
        $billing->releaseAllocation($p->allocations()->first(), 'Allocated by mistake');
        $this->assertSame('20000.00', $p->fresh()->unallocated());
        $billing->cancelInvoice($i, 'Wrong distributor');

        $acc = $this->acc($d);
        $this->assertSame(['0.00', '20000.00', '0.00'], [$acc->invoiced, $acc->advance, $acc->pending]);
        $ledger = app(DistributorAccounts::class)->ledger($d);
        $this->assertSame(['invoice', 'payment', 'invoice_cancelled'], $ledger['entries']->pluck('kind')->all());
        $this->assertSame('-20000.00', $ledger['closing']);
    }

    // 11
    public function test_dashboard_totals_match_distributor_wise_totals(): void
    {
        $a = $this->distributor('Alpha');
        $b = $this->distributor('Beta');
        $this->ship($a, ['A' => 100]);
        $this->ship($b, ['B' => 100]);
        $this->pay($a, '20000', auto: true);
        $this->pay($b, '75000', auto: true); // 15,000 over: Beta is in credit, not negative outstanding

        $kpis = $this->get(route('erp.dashboard'))->assertOk()->assertSee('Financial overview')->viewData('finance');
        $page = $this->get(route('erp.finance'))->assertOk();
        $totals = $page->viewData('totals');
        $rows = $page->viewData('rows');

        $sum = fn ($k) => number_format($rows->getCollection()->sum(fn ($r) => (float) $r->{$k}), 2, '.', '');
        foreach (['invoiced', 'received', 'pending', 'overdue'] as $k) {
            $this->assertSame($kpis[$k], $totals[$k], "dashboard {$k} = table total");
            $this->assertSame($totals[$k], $sum($k), "table total {$k} = sum of rows");
        }
        $this->assertSame(['110000.00', '95000.00', '30000.00'], [$kpis['invoiced'], $kpis['received'], $kpis['pending']]);
        $page->assertSee('₹30,000')->assertSee('₹1,10,000');
    }

    // 12
    public function test_exported_reports_match_database_calculations(): void
    {
        $a = $this->distributor('Alpha');
        $i = $this->ship($a, ['A' => 100, 'B' => 100, 'C' => 80]); // 1,50,000
        $this->pay($a, '100000', [$i->id => '100000']);

        // Distributor-wise (PDF/print view).
        $view = $this->get(route('erp.finance', ['format' => 'pdf']))->assertOk();
        $this->assertSame([150000.0, 100000.0, 0.0, 50000.0], array_slice($view->viewData('rows')[0], 4, 4));
        $this->assertSame([150000.0, 100000.0, 0.0, 50000.0], array_slice($view->viewData('foot'), 4, 4));

        // Invoice-wise Excel: the sheet carries the same numbers as the database.
        $res = $this->get(route('erp.finance.report', ['format' => 'xlsx']))->assertOk();
        $zip = new ZipArchive;
        $zip->open($res->baseResponse->getFile()->getPathname());
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        foreach ([$i->number, '<v>150000</v>', '<v>100000</v>', '<v>50000</v>', 'Part paid'] as $needle) {
            $this->assertStringContainsString($needle, $sheet);
        }

        // Summary report and ledger export agree with the account.
        $summary = $this->get(route('erp.finance.report', ['view' => 'summary', 'format' => 'pdf']))->assertOk();
        $this->assertSame(50000.0, $summary->viewData('foot')[5]);
        $ledger = $this->get(route('erp.finance.distributor', [$a, 'tab' => 'ledger', 'format' => 'pdf']))->assertOk();
        $this->assertSame((float) $this->acc($a)->pending, $ledger->viewData('foot')[4]);
    }

    public function test_only_distributor_transfers_are_billed_and_only_once(): void
    {
        $wh2 = Location::create(['name' => 'Branch WH', 'type' => 'warehouse']);
        $tr = app(TransferService::class);
        $t = $tr->create($this->wh, $wh2, [$this->p['A']->id => 5]);
        $tr->approve($t);
        $tr->dispatch($t);
        $this->assertSame(0, DistributorInvoice::count(), 'warehouse-to-warehouse transfers are not billed');

        $d = $this->distributor('Once Pharma');
        $i = $this->ship($d, ['A' => 1]);
        $this->assertSame($i->id, app(DistributorBilling::class)->invoiceForTransfer($i->transfer)->id);
        $this->assertSame(1, DistributorInvoice::count());
    }

    // ---------- HTTP: validation, duplicates, uploads, permissions, reminders, pages ----------
    public function test_record_payment_form_validates_uploads_proof_and_blocks_duplicates(): void
    {
        Storage::fake('local');
        $d = $this->distributor('Form Pharma');
        $i = $this->ship($d, ['A' => 100]);
        $url = route('erp.finance.payments.store', $d);
        $base = ['payment_date' => today()->toDateString(), 'amount' => '20000', 'method' => 'upi', 'alloc_mode' => 'manual', 'alloc' => [$i->id => '20000']];

        $this->post($url, $base + ['key' => 'k0'])->assertSessionHasErrors('transaction_ref');
        $this->post($url, ['payment_date' => today()->addDay()->toDateString()] + $base + ['transaction_ref' => 'U1', 'key' => 'k0'])->assertSessionHasErrors('payment_date');
        $this->post($url, ['amount' => '-5'] + $base + ['transaction_ref' => 'U1', 'key' => 'k0'])->assertSessionHasErrors('amount');
        $this->post($url, $base + ['transaction_ref' => 'U1', 'key' => 'k0', 'proof' => UploadedFile::fake()->create('run.exe', 10, 'application/octet-stream')])->assertSessionHasErrors('proof');
        $this->assertSame(0, DistributorPayment::count());

        $ok = $base + ['transaction_ref' => 'UTR123456', 'key' => 'k1', 'proof' => UploadedFile::fake()->image('upi.jpg')];
        $this->post($url, $ok)->assertSessionHasNoErrors()->assertSessionHas('status');
        $p = DistributorPayment::firstOrFail();
        Storage::disk('local')->assertExists($p->proof_path);
        $this->assertSame('30000.00', $this->inv($i)->pendingAmount());

        // Same form submitted twice (same key) → recorded once.
        $this->post($url, $ok)->assertSessionHas('status', fn ($s) => str_contains($s, 'not recorded twice'));
        // Same UTR on a new form → rejected.
        $this->post($url, ['key' => 'k2', 'proof' => null] + $ok)->assertSessionHasErrors('transaction_ref');
        $this->assertSame(1, DistributorPayment::count());

        $this->get(route('erp.finance.proof', $p))->assertOk()->assertDownload();
        $this->get(route('erp.finance.receipt', $p))->assertOk()->assertSee($p->receipt_number)->assertSee('UTR123456');
    }

    public function test_finance_is_hidden_from_distributors_and_read_only_for_viewers(): void
    {
        $d = $this->distributor('Perm Pharma');
        $i = $this->ship($d, ['A' => 10]);
        $p = $this->pay($d, '1000', [$i->id => '1000']);
        $owner = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $d->id]);
        $staff = User::create(['name' => 'Staff', 'email' => 's@x.test', 'password' => 'secret-password', 'role' => 'staff', 'distributor_id' => $d->id]);
        $viewer = User::create(['name' => 'Viewer', 'email' => 'v@x.test', 'password' => 'secret-password', 'role' => 'viewer']);
        $accounts = User::create(['name' => 'Acc', 'email' => 'acc@x.test', 'password' => 'secret-password', 'role' => 'accounts_manager']);
        $post = fn () => $this->post(route('erp.finance.payments.store', $d), ['payment_date' => today()->toDateString(), 'amount' => '10', 'method' => 'cash', 'alloc_mode' => 'advance', 'key' => (string) Str::uuid()]);

        foreach ([$owner, $staff] as $u) {
            $this->actingAs($u);
            $this->get(route('erp.finance'))->assertForbidden();
            $this->get(route('erp.finance.invoice', $i))->assertForbidden();
            $this->get(route('erp.finance.receipt', $p))->assertForbidden();
            $post()->assertForbidden();
            $this->get(route('erp.dashboard'))->assertOk()->assertViewHas('finance', null);
        }
        $this->actingAs($viewer);
        $this->get(route('erp.finance.distributor', $d))->assertOk()->assertDontSee('Record payment');
        $post()->assertForbidden();
        $this->post(route('erp.finance.payments.reverse', $p), ['reason' => 'Nope nope'])->assertForbidden();

        $this->actingAs($accounts);
        $post()->assertSessionHasNoErrors();
        $this->assertSame(2, DistributorPayment::count());
    }

    public function test_whatsapp_and_copy_reminders_are_logged(): void
    {
        $d = $this->distributor('Remind Pharma', '+91 98765-43210');
        $i = $this->ship($d, ['A' => 100]);
        $this->pay($d, '20000', [$i->id => '20000']);
        $msg = app(DistributorAccounts::class)->reminderMessage($d, $i);
        foreach (['Dear Remind Pharma', 'Invoice: '.$i->number, 'Invoice Amount: ₹50,000', 'Amount Received: ₹20,000', 'Outstanding Amount: ₹30,000', 'SL Homoeo Pharma'] as $part) {
            $this->assertStringContainsString($part, $msg);
        }

        $this->post(route('erp.finance.remind', $d), ['channel' => 'whatsapp', 'message' => $msg, 'invoice_id' => $i->id])
            ->assertRedirect('https://wa.me/919876543210?text='.rawurlencode($msg));
        $this->postJson(route('erp.finance.remind', $d), ['channel' => 'copy', 'message' => 'Hello'])->assertOk()->assertJson(['ok' => true]);

        $this->assertSame(2, DistributorPaymentReminder::count());
        $this->assertSame(['30000.00', $i->id], [(string) DistributorPaymentReminder::first()->amount_due, DistributorPaymentReminder::first()->invoice_id]);
        $this->get(route('erp.finance.distributor', [$d, 'tab' => 'reminders']))->assertOk()->assertSee('WhatsApp');
        $this->get(route('erp.finance'))->assertSee('Reminded');
    }

    public function test_every_finance_page_renders(): void
    {
        $d = $this->distributor('Render Pharma');
        $i = $this->ship($d, ['A' => 100]);
        $p = $this->pay($d, '60000', [$i->id => '50000']); // 10,000 left as advance
        $this->ship($d, ['B' => 10]);

        $this->get(route('erp.finance'))->assertOk()->assertSee('Distributor-wise outstanding payments')->assertSee('Render Pharma');
        $this->get(route('erp.finance', ['status' => 'overdue']))->assertOk()->assertSee('No distributors match');
        $this->get(route('erp.finance', ['q' => 'render', 'status' => 'pending', 'from' => today()->subDay()->toDateString(), 'to' => today()->toDateString(), 'sort' => 'name']))->assertOk()->assertSee('Render Pharma');
        foreach (['invoices', 'payments', 'ledger', 'reminders'] as $tab) {
            $this->get(route('erp.finance.distributor', [$d, 'tab' => $tab]))->assertOk();
        }
        $this->get(route('erp.finance.distributor', $d))->assertSee($i->number)->assertSee('Apply to oldest invoices');
        $this->get(route('erp.finance.invoice', $i))->assertOk()->assertSee('Product A')->assertSee($p->receipt_number);
        $this->get(route('erp.finance.receipt', $p))->assertOk()->assertSee('Allocate advance');
        $this->get(route('erp.finance.report'))->assertOk()->assertSee($i->number);
        $this->get(route('erp.finance.report', ['view' => 'summary', 'status' => 'pending']))->assertOk()->assertSee('Render Pharma');
        $this->get(route('erp.finance.report', ['format' => 'print']))->assertOk()->assertSee('window.print');
        $this->get(route('erp.transfers.invoice', $i->transfer))->assertOk()->assertSee('Payments');

        // Allocate the advance through the HTTP form, then the "apply advance" button has nothing left to do.
        $j = DistributorInvoice::where('id', '!=', $i->id)->firstOrFail();
        $this->post(route('erp.finance.payments.allocate', $p), ['mode' => 'auto'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->inv($j)->pendingAmount());
        $this->post(route('erp.finance.advance.apply', $d))->assertSessionHasErrors('alloc');
    }

    public function test_distributor_code_and_payment_terms(): void
    {
        $d = Distributor::create(['business_name' => 'Code Pharma']);
        $this->assertSame('SLD-'.str_pad((string) $d->id, 4, '0', STR_PAD_LEFT), $d->fresh()->code);
        $this->assertSame((int) config('finance.default_payment_terms_days'), $d->fresh()->payment_terms_days);

        $this->post(route('erp.distributors.update', $d), ['business_name' => 'Code Pharma', 'payment_terms_days' => 45])->assertSessionHasNoErrors();
        $this->assertSame(45, $d->fresh()->payment_terms_days);
        $this->post(route('erp.distributors.update', $d), ['business_name' => 'Code Pharma'])->assertSessionHasNoErrors();
        $this->assertSame(45, $d->fresh()->payment_terms_days, 'blank keeps current terms');
    }
}
