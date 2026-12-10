<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\CreditNote;
use App\Models\Distributor;
use App\Models\Invoice;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Models\TransferLine;
use App\Models\User;
use App\Services\SalesService;
use App\Services\StockService;
use App\Support\TaxInvoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxInvoiceAndDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Distributor $dist;
    private Location $loc;
    private Shop $shop;
    private Product $a;   // ₹100 + 12% GST
    private Product $b;   // ₹50, no GST
    private Invoice $inv;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($this->admin);
        $this->dist = Distributor::create(['business_name' => 'Alpha Pharma', 'address' => 'Civil Lines, Sultanpur', 'gstin' => '09AAAAA1111A1Z5', 'drug_licence_no' => 'DL-77']);
        $this->loc = Location::create(['name' => 'Alpha Pharma', 'type' => 'distributor', 'distributor_id' => $this->dist->id]);
        $this->shop = Shop::create(['name' => 'City Chemist', 'owner' => 'Ravi', 'distributor_id' => $this->dist->id, 'payment_terms_days' => 15]);
        $this->a = Product::create(['name' => 'Arnica 30', 'sku' => 'A30', 'unit' => 'pcs', 'selling_price' => 100, 'tax_rate' => 12]);
        $this->b = Product::create(['name' => 'Belladonna 200', 'sku' => 'B200', 'unit' => 'ml', 'selling_price' => 50]);
        $stock = app(StockService::class);
        foreach ([$this->a, $this->b] as $p) {
            $stock->move($p->id, Location::system('external'), $this->loc, 20, 'opening', 'o-'.$p->id);
        }
        $sales = app(SalesService::class);
        $this->order = $sales->createOrder($this->shop, [$this->a->id => 5, $this->b->id => 4]);
        $lines = $this->order->lines->keyBy('product_id');
        $this->inv = $sales->deliver($this->order, [$lines[$this->a->id]->id => 5, $lines[$this->b->id]->id => 4]);
    }

    private function onHand(Product $p): int
    {
        return (int) StockBalance::where('location_id', $this->loc->id)->where('product_id', $p->id)->value('qty');
    }

    private function staff(string $email = 's@x.test'): User
    {
        return User::create(['name' => 'Field Sam', 'email' => $email, 'password' => 'secret-password', 'role' => 'staff', 'distributor_id' => $this->dist->id]);
    }

    // ---------- Tax invoice layout ----------

    public function test_amount_in_words_uses_indian_grouping(): void
    {
        $this->assertSame('Rupees Thirteen Thousand Nine Hundred Twenty Only', TaxInvoice::rupeesInWords(13920));
        $this->assertSame('Rupees Twelve Lakh Fifty Thousand and Fifty Paise Only', TaxInvoice::rupeesInWords(1250000.50));
        $this->assertSame('Rupees Two Crore Five Only', TaxInvoice::rupeesInWords(20000005));
        $this->assertSame('Rupees Zero Only', TaxInvoice::rupeesInWords(0));
    }

    public function test_shop_invoice_prints_in_the_gst_tax_invoice_layout(): void
    {
        // 5 × 100 = 500 taxable + 12% = 60 GST (CGST 30 + SGST 30); 4 × 50 = 200 at 0% → 760
        $doc = TaxInvoice::forShopInvoice($this->inv->fresh(), $this->order->fresh(['lines.product', 'distributor']));
        $this->assertSame([700.0, 60.0, 760.0, 0.0, false], [$doc['taxable'], $doc['tax'], $doc['total'], $doc['round_off'], $doc['igst']]);
        $this->assertSame('Uttar Pradesh (09)', $doc['place_of_supply']);

        $this->get(route('erp.invoice', $this->inv))->assertOk()
            ->assertSee('TAX INVOICE')->assertSee('Original Copy')->assertSee('09AAAAA1111A1Z5')->assertSee('Drug Licence No. : DL-77', false)
            ->assertSee('Billed to')->assertSee('Shipped to')->assertSee('City Chemist')->assertSee('Place of Supply')
            ->assertSee('Add : CGST @ 6%')->assertSee('Add : SGST @ 6%')->assertSee('30.00')->assertSee('760.00')
            ->assertSee(config('finance.hsn_code'))->assertSee('Rupees Seven Hundred Sixty Only')
            ->assertSee('Authorised Signatory')->assertSee('Payment summary');
    }

    public function test_company_invoice_shows_bank_details_and_igst_for_out_of_state_distributor(): void
    {
        $this->dist->update(['gstin' => '27BBBBB2222B1Z5']); // Maharashtra
        $t = Transfer::create(['number' => 'TR-1', 'from_location_id' => Location::mainWarehouse()?->id ?? Location::create(['name' => 'SL Pharma Warehouse', 'type' => 'warehouse'])->id,
            'to_location_id' => $this->loc->id, 'status' => 'draft', 'created_by' => $this->admin->id]);
        TransferLine::create(['transfer_id' => $t->id, 'product_id' => $this->a->id, 'qty' => 10, 'unit_price' => 100, 'tax_rate' => 12, 'discount_pct' => 60]);

        $doc = TaxInvoice::forTransfer($t->fresh(['from', 'to.distributor', 'lines.product']));
        // 10 × 100 − 60% = 400 taxable, IGST 12% = 48 → 448
        $this->assertTrue($doc['igst']);
        $this->assertSame([400.0, 48.0, 448.0, 40.0], [$doc['taxable'], $doc['tax'], $doc['total'], $doc['lines'][0]['net']]);
        $this->assertSame('Maharashtra (27)', $doc['place_of_supply']);

        $this->get(route('erp.transfers.invoice', $t))->assertOk()
            ->assertSee('Add : IGST @ 12%')->assertSee('60.00 %')->assertSee('27BBBBB2222B1Z5')
            ->assertSee(config('finance.bank_details'))->assertSee(config('finance.upi_id'))->assertSee('for '.config('finance.company_name'));
    }

    // ---------- Distributor GSTIN ----------

    public function test_distributor_gstin_is_normalised_validated_and_unique(): void
    {
        $upd = fn (Distributor $d, string $gstin) => $this->post(route('erp.distributors.update', $d), ['business_name' => $d->business_name, 'gstin' => $gstin, 'drug_licence_no' => '20B/123']);

        $upd($this->dist, ' 09abcde1234f1z5 ')->assertSessionHasNoErrors();
        $this->assertSame(['09ABCDE1234F1Z5', '20B/123'], [$this->dist->fresh()->gstin, $this->dist->fresh()->drug_licence_no]);

        $upd($this->dist, '12345')->assertSessionHasErrors('gstin');
        $other = Distributor::create(['business_name' => 'Beta']);
        $upd($other, '09ABCDE1234F1Z5')->assertSessionHasErrors('gstin');
        $upd($this->dist, '')->assertSessionHasNoErrors();
        $this->assertNull($this->dist->fresh()->gstin);

        $this->post(route('erp.distributors.store'), ['business_name' => 'Gamma', 'email' => 'g@x.test', 'gstin' => '09GGGGG3333G1Z5'])->assertSessionHasNoErrors();
        $this->assertSame('09GGGGG3333G1Z5', Distributor::where('business_name', 'Gamma')->value('gstin'));
    }

    // ---------- Products ----------

    public function test_unused_product_is_deleted_and_used_one_is_archived(): void
    {
        $new = Product::create(['name' => 'Unused', 'sku' => 'U1', 'selling_price' => 10]);
        $this->post(route('erp.products.delete', $new))->assertSessionHasNoErrors();
        $this->assertNull(Product::find($new->id));

        // Arnica is on an invoice and in the ledger: bring its stock to zero, then delete → archived.
        app(StockService::class)->move($this->a->id, $this->loc, Location::system('damaged'), 15, 'damage_adjustment', 'w-a');
        $this->post(route('erp.products.delete', $this->a))->assertSessionHasNoErrors();
        $a = $this->a->fresh();
        $this->assertNotNull($a->archived_at);
        $this->assertFalse($a->active);
        $this->get(route('erp.products'))->assertOk()->assertDontSee('A30');
        $this->get(route('erp.invoice', $this->inv))->assertOk()->assertSee('Arnica 30');
        $this->assertSame(1, AuditLog::where('action', 'product.archived')->count());
    }

    public function test_product_with_stock_cannot_be_deleted(): void
    {
        $this->post(route('erp.products.delete', $this->b))->assertSessionHasErrors('action');
        $this->assertNull($this->b->fresh()->archived_at);
    }

    // ---------- Users ----------

    public function test_staff_without_history_is_deleted_with_history_is_archived(): void
    {
        $fresh = $this->staff('new@x.test');
        $this->post(route('erp.users.delete', $fresh))->assertSessionHasNoErrors();
        $this->assertNull(User::find($fresh->id));

        $busy = $this->staff('busy@x.test');
        $busy->update(['phone' => '9876543210']);
        $this->order->update(['staff_id' => $busy->id]);
        $busy->createToken('app');
        $this->post(route('erp.users.delete', $busy))->assertSessionHasNoErrors();
        $busy = $busy->fresh();
        $this->assertSame(['deleted', null], [$busy->status, $busy->phone]);
        $this->assertSame(0, $busy->tokens()->count());
        $this->get(route('erp.users'))->assertOk()->assertDontSee('busy@x.test');

        // Email and mobile are free again, and the deleted login no longer works.
        $this->post(route('erp.users.store'), ['name' => 'Busy Again', 'email' => 'busy@x.test', 'phone' => '9876543210', 'role' => 'staff', 'distributor_id' => $this->dist->id, 'login' => 'password', 'password' => 'another-pass', 'password_confirmation' => 'another-pass'])
            ->assertSessionHasNoErrors();
        auth()->logout();
        $this->post('/login', ['email' => $busy->email, 'password' => 'secret-password']);
        $this->assertGuest();
    }

    public function test_distributor_can_delete_only_own_staff_and_not_itself(): void
    {
        $owner = User::create(['name' => 'Alpha Owner', 'email' => 'ao@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $this->dist->id]);
        $acc = User::create(['name' => 'Accounts', 'email' => 'ac@x.test', 'password' => 'secret-password', 'role' => 'accounts_manager']);
        $otherDist = Distributor::create(['business_name' => 'Beta']);
        $foreign = User::create(['name' => 'Beta staff', 'email' => 'bs@x.test', 'password' => 'secret-password', 'role' => 'staff', 'distributor_id' => $otherDist->id]);

        $this->actingAs($owner)->post(route('erp.users.delete', $owner))->assertSessionHasErrors('action');
        $this->actingAs($owner)->post(route('erp.users.delete', $acc))->assertForbidden();
        $this->actingAs($owner)->post(route('erp.users.delete', $foreign))->assertForbidden();
        $this->actingAs($owner)->post(route('erp.users.delete', $this->staff()))->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('erp.users.delete', $this->admin))->assertSessionHasErrors('action');
    }

    // ---------- Invoices ----------

    public function test_deleting_an_invoice_returns_stock_releases_payment_and_cancels_order(): void
    {
        $this->assertSame([15, 16], [$this->onHand($this->a), $this->onHand($this->b)]);
        $pay = app(SalesService::class)->recordPayment($this->shop, '300.00', 'cash', null, [$this->inv->id => '300.00']);

        $this->post(route('erp.invoices.delete', $this->inv), [])->assertSessionHasErrors('reason');
        $this->post(route('erp.invoices.delete', $this->inv), ['reason' => 'Billed to the wrong shop'])
            ->assertRedirect(route('erp.invoices'))->assertSessionHasNoErrors();

        $this->assertNull(Invoice::find($this->inv->id));
        $this->assertSame([20, 20], [$this->onHand($this->a), $this->onHand($this->b)]);
        $this->assertSame(2, StockMovement::where('type', 'invoice_deleted')->count());
        $this->assertSame('cancelled', $this->order->fresh()->status);
        $this->assertSame(0, PaymentAllocation::where('payment_id', $pay->id)->count());
        $this->assertNotNull(Payment::find($pay->id), 'the money stays with the shop as an advance');
        $log = AuditLog::where('action', 'invoice.deleted')->first();
        $this->assertSame(['Billed to the wrong shop', '760.00'], [$log->data['reason'], number_format((float) $log->data['total'], 2, '.', '')]);
    }

    public function test_invoice_with_returns_cannot_be_deleted(): void
    {
        CreditNote::create(['invoice_id' => $this->inv->id, 'amount' => 50, 'reason' => 'Return']);
        $this->post(route('erp.invoices.delete', $this->inv), ['reason' => 'x'])->assertSessionHasErrors('action');
        $this->assertNotNull(Invoice::find($this->inv->id));
        $this->assertSame(15, $this->onHand($this->a));
    }

    public function test_other_distributor_cannot_delete_the_invoice(): void
    {
        $beta = Distributor::create(['business_name' => 'Beta']);
        $owner = User::create(['name' => 'Beta Owner', 'email' => 'bo@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $beta->id]);
        $this->actingAs($owner)->post(route('erp.invoices.delete', $this->inv), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->staff())->post(route('erp.invoices.delete', $this->inv), ['reason' => 'x'])->assertForbidden();
        $this->assertNotNull(Invoice::find($this->inv->id));
    }

    // ---------- Shops, payments, transfers, distributors ----------

    public function test_shop_with_dues_is_kept_and_unused_shop_is_deleted(): void
    {
        $this->post(route('erp.shops.delete', $this->shop))->assertSessionHasErrors('action');
        $this->assertSame('active', $this->shop->fresh()->status);

        $empty = Shop::create(['name' => 'New Medicos', 'distributor_id' => $this->dist->id]);
        $this->post(route('erp.shops.delete', $empty))->assertRedirect(route('erp.shops'));
        $this->assertNull(Shop::find($empty->id));

        // Paid up shop with history → archived and hidden.
        app(SalesService::class)->recordPayment($this->shop, '760.00', 'cash', null, [$this->inv->id => '760.00']);
        $this->post(route('erp.shops.delete', $this->shop))->assertSessionHasNoErrors();
        $this->assertSame('deleted', $this->shop->fresh()->status);
        $this->get(route('erp.shops'))->assertOk()->assertDontSee(route('erp.shop', $this->shop));
        $this->assertNull(Shop::duplicateOf($this->dist->id, 'City Chemist', null, null), 'a deleted shop can be added again');
    }

    public function test_unverified_payment_can_be_deleted_verified_cannot(): void
    {
        $sales = app(SalesService::class);
        $p = $sales->recordPayment($this->shop, '760.00', 'cash', null, [$this->inv->id => '760.00']);
        $this->assertSame('0.00', $this->inv->fresh()->outstanding());
        $this->post(route('erp.payments.delete', $p))->assertSessionHasNoErrors();
        $this->assertNull(Payment::find($p->id));
        $this->assertSame('760.00', $this->inv->fresh()->outstanding());

        $v = $sales->recordPayment($this->shop, '100.00', 'cash', null, [$this->inv->id => '100.00']);
        $sales->verifyPayment($v);
        $this->post(route('erp.payments.delete', $v))->assertSessionHasErrors('action');
        $this->assertNotNull(Payment::find($v->id));
    }

    public function test_only_undispatched_transfers_can_be_deleted(): void
    {
        $wh = Location::create(['name' => 'SL Pharma Warehouse', 'type' => 'warehouse']);
        $mk = fn (string $status) => tap(Transfer::create(['number' => 'TR-'.$status, 'from_location_id' => $wh->id, 'to_location_id' => $this->loc->id, 'status' => $status, 'created_by' => $this->admin->id]),
            fn ($t) => TransferLine::create(['transfer_id' => $t->id, 'product_id' => $this->a->id, 'qty' => 2]));
        $draft = $mk('draft');
        $moving = $mk('in_transit');

        $this->post(route('erp.transfers.delete', $draft))->assertSessionHasNoErrors();
        $this->assertNull(Transfer::find($draft->id));
        $this->assertSame(0, TransferLine::where('transfer_id', $draft->id)->count());
        $this->post(route('erp.transfers.delete', $moving))->assertSessionHasErrors('action');
        $this->assertNotNull(Transfer::find($moving->id));
    }

    public function test_distributor_with_history_cannot_be_deleted_empty_one_can(): void
    {
        $this->post(route('erp.distributors.delete', $this->dist))->assertSessionHasErrors('action');
        $this->assertNotNull(Distributor::find($this->dist->id));

        $this->post(route('erp.distributors.store'), ['business_name' => 'Mistake Traders', 'email' => 'm@x.test'])->assertSessionHasNoErrors();
        $d = Distributor::where('business_name', 'Mistake Traders')->first();
        $this->post(route('erp.distributors.delete', $d))->assertRedirect(route('erp.distributors'));
        $this->assertNull(Distributor::find($d->id));
        $this->assertNull(User::where('email', 'm@x.test')->first());
        $this->assertSame(0, Location::where('distributor_id', $d->id)->count());
    }

    public function test_list_pages_render_delete_buttons(): void
    {
        $this->get(route('erp.products'))->assertOk()->assertSee(route('erp.products.delete', $this->a));
        $this->get(route('erp.shops'))->assertOk()->assertSee(route('erp.shops.delete', $this->shop));
        $s = $this->staff();
        $this->get(route('erp.users'))->assertOk()->assertSee(route('erp.users.delete', $s));
        $this->get(route('erp.distributors'))->assertOk()->assertSee(route('erp.distributors.delete', $this->dist))->assertSee('09AAAAA1111A1Z5');
        $this->get(route('erp.invoice', $this->inv))->assertOk()->assertSee(route('erp.invoices.delete', $this->inv));
    }
}
