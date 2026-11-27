<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Resources\App\OrderResource;
use App\Models\Shop;
use App\Services\AttendanceService;
use App\Services\CartService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Field-app cart: build an order for a shop line by line, then check out into a normal confirmed order. */
class CartController extends FieldController
{
    public function __construct(private CartService $carts, private AttendanceService $attendance) {}

    /** GET /cart?shop_id= */
    public function show(Request $r)
    {
        $shop = $this->shop($r, false);

        return response()->json(['data' => $this->carts->summary($this->carts->find($r->user(), $shop), $shop)]);
    }

    /** GET /carts — every shop with an open cart. */
    public function index(Request $r)
    {
        return response()->json(['data' => $this->carts->openCarts($r->user())->map(fn ($c) => [
            'shop' => ['id' => $c->shop->id, 'name' => $c->shop->name], 'line_count' => $c->items_count,
            'updated_at' => $c->updated_at->toIso8601String(),
        ])->values()]);
    }

    /**
     * POST /cart/items { shop_id, product_id, qty, discount_percent? } — adds to an existing line if the product is
     * already there. discount_percent sets the line's discount; leave it out to keep the current one (0 on a new line).
     */
    public function add(Request $r)
    {
        $shop = $this->shop($r, true);
        [$discRules, $discMessages] = $this->discountRules('discount_percent');
        $d = $r->validate(['product_id' => 'required|integer', 'qty' => 'required|integer|min:1|max:'.CartService::MAX_QTY] + $discRules, $discMessages);
        $cart = $this->carts->add($r->user(), $shop, (int) $d['product_id'], (int) $d['qty'], self::pct($d));

        return response()->json(['data' => $this->carts->summary($cart->fresh(), $shop)]);
    }

    /** PATCH /cart/items/{product} { shop_id, qty, discount_percent? } — sets the quantity (0 removes the line) and optionally the discount. */
    public function update(Request $r, int $product)
    {
        $shop = $this->shop($r, true);
        [$discRules, $discMessages] = $this->discountRules('discount_percent');
        $d = $r->validate(['qty' => 'required|integer|min:0|max:'.CartService::MAX_QTY] + $discRules, $discMessages);
        $cart = $this->carts->setQty($r->user(), $shop, $product, (int) $d['qty'], self::pct($d));

        return response()->json(['data' => $this->carts->summary($cart->fresh(), $shop)]);
    }

    /** discount_percent from validated input: null when it was not sent (keep the line's current discount). */
    private static function pct(array $d): ?float
    {
        return array_key_exists('discount_percent', $d) && $d['discount_percent'] !== null ? round((float) $d['discount_percent'], 2) : null;
    }

    /** DELETE /cart/items/{product}?shop_id= */
    public function remove(Request $r, int $product)
    {
        $shop = $this->shop($r, false);
        $cart = $this->carts->remove($r->user(), $shop, $product);

        return response()->json(['data' => $this->carts->summary($cart?->fresh(), $shop)]);
    }

    /** DELETE /cart?shop_id= */
    public function clear(Request $r)
    {
        $shop = $this->shop($r, false);
        $this->carts->clear($r->user(), $shop);

        return response()->json(['data' => $this->carts->summary(null, $shop), 'message' => 'Cart cleared.']);
    }

    /** POST /cart/checkout { shop_id, remarks? } + Idempotency-Key — places the order and empties the cart. */
    public function checkout(Request $r)
    {
        $key = $this->idempotencyKey($r);
        $shop = $this->shop($r, true);
        // Optional per-item discount %. Quantities come from the saved cart; any qty, price, discount amount,
        // subtotal, tax or total in the body is ignored and recomputed by the server.
        [$discRules, $discMessages] = $this->discountRules();
        $d = $r->validate(['remarks' => 'nullable|string|max:500', 'items' => 'nullable|array|max:100',
            'items.*.product_id' => 'required|integer'] + $discRules, $discMessages);
        $this->attendance->assertOnDuty($r->user());
        // Items that carry a discount_percent override the discount saved on the cart line; others keep it.
        $sent = array_filter($d['items'] ?? [], fn ($i) => isset($i['discount_percent']));
        [$order, $replayed] = $this->carts->checkout($r->user(), $shop, $key, $d['remarks'] ?? null, $this->discountsFrom($sent));

        return $this->created(new OrderResource($order->fresh(['shop', 'staff', 'lines.product', 'invoice'])), $replayed);
    }

    /** The shop must belong to the caller's distributor; adding/checking out also needs it to be active. */
    private function shop(Request $r, bool $mustBeActive): Shop
    {
        $rule = Rule::exists('shops', 'id')->where('distributor_id', $this->did());
        if ($mustBeActive) {
            $rule = $rule->where('status', 'active');
        }
        $id = $r->validate(['shop_id' => ['required', 'integer', $rule]], ['shop_id.exists' => $mustBeActive
            ? 'Select an active shop of your distributor.' : 'Select a shop of your distributor.'])['shop_id'];

        return Shop::findOrFail($id);
    }
}
