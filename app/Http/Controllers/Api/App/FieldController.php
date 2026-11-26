<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Support\BusinessDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Base for /api/app endpoints. Identity and distributor always come from the token's
 * user (EnsureFieldStaff guarantees both are active); client-supplied staff or
 * distributor IDs are never read.
 */
abstract class FieldController extends Controller
{
    protected function did(): int
    {
        return (int) auth()->user()->distributor_id;
    }

    protected function uid(): int
    {
        return (int) auth()->id();
    }

    /** Validation rule: an active shop belonging to the caller's distributor. */
    protected function ownShopRule()
    {
        return Rule::exists('shops', 'id')->where('distributor_id', $this->did())->where('status', 'active');
    }

    protected function ownShop(int $id): Shop
    {
        return Shop::where('distributor_id', $this->did())->findOrFail($id);
    }

    /** Required Idempotency-Key header for retryable posts (8-64 chars, [A-Za-z0-9_-]). */
    protected function idempotencyKey(Request $r): string
    {
        $key = (string) $r->header('Idempotency-Key');
        if (! preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key)) {
            throw ValidationException::withMessages(['idempotency_key' => 'An Idempotency-Key header (8-64 letters, digits, - or _) is required.']);
        }

        return $key;
    }

    /**
     * Validation for an optional per-item `discount_percent` (0 to fieldapp.orders.max_discount_percent, 2 dp).
     *
     * @return array{0: array, 1: array} [rules, messages]
     */
    protected function discountRules(): array
    {
        $max = min(100, max(0, (float) config('fieldapp.orders.max_discount_percent')));

        return [['items.*.discount_percent' => 'nullable|numeric|decimal:0,2|min:0|max:'.$max], [
            'items.*.discount_percent.max' => $max > 0 ? 'Discount can be at most '.rtrim(rtrim(number_format($max, 2), '0'), '.').'%.' : 'Discounts are not allowed.',
            'items.*.discount_percent.min' => 'Discount cannot be negative.',
            'items.*.discount_percent.numeric' => 'Discount must be a number.',
            'items.*.discount_percent.decimal' => 'Discount can have at most 2 decimals.',
        ]];
    }

    /**
     * [product_id => discount %] from validated items. Only the percentage is used: discount amounts, prices and
     * totals sent by the app are ignored and recomputed by the server. One product with two different discounts is a 422.
     */
    protected function discountsFrom(array $items): array
    {
        $out = [];
        foreach ($items as $n => $i) {
            $pid = (int) $i['product_id'];
            $pct = round((float) ($i['discount_percent'] ?? 0), 2);
            if (array_key_exists($pid, $out) && $out[$pid] !== $pct) {
                throw ValidationException::withMessages(["items.{$n}.discount_percent" => 'The same product is listed twice with different discounts. Send it once.']);
            }
            $out[$pid] = $pct;
        }

        return $out;
    }

    /** 201 for a new record, 200 with Idempotent-Replayed: true when a retry returned the original. */
    protected function created(JsonResource $resource, bool $replayed): JsonResponse
    {
        return $resource->response()->setStatusCode($replayed ? 200 : 201)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /** Common list filters: per_page, from/to (business dates). */
    protected function listParams(Request $r, array $extra = []): array
    {
        return $r->validate([
            'per_page' => 'nullable|integer|min:1|max:100',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ] + $extra);
    }

    protected function applyDateRange($q, array $p, string $col = 'created_at')
    {
        return $q->when($p['from'] ?? null, fn ($q, $d) => $q->where($col, '>=', BusinessDay::range($d)[0]))
            ->when($p['to'] ?? null, fn ($q, $d) => $q->where($col, '<=', BusinessDay::range($d)[1]));
    }
}
