<?php

namespace Tests\Feature;

use App\Models\Distributor;
use App\Models\Invoice;
use App\Models\InvoiceRevision;
use App\Models\Location;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shop;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\SalesService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Distributor $dist;
    private Location $loc;
    private Shop $shop;
    private Product $a;   // ₹100 + 12% GST
    private Product $b;   // ₹50, no GST
    private Product $c;   // ₹20, not on the order
    private Invoice $inv;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($this->admin);
        $this->dist = Distributor::create(['business_name' => 'Alpha']);
        $this->loc = Location::create(['name' => 'Alpha', 'type' => 'distributor', 'distributor_id' => $this->dist->id]);
        $this->shop = Shop::create(['name' => 'City Chemist', 'distributor_id' => $this->dist->id, 'payment_terms_days' => 15]);
        $this->a = Product::create(['name' => 'Arnica 30', 'sku' => 'A30', 'selling_price' => 100, 'tax_rate' => 12]);
        $this->b = Product::create(['name' => 'Belladonna 200', 'sku' => 'B200', 'selling_price' => 50]);
        $this->c = Product::create(['name' => 'Calendula Q', 'sku' => 'CQ', 'selling_price' => 20]);
        $stock = app(StockService::class);
        foreach ([$this->a, $this->b, $this->c] as $p) {
            $stock->move($p->id, Location::system('external'), $this->loc, 20, 'opening', 'o-'.$p->id);
        }
        $sales = app(SalesService::class);
        $this->order = $sales->createOrder($this->shop, [$this->a->id => 5, $this->b->id => 4]);
        $lines = $this->order->lines->keyBy('product_id');
        $this->inv = $sales->deliver($this->order, [$lines[$this->a->id]->id => 5, $lines[$this->b->id]->id => 4]);
        // 5 × 112 = 560 + 4 × 50 = 200 → 760
        $this->assertSame('760.00', self::m($this->inv->total));
    }

    private static function m($v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    private function line(Product $p)
    {
        return $this->order->lines()->where('product_id', $p->id)->first();
    }

    private function free(Product $p): int
    {
        $b = StockBalance::where('location_id', $this->loc->id)->where('product_id', $p->id)->first();

        return $b->qty - $b->reserved;
    }

    private function correct(array $data, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post(route('erp.invoices.correct', $this->inv),
            $data + ['expected_revision' => $this->inv->fresh()->revision, 'reason' => 'Shop asked for a change']);
    }

    public function test_increase_and_add_product_on_unpaid_invoice(): void
    {
        $this->correct(['qty' => [$this->line($this->a)->id => 8], 'add' => [['product_id' => $this->c->id, 'qty' => 3, 'discount_pct' => 10]]])
            ->assertSessionHasNoErrors()->assertSessionHas('status');

        $inv = $this->inv->fresh();
        // 8 × 112 = 896 + 200 + 3 × 20 − 10% = 54 → 1150
        $this->assertSame(['1150.00', 1, '760.00'], [self::m($inv->total), (int) $inv->revision, self::m($inv->original_total)]);
        $this->assertSame('1150.00', $inv->outstanding());
        $this->assertSame('1150.00', self::m($this->order->fresh()->total));
        $this->assertSame([12, 16, 17], [$this->free($this->a), $this->free($this->b), $this->free($this->c)], 'only the differences left stock');
        $this->assertSame(2, StockMovement::where('type', 'invoice_correction')->count());
        $this->assertSame([], app(StockService::class)->reconcile());

        $rev = InvoiceRevision::sole();
        $this->assertSame(['760.00', '1150.00'], [self::m($rev->total_before), self::m($rev->total_after)]);
        $this->assertSame([5, 4], array_column($rev->lines_before, 'qty'), 'original lines are kept');
        $this->assertSame($this->admin->id, $rev->user_id);

        $this->get(route('erp.invoice', $inv))->assertOk()->assertSee('Revised invoice · revision 1')->assertSee('Correction history')
            ->assertSee('Shop asked for a change')->assertSee('originally issued for ₹760.00', false)->assertSee('Calendula Q');
    }

    public function test_decrease_and_remove_on_fully_paid_invoice_moves_excess_to_advance(): void
    {
        $p = app(SalesService::class)->recordPayment($this->shop, '760.00', 'cash', null, [$this->inv->id => '760.00']);
        $this->assertSame('0.00', $this->inv->outstanding());

        $this->correct(['qty' => [$this->line($this->a)->id => 3, $this->line($this->b)->id => 0]])->assertSessionHasNoErrors();
        $inv = $this->inv->fresh();
        $this->assertSame('336.00', self::m($inv->total));                     // 3 × 112
        $this->assertSame('0.00', $inv->outstanding(), 'still fully paid, not negative');
        $this->assertSame('336.00', self::m($p->allocations()->sum('amount')));  // 424 released
        $this->assertSame('760.00', self::m(Payment::find($p->id)->amount), 'payment itself is never changed');
        $this->assertSame([17, 20], [$this->free($this->a), $this->free($this->b)], 'stock came back to the distributor');
        $this->assertSame('424.00', InvoiceRevision::sole()->released[0]['amount']);
        $this->assertSame([], app(StockService::class)->reconcile());
    }

    public function test_increase_on_partly_paid_invoice_raises_balance_due(): void
    {
        app(SalesService::class)->recordPayment($this->shop, '500.00', 'upi', 'UTR1', [$this->inv->id => '500.00']);
        $this->correct(['qty' => [$this->line($this->b)->id => 6]])->assertSessionHasNoErrors();
        $this->assertSame('360.00', $this->inv->fresh()->outstanding()); // 860 − 500
    }

    public function test_rules_and_validation(): void
    {
        $a = $this->line($this->a);
        // More than the distributor has
        $this->correct(['qty' => [$a->id => 40]])->assertSessionHasErrors(['qty' => 'Not enough stock at Alpha for Arnica 30 (needs 35 more, only 15 in stock). Lower these quantities or get stock transferred to the distributor first.']);
        // Nothing changed / everything removed / product already on invoice
        $this->correct(['qty' => [$a->id => 5]])->assertSessionHasErrors('qty');
        $this->correct(['qty' => [$a->id => 0, $this->line($this->b)->id => 0]])->assertSessionHasErrors('qty');
        $this->correct(['add' => [['product_id' => $this->a->id, 'qty' => 1]]])->assertSessionHasErrors('add.0.product_id');
        // Reason is required
        $this->actingAs($this->admin)->post(route('erp.invoices.correct', $this->inv), ['expected_revision' => 0, 'qty' => [$a->id => 6]])->assertSessionHasErrors('reason');
        $this->assertSame(0, (int) $this->inv->fresh()->revision);

        // Below what the shop already returned
        app(SalesService::class)->processReturn($this->order, $a->id, 2, 0, 'Expired');
        $this->correct(['qty' => [$a->id => 1]])->assertSessionHasErrors("qty.{$a->id}");
        $this->assertSame(0, StockMovement::where('type', 'invoice_correction')->count());
    }

    public function test_stale_or_repeated_submit_does_not_post_twice(): void
    {
        $data = ['qty' => [$this->line($this->a)->id => 6], 'expected_revision' => 0, 'reason' => 'One more'];
        $this->post(route('erp.invoices.correct', $this->inv), $data)->assertSessionHasNoErrors();
        $this->post(route('erp.invoices.correct', $this->inv), $data)->assertSessionHasErrors('action');
        $this->assertSame([1, 14], [InvoiceRevision::count(), $this->free($this->a)]);
    }

    public function test_permissions(): void
    {
        $staff = User::create(['name' => 'S', 'email' => 's@x.test', 'password' => 'secret-password', 'role' => 'staff', 'distributor_id' => $this->dist->id]);
        $this->correct(['qty' => [$this->line($this->a)->id => 6]], $staff)->assertForbidden();
        $this->actingAs($staff)->get(route('erp.invoice', $this->inv))->assertOk()->assertDontSee('Correct invoice');

        $other = Distributor::create(['business_name' => 'Beta']);
        $otherOwner = User::create(['name' => 'B', 'email' => 'b@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $other->id]);
        $this->correct(['qty' => [$this->line($this->a)->id => 6]], $otherOwner)->assertForbidden();

        $owner = User::create(['name' => 'D', 'email' => 'd@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $this->dist->id]);
        $this->actingAs($owner)->get(route('erp.invoice', $this->inv))->assertOk()->assertSee('Correct invoice');
        $this->correct(['qty' => [$this->line($this->a)->id => 6]], $owner)->assertSessionHasNoErrors();
        $this->assertSame(1, (int) $this->inv->fresh()->revision);
    }
}
