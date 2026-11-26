<?php

namespace Tests\Feature;

use App\Http\Resources\App\OrderResource;
use App\Models\Distributor;
use App\Models\Location;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Services\SalesService;
use App\Services\StockService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** GET /api/app/orders discount fields: zero for today's orders, and correct (applied once) when a line has a saved discount. */
class OrderDiscountApiTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private Product $p1;

    private Product $p2;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($admin);
        $d = Distributor::create(['business_name' => 'Alpha']);
        $loc = Location::create(['name' => 'Alpha', 'type' => 'distributor', 'distributor_id' => $d->id]);
        $staff = User::create(['name' => 'Ravi', 'email' => 'ravi@x.test', 'password' => 'secret-password', 'role' => 'staff', 'distributor_id' => $d->id]);
        $this->shop = Shop::create(['name' => 'Gupta Medicals', 'distributor_id' => $d->id]);
        $this->p1 = Product::create(['name' => 'Gas Care Drop', 'sku' => 'GAS30', 'unit' => 'bottle', 'selling_price' => 175, 'tax_rate' => 5]);
        $this->p2 = Product::create(['name' => 'Paracetamol', 'sku' => 'PCM', 'unit' => 'strip', 'selling_price' => 25, 'tax_rate' => 12]);
        $stock = app(StockService::class);
        $stock->move($this->p1->id, Location::system('external'), $loc, 50, 'opening', 'o1');
        $stock->move($this->p2->id, Location::system('external'), $loc, 50, 'opening', 'o2');
        $this->token = $staff->createToken('t', ['field-app'], now()->addDay())->plainTextToken;
    }

    private function api(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        config(['auth.defaults.guard' => 'web']);

        return $this->json($method, '/api/app'.$uri, $data, $headers + ['Authorization' => 'Bearer '.$this->token]);
    }

    /** Place an order through the real cart checkout. */
    private function checkout(): array
    {
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $this->p1->id, 'qty' => 2])->assertSuccessful();
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $this->p2->id, 'qty' => 10])->assertSuccessful();

        return $this->api('POST', '/cart/checkout', ['shop_id' => $this->shop->id], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
    }

    public function test_an_order_without_discount_lists_zero_discounts_and_unchanged_totals(): void
    {
        $placed = $this->checkout();
        $order = Order::sole();

        $res = $this->api('GET', '/orders?status=&shop_id=&search=&from=&to=&per_page=20&page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('meta.per_page', 20)->assertJsonPath('meta.current_page', 1);
        $o = $res->json('data.0');

        // 2 × 175 @ 5% = 350 + 17.50; 10 × 25 @ 12% = 250 + 30
        $this->assertSame(['600.00', '0.00', '0.00', '600.00', '47.50', '647.50'],
            [$o['subtotal'], $o['discount_total'], $o['discount_percent'], $o['taxable_total'], $o['tax_total'], $o['total']]);
        $this->assertSame(number_format((float) $order->total, 2, '.', ''), $o['total'], 'matches the total saved by checkout');
        $this->assertSame($placed['total'], $o['total'], 'matches the checkout response');
        foreach ($o['items'] as $i) {
            $this->assertSame(['0.00', '0.00', '0.00'], [$i['discount'], $i['discount_percent'], $i['discount_amount']]);
            $this->assertSame($i['subtotal'], $i['taxable']);
        }
        // Existing fields are all still there.
        foreach (['id', 'number', 'status', 'shop', 'staff', 'items', 'invoice', 'remarks', 'failure_reason', 'created_at', 'delivered_at'] as $k) {
            $this->assertArrayHasKey($k, $o);
        }
        foreach (['id', 'product_id', 'name', 'sku', 'unit', 'qty', 'delivered_qty', 'price', 'tax_rate', 'subtotal', 'tax', 'total'] as $k) {
            $this->assertArrayHasKey($k, $o['items'][0]);
        }
        $this->api('GET', '/orders/'.$order->id)->assertOk()->assertJsonPath('data.discount_total', '0.00')->assertJsonPath('data.total', '647.50');
    }

    public function test_a_saved_line_discount_is_shown_and_applied_once(): void
    {
        // Simulates a stored per-line discount (order_lines has no such column in the real schema).
        Schema::table('order_lines', fn (Blueprint $t) => $t->decimal('discount_pct', 5, 2)->default(0));
        $this->checkout();
        $order = Order::sole();
        DB::table('order_lines')->where('order_id', $order->id)->where('product_id', $this->p1->id)->update(['discount_pct' => 10]);

        $o = $this->api('GET', '/orders')->assertOk()->json('data.0');
        $gas = collect($o['items'])->firstWhere('product_id', $this->p1->id);
        $pcm = collect($o['items'])->firstWhere('product_id', $this->p2->id);

        // 350 − 10% = 315 taxable; GST 5% of 315 = 15.75 (on the discounted value, not on 350); total 330.75
        $this->assertSame(['350.00', '10.00', '35.00', '35.00', '315.00', '15.75', '330.75'],
            [$gas['subtotal'], $gas['discount_percent'], $gas['discount_amount'], $gas['discount'], $gas['taxable'], $gas['tax'], $gas['total']]);
        $this->assertSame(['0.00', '250.00', '280.00'], [$pcm['discount_amount'], $pcm['taxable'], $pcm['total']]);

        // Order level = sums of the lines (no second discount): 600 − 35 = 565; tax 15.75 + 30 = 45.75; total 610.75
        $this->assertSame(['600.00', '35.00', '5.83', '565.00', '45.75', '610.75'],
            [$o['subtotal'], $o['discount_total'], $o['discount_percent'], $o['taxable_total'], $o['tax_total'], $o['total']]);
        $this->assertSame((float) $o['total'], round((float) $o['taxable_total'] + (float) $o['tax_total'], 2));
        $this->assertSame((float) $o['taxable_total'], round((float) $o['subtotal'] - (float) $o['discount_total'], 2));
    }

    public function test_line_formula_matches_checkout_pricing_when_there_is_no_discount(): void
    {
        $sales = app(SalesService::class);
        foreach ([[175, 5, 2], [25, 12, 10], [19.99, 18, 7], [0.33, 12, 3], [1234.56, 28, 9]] as [$price, $gst, $qty]) {
            $a = OrderResource::lineAmounts($price, $gst, $qty, 0);
            $this->assertSame($sales->lineTotal($price, $gst, $qty), $a['total'], "price {$price} gst {$gst} qty {$qty}");
            $this->assertSame('0.00', $a['discount_amount']);
        }
        $this->assertSame('100.00', OrderResource::lineAmounts(10, 5, 1, 150)['discount_percent'], 'capped at 100%');
        $this->assertSame('0.00', OrderResource::lineAmounts(10, 5, 1, 100)['total']);
        $this->assertSame('0.00', OrderResource::lineAmounts(10, 5, 1, -5)['discount_percent']);
    }
}
