<?php

namespace Tests\Feature;

use App\Models\Distributor;
use App\Models\Location;
use App\Models\Product;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Transfer;
use App\Models\User;
use App\Services\StockService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** "Add stock" from inside the New transfer popup: JSON receipt, no double add, then the transfer goes through. */
class TransferAddStockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Location $wh;
    private Location $dl;
    private Product $a;
    private Product $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->wh = Location::create(['name' => 'SL Pharma Warehouse', 'type' => 'warehouse']);
        $d = Distributor::create(['business_name' => 'Alpha']);
        $this->dl = Location::create(['name' => 'Alpha', 'type' => 'distributor', 'distributor_id' => $d->id]);
        $this->a = Product::create(['name' => 'Arnica 30', 'sku' => 'A30', 'selling_price' => 50, 'tax_rate' => 12]);
        $this->b = Product::create(['name' => 'Belladonna 200', 'sku' => 'B200', 'selling_price' => 40]);
        app(StockService::class)->move($this->a->id, Location::system('external'), $this->wh, 10, 'opening', 'o-a');
    }

    private function add(int $productId, int $qty, string $key)
    {
        return $this->postJson(route('erp.stock.receive'), ['location_id' => $this->wh->id, 'product_id' => $productId, 'qty' => $qty,
            'type' => 'receipt', 'reason' => 'Added from the New transfer form', 'key' => $key]);
    }

    private function free(Product $p, Location $l): int
    {
        $b = StockBalance::where('location_id', $l->id)->where('product_id', $p->id)->first();

        return $b ? $b->qty - $b->reserved : 0;
    }

    public function test_popup_shows_add_stock_controls_for_the_warehouse(): void
    {
        $html = $this->actingAs($this->admin)->get(route('erp.transfers'))->assertOk()->getContent();
        $this->assertStringContainsString('data-add-url="'.route('erp.stock.receive').'"', $html);
        $this->assertSame(2, substr_count($html, 'data-add-stock-open'), 'one Add stock control per product');
        // The add-stock inputs carry no name, so they are never posted with the transfer.
        $this->assertDoesNotMatchRegularExpression('/data-add-stock-qty[^>]*name=|name=[^>]*data-add-stock-qty/', $html);
    }

    public function test_zero_and_insufficient_stock_are_topped_up_then_the_transfer_completes(): void
    {
        $this->actingAs($this->admin);
        // The transfer as typed: 25 Arnica (only 10 in stock) and 5 Belladonna (none) is refused, nothing saved.
        $this->post(route('erp.transfers.store'), ['from_location_id' => $this->wh->id, 'to_location_id' => $this->dl->id, 'lines' => [$this->a->id => 25, $this->b->id => 5]])
            ->assertSessionHasErrors('lines');
        $this->assertSame(0, Transfer::count());

        // Add stock from the popup: JSON answers carry the new availability for the same card.
        $this->add($this->a->id, 15, 'tp-key-a1')->assertCreated()->assertJson(['added' => true, 'available' => 25, 'product_id' => $this->a->id]);
        $this->add($this->b->id, 5, 'tp-key-b1')->assertCreated()->assertJson(['added' => true, 'available' => 5]);

        // A retry with the same key (double click, network retry) is not added twice.
        $this->add($this->a->id, 15, 'tp-key-a1')->assertOk()->assertJson(['added' => false, 'available' => 25]);
        $this->assertSame(25, $this->free($this->a, $this->wh));
        $this->assertSame(2, StockMovement::where('type', 'receipt')->count());

        // Same quantities as before now go through, with discounts kept.
        $this->post(route('erp.transfers.store'), ['from_location_id' => $this->wh->id, 'to_location_id' => $this->dl->id,
            'lines' => [$this->a->id => 25, $this->b->id => 5], 'discounts' => [$this->a->id => 10], 'approve_now' => 1])->assertSessionHasNoErrors();
        $t = Transfer::with('lines')->sole();
        $this->assertSame('approved', $t->status);
        $this->assertEquals(10, $t->lines->firstWhere('product_id', $this->a->id)->discount_pct);

        // Dispatch + receive: warehouse can't go negative, distributor gets exactly what was sent, ledger balances.
        $svc = app(TransferService::class);
        $svc->dispatch($t);
        $svc->receive($t->fresh(), $t->lines->mapWithKeys(fn ($l) => [$l->id => $l->qty])->all());
        $this->assertSame([0, 0, 25, 5], [$this->free($this->a, $this->wh), $this->free($this->b, $this->wh), $this->free($this->a, $this->dl), $this->free($this->b, $this->dl)]);
        $this->assertSame([], app(StockService::class)->reconcile());
    }

    public function test_failed_add_returns_a_clear_json_error_and_changes_nothing(): void
    {
        $this->actingAs($this->admin);
        $this->add($this->a->id, 0, 'tp-key-z')->assertStatus(422)->assertJsonPath('errors.qty.0', 'Enter how many units arrived (at least 1).');
        $this->postJson(route('erp.stock.receive'), ['location_id' => $this->dl->id, 'product_id' => $this->a->id, 'qty' => 5, 'type' => 'receipt', 'key' => 'tp-key-y'])
            ->assertStatus(422)->assertJsonValidationErrors('location_id');
        $this->assertSame(10, $this->free($this->a, $this->wh));
    }

    public function test_only_stock_roles_can_add_stock(): void
    {
        $d = Distributor::first();
        $dist = User::create(['name' => 'D', 'email' => 'd@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $d->id]);
        $this->actingAs($dist)->postJson(route('erp.stock.receive'), ['location_id' => $this->wh->id, 'product_id' => $this->a->id, 'qty' => 5, 'type' => 'receipt', 'key' => 'tp-key-x'])
            ->assertForbidden();
        $this->assertSame(10, $this->free($this->a, $this->wh));
    }
}
