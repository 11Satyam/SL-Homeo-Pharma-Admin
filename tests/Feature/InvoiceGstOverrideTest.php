<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Distributor;
use App\Models\DistributorInvoice;
use App\Models\Location;
use App\Models\Product;
use App\Models\Transfer;
use App\Models\User;
use App\Services\DistributorBilling;
use App\Services\StockService;
use App\Services\TransferService;
use App\Support\TaxInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GST % and distributor GSTIN chosen per invoice: on the transfer form, and changed later on the distributor invoice. */
class InvoiceGstOverrideTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Distributor $dist;
    private Location $wh;
    private Location $dl;
    private Product $a;   // ₹100, 12% GST
    private Product $b;   // ₹50, no GST

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($this->admin);
        $this->dist = Distributor::create(['business_name' => 'Alpha Pharma', 'gstin' => '09AAAAA1111A1Z5']);
        $this->wh = Location::create(['name' => 'SL Pharma Warehouse', 'type' => 'warehouse']);
        $this->dl = Location::create(['name' => 'Alpha Pharma', 'type' => 'distributor', 'distributor_id' => $this->dist->id]);
        $this->a = Product::create(['name' => 'Arnica 30', 'sku' => 'A30', 'unit' => 'pcs', 'selling_price' => 100, 'tax_rate' => 12]);
        $this->b = Product::create(['name' => 'Belladonna 200', 'sku' => 'B200', 'unit' => 'ml', 'selling_price' => 50]);
        foreach ([$this->a, $this->b] as $p) {
            app(StockService::class)->move($p->id, Location::system('external'), $this->wh, 100, 'opening', 'o-'.$p->id);
        }
    }

    private function send(array $extra = []): Transfer
    {
        $this->post(route('erp.transfers.store'), ['from_location_id' => $this->wh->id, 'to_location_id' => $this->dl->id,
            'lines' => [$this->a->id => 10, $this->b->id => 4], 'approve_now' => 1] + $extra)->assertSessionHasNoErrors();

        return Transfer::latest('id')->first();
    }

    private function dispatchAndInvoice(Transfer $t): DistributorInvoice
    {
        app(TransferService::class)->dispatch($t);

        return DistributorInvoice::where('transfer_id', $t->id)->firstOrFail();
    }

    public function test_without_a_choice_each_product_keeps_its_own_gst_and_the_saved_gstin(): void
    {
        $inv = $this->dispatchAndInvoice($this->send());
        // 10 × 100 + 12% = 1120, 4 × 50 = 200
        $this->assertSame(['120.00', '1320.00', null], [(string) $inv->tax, (string) $inv->total, $inv->buyer_gstin]);
        $this->assertSame('09AAAAA1111A1Z5', TaxInvoice::forDistributorInvoice($inv->load('items', 'distributor', 'transfer'))['buyer']['gstin']);
    }

    public function test_gst_rate_and_gstin_chosen_on_the_transfer_form_go_on_the_invoice(): void
    {
        $t = $this->send(['gst_rate' => '5', 'gstin' => ' 09bbbbb2222b1z5 ']);
        $this->assertSame(['5.00', '09BBBBB2222B1Z5'], [(string) $t->gst_rate, $t->buyer_gstin]);
        $this->assertEqualsCanonicalizing([5.0, 5.0], $t->lines->pluck('tax_rate')->map(fn ($r) => (float) $r)->all());

        $inv = $this->dispatchAndInvoice($t);
        // (1000 + 200) × 5% = 60 → 1260
        $this->assertSame(['60.00', '1260.00', '09BBBBB2222B1Z5'], [(string) $inv->tax, (string) $inv->total, $inv->buyer_gstin]);
        $this->get(route('erp.finance.invoice', $inv))->assertOk()->assertSee('09BBBBB2222B1Z5')->assertSee('CGST @ 2.5%', false);
        $this->assertSame('09AAAAA1111A1Z5', $this->dist->fresh()->gstin, 'the distributor record is not changed');
    }

    public function test_transfer_form_rejects_a_rate_not_in_the_list_and_a_bad_gstin(): void
    {
        $this->post(route('erp.transfers.store'), ['from_location_id' => $this->wh->id, 'to_location_id' => $this->dl->id,
            'lines' => [$this->a->id => 1], 'gst_rate' => '7', 'gstin' => 'ABC'])->assertSessionHasErrors(['gst_rate', 'gstin']);
        $this->assertSame(0, Transfer::count());
    }

    public function test_gst_can_be_changed_on_an_open_invoice_and_totals_are_recalculated(): void
    {
        $inv = $this->dispatchAndInvoice($this->send());
        $this->post(route('erp.finance.invoices.gst', $inv), ['gst_rate' => '18', 'gstin' => '09ccccc3333c1z5'])->assertSessionHasNoErrors();

        $inv->refresh();
        // (1000 + 200) × 18% = 216 → 1416
        $this->assertSame(['1200.00', '216.00', '1416.00', '09CCCCC3333C1Z5'], [(string) $inv->taxable, (string) $inv->tax, (string) $inv->total, $inv->buyer_gstin]);
        $this->assertSame([18.0], $inv->items->pluck('tax_rate')->map(fn ($r) => (float) $r)->unique()->values()->all());
        $t = $inv->transfer->fresh('lines');
        $this->assertSame(['18.00', '09CCCCC3333C1Z5', '1416.00'], [(string) $t->gst_rate, $t->buyer_gstin, number_format($t->totals()['total'], 2, '.', '')]);
        $this->assertTrue(AuditLog::where('action', 'finance.invoice.gst_changed')->exists());
    }

    public function test_keeping_the_rate_changes_only_the_gstin_and_blank_falls_back_to_the_saved_one(): void
    {
        $inv = $this->dispatchAndInvoice($this->send());
        $this->post(route('erp.finance.invoices.gst', $inv), ['gst_rate' => '', 'gstin' => ''])->assertSessionHasNoErrors();
        $inv->refresh();
        $this->assertSame(['1320.00', null], [(string) $inv->total, $inv->buyer_gstin]);
        $this->get(route('erp.finance.invoice', $inv))->assertOk()->assertSee('09AAAAA1111A1Z5')->assertSee('Change GST');
    }

    public function test_gst_cannot_lower_the_total_below_what_is_already_paid(): void
    {
        $inv = $this->dispatchAndInvoice($this->send());
        app(DistributorBilling::class)->recordPayment($this->dist, ['payment_date' => today()->toDateString(), 'amount' => '1300', 'method' => 'cash'], [$inv->id => '1300']);

        $this->post(route('erp.finance.invoices.gst', $inv), ['gst_rate' => '0'])->assertSessionHasErrors('gst_rate'); // would be 1200 < 1300 paid
        $this->assertSame('1320.00', (string) $inv->fresh()->total);
        $this->post(route('erp.finance.invoices.gst', $inv), ['gst_rate' => '12'])->assertSessionHasNoErrors(); // 1344 ≥ 1300
        $this->assertSame('1344.00', (string) $inv->fresh()->total);
    }

    public function test_cancelled_invoice_gst_cannot_be_changed_and_viewers_cannot_change_it(): void
    {
        $inv = $this->dispatchAndInvoice($this->send());
        $viewer = User::create(['name' => 'Vee', 'email' => 'v@x.test', 'password' => 'secret-password', 'role' => 'viewer']);
        $this->actingAs($viewer)->post(route('erp.finance.invoices.gst', $inv), ['gst_rate' => '5'])->assertForbidden();

        $this->actingAs($this->admin);
        app(DistributorBilling::class)->cancelInvoice($inv, 'Sent to the wrong distributor');
        $this->post(route('erp.finance.invoices.gst', $inv), ['gst_rate' => '5'])->assertSessionHasErrors();
        $this->assertSame('1320.00', (string) $inv->fresh()->total);
    }
}
