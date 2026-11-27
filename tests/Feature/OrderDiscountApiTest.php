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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Order discounts: POST /orders saves a per-line %, GET shows it, totals/invoice/credit note use it once; cart checkout stays at 0. */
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

    private function postOrder(array $items, array $extra = []): TestResponse
    {
        return $this->api('POST', '/orders', ['shop_id' => $this->shop->id, 'items' => $items, 'remarks' => 'Urgent delivery'] + $extra,
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_post_orders_saves_a_line_discount_and_get_shows_it_applied_once(): void
    {
        $placed = $this->postOrder([['product_id' => $this->p1->id, 'qty' => 2, 'discount_percent' => 10], ['product_id' => $this->p2->id, 'qty' => 10]])
            ->assertCreated()->json('data');
        $order = Order::sole();
        $this->assertSame('610.75', number_format((float) $order->total, 2, '.', ''), 'order total saved after discount');
        $this->assertSame(['10.00', '0.00'], $order->lines->sortBy('product_id')->pluck('discount_pct')->values()->all());
        $this->assertSame('610.75', $placed['total']);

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
        $this->assertSame(number_format((float) $order->total, 2, '.', ''), $o['total'], 'GET total = saved total');
    }

    public function test_cart_checkout_saves_the_discount_sent_by_the_app_and_ignores_its_amounts(): void
    {
        $p = Product::create(['name' => 'Joint Care', 'sku' => 'JC195', 'unit' => 'bottle', 'selling_price' => 195, 'tax_rate' => 5]);
        app(StockService::class)->move($p->id, Location::system('external'), Location::where('type', 'distributor')->sole(), 10, 'opening', 'o3');
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $p->id, 'qty' => 2])->assertSuccessful();

        // The exact body the app sends; only items[].product_id + discount_percent are used.
        $body = ['shop_id' => $this->shop->id, 'remarks' => '', 'discount_total' => '19.50', 'subtotal' => '370.50', 'tax_total' => '18.52', 'total' => '1.00',
            'items' => [['product_id' => $p->id, 'qty' => 99, 'discount_percent' => 5.0, 'discount' => '19.50', 'discount_amount' => '19.50', 'price' => '1.00',
                'unit_price' => '195.00', 'final_unit_price' => '185.25', 'tax_rate' => '5.00', 'subtotal' => '370.50', 'tax' => '18.52', 'total' => '389.02']]];
        $placed = $this->api('POST', '/cart/checkout', $body, ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');

        // 2 × 195 = 390 − 5% (19.50) = 370.50; GST 5% = 18.525 → 18.52; total 389.02
        $this->assertSame(['390.00', '19.50', '370.50', '18.52', '389.02'],
            [$placed['subtotal'], $placed['discount_total'], $placed['taxable_total'], $placed['tax_total'], $placed['total']]);
        $order = Order::sole();
        $this->assertSame([2, '5.00'], [(int) $order->lines[0]->qty, $order->lines[0]->discount_pct], 'qty from the cart, % from the app');
        $this->assertSame('389.02', number_format((float) $order->total, 2, '.', ''));

        $o = $this->api('GET', '/orders?status&shop_id&search&from&to&per_page=20&page=1')->assertOk()->json('data.0');
        $this->assertSame(['5.00', '19.50', '370.50', '389.02'],
            [$o['items'][0]['discount_percent'], $o['items'][0]['discount_amount'], $o['items'][0]['taxable'], $o['total']]);
    }

    public function test_cart_saves_and_shows_the_discount_and_checkout_uses_it(): void
    {
        config(['fieldapp.orders.max_discount_percent' => 10]);
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $this->p1->id, 'qty' => 2, 'discount_percent' => 10])->assertOk()
            ->assertJsonPath('data.items.0.discount_percent', '10.00')->assertJsonPath('data.items.0.discount_amount', '35.00');
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $this->p2->id, 'qty' => 10])->assertOk();
        // Adding more of p1 without a discount keeps its 10%.
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $this->p1->id, 'qty' => 0 + 1])->assertOk();
        $this->api('PATCH', '/cart/items/'.$this->p1->id, ['shop_id' => $this->shop->id, 'qty' => 2])->assertOk();

        $c = $this->api('GET', '/cart?shop_id='.$this->shop->id)->assertOk()->json('data');
        $gas = collect($c['items'])->firstWhere('product_id', $this->p1->id);
        $this->assertSame(['10.00', '35.00', '35.00', '350.00', '315.00', '15.75', '330.75'],
            [$gas['discount_percent'], $gas['discount_amount'], $gas['discount'], $gas['subtotal'], $gas['taxable'], $gas['tax'], $gas['total']]);
        $this->assertSame(['600.00', '35.00', '5.83', '565.00', '45.75', '610.75'],
            [$c['subtotal'], $c['discount_total'], $c['discount_percent'], $c['taxable_total'], $c['tax_total'], $c['total']]);

        // PATCH can change the discount; over the cap is refused.
        $this->api('PATCH', '/cart/items/'.$this->p2->id, ['shop_id' => $this->shop->id, 'qty' => 10, 'discount_percent' => 50])->assertStatus(422)
            ->assertJsonValidationErrors('discount_percent');
        $this->api('PATCH', '/cart/items/'.$this->p2->id, ['shop_id' => $this->shop->id, 'qty' => 10, 'discount_percent' => 4])->assertOk()
            ->assertJsonPath('data.discount_total', '45.00');

        // Checkout without items[] uses the cart's discounts: same total as GET /cart.
        $placed = $this->api('POST', '/cart/checkout', ['shop_id' => $this->shop->id], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data');
        $this->assertSame(['45.00', '598.75'], [$placed['discount_total'], $placed['total']]); // 315+15.75 + (240+28.80)
        $this->assertSame('598.75', $this->api('GET', '/orders')->json('data.0.total'));
    }

    public function test_checkout_rejects_a_bad_discount_and_keeps_the_cart(): void
    {
        config(['fieldapp.orders.max_discount_percent' => 10]);
        $this->api('POST', '/cart/items', ['shop_id' => $this->shop->id, 'product_id' => $this->p1->id, 'qty' => 1])->assertSuccessful();
        $go = fn (array $items) => $this->api('POST', '/cart/checkout', ['shop_id' => $this->shop->id, 'items' => $items], ['Idempotency-Key' => (string) Str::uuid()]);

        $go([['product_id' => $this->p1->id, 'discount_percent' => 12]])->assertStatus(422)->assertJsonValidationErrors('items.0.discount_percent');
        $go([['product_id' => $this->p2->id, 'discount_percent' => 5]])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->assertSame(0, Order::count());
        $this->api('GET', '/cart?shop_id='.$this->shop->id)->assertJsonPath('data.line_count', 1);

        // No items at all: checkout works as before, without discount.
        $this->api('POST', '/cart/checkout', ['shop_id' => $this->shop->id], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('data.discount_total', '0.00')->assertJsonPath('data.total', '183.75');
    }

    public function test_invoice_and_credit_note_use_the_discounted_price(): void
    {
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 4, 'discount_percent' => 10]])->assertCreated();
        $order = Order::sole();
        $sales = app(SalesService::class);
        // Deliver 2 of 4: 2 × 175 = 350 − 35 = 315 + 5% = 330.75
        $inv = $sales->deliver($order, [$order->lines[0]->id => 2]);
        $this->assertSame('330.75', number_format((float) $inv->total, 2, '.', ''));
        $this->assertSame('330.75', $this->api('GET', '/orders')->json('data.0.invoice.total'));
        // Return 1: 175 − 17.50 = 157.50 + 5% = 165.375 → 165.37 (lineTotal cuts to 2 dp, as for every invoice)
        $cn = $sales->processReturn($order->fresh(), $order->lines[0]->id, 1, 0, 'Excess');
        $this->assertSame('165.37', number_format((float) $cn->amount, 2, '.', ''));

        $this->get(route('erp.invoice', $inv))->assertOk()->assertSee('Discount')->assertSee('330.75')->assertSee('315.00');
    }

    public function test_by_default_any_discount_up_to_100_percent_is_accepted(): void
    {
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 20]])->assertCreated()
            ->assertJsonPath('data.items.0.discount_amount', '35.00'); // 20% of 175
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 100.01]])->assertStatus(422)
            ->assertJsonValidationErrors('items.0.discount_percent');
    }

    public function test_discount_is_capped_validated_and_optional(): void
    {
        config(['fieldapp.orders.max_discount_percent' => 10]);
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 15]])->assertStatus(422)
            ->assertJsonValidationErrors('items.0.discount_percent')->assertJsonPath('errors', ['items.0.discount_percent' => ['Discount can be at most 10%.']]);
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => -1]])->assertStatus(422)->assertJsonValidationErrors('items.0.discount_percent');
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 'abc']])->assertStatus(422)->assertJsonValidationErrors('items.0.discount_percent');
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 5], ['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 8]])
            ->assertStatus(422)->assertJsonValidationErrors('items.1.discount_percent');
        $this->assertSame(0, Order::count(), 'nothing saved on a rejected order');

        // Same product twice with the same discount merges; no discount_percent is the same as 0; client totals are ignored.
        $o = $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 5], ['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 5],
            ['product_id' => $this->p2->id, 'qty' => 2]], ['total' => 1, 'discount_total' => 999])->assertCreated()->json('data');
        $this->assertSame([2, '5.00', '17.50'], [$o['items'][0]['qty'], $o['items'][0]['discount_percent'], $o['items'][0]['discount_amount']]);
        $this->assertSame('0.00', $o['items'][1]['discount_percent']);
        $this->assertSame('17.50', $o['discount_total']);

        config(['fieldapp.orders.max_discount_percent' => 0]);
        $this->postOrder([['product_id' => $this->p1->id, 'qty' => 1, 'discount_percent' => 1]])->assertStatus(422)
            ->assertJsonPath('errors', ['items.0.discount_percent' => ['Discounts are not allowed.']]);
    }

    public function test_line_formula_matches_checkout_pricing_when_there_is_no_discount(): void
    {
        $sales = app(SalesService::class);
        foreach ([[175, 5, 2], [25, 12, 10], [19.99, 18, 7], [0.33, 12, 3], [1234.56, 28, 9]] as [$price, $gst, $qty]) {
            $a = OrderResource::lineAmounts($price, $gst, $qty, 0);
            $this->assertSame($sales->lineTotal($price, $gst, $qty), $a['total'], "price {$price} gst {$gst} qty {$qty}");
            $this->assertSame('0.00', $a['discount_amount']);
        }
        foreach ([[175, 5, 2, 10], [19.99, 18, 7, 7.5], [0.33, 12, 3, 33.33]] as [$price, $gst, $qty, $pct]) {
            $a = OrderResource::lineAmounts($price, $gst, $qty, $pct);
            $this->assertSame($sales->lineTotal($price, $gst, $qty, $pct), $a['total'], 'API line total = stored line total');
            $this->assertSame(round((float) $a['subtotal'] - (float) $a['discount_amount'], 2), (float) $a['taxable']);
        }
        $this->assertSame('100.00', OrderResource::lineAmounts(10, 5, 1, 150)['discount_percent'], 'capped at 100%');
        $this->assertSame('0.00', OrderResource::lineAmounts(10, 5, 1, 100)['total']);
        $this->assertSame('0.00', OrderResource::lineAmounts(10, 5, 1, -5)['discount_percent']);
    }
}
