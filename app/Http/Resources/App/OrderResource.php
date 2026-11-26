<?php

namespace App\Http\Resources\App;

/**
 * Amounts are recomputed from stored line prices (fixed at order time), never from client input.
 *
 * Discounts: a line's discount is read from its stored `discount_pct` (0–100). Order lines have no such column
 * today, because checkout does not take or save a discount, so every discount is 0.00 and the totals equal the
 * undiscounted ones. Same rule as transfer lines: discount on the pre-tax value, GST on what is left, applied
 * exactly once per line; order-level figures are only sums of the lines, never a second discount.
 */
class OrderResource extends ApiResource
{
    public function toArray($request): array
    {
        $sub = $disc = $taxable = $tax = $total = '0';
        $items = $this->lines->map(function ($l) use (&$sub, &$disc, &$taxable, &$tax, &$total) {
            $a = self::lineAmounts($l->price, $l->tax_rate, (int) $l->qty, $l->discount_pct ?? 0);
            $sub = bcadd($sub, $a['subtotal'], 2);
            $disc = bcadd($disc, $a['discount_amount'], 2);
            $taxable = bcadd($taxable, $a['taxable'], 2);
            $tax = bcadd($tax, $a['tax'], 2);
            $total = bcadd($total, $a['total'], 2);

            return [
                'id' => $l->id, 'product_id' => $l->product_id, 'name' => $l->product->name, 'sku' => $l->product->sku,
                'unit' => $l->product->unit, 'qty' => (int) $l->qty, 'delivered_qty' => (int) $l->delivered_qty,
                'price' => self::money($l->price), 'tax_rate' => self::money($l->tax_rate),
                'discount' => $a['discount_amount'], // kept for older app builds: same value as discount_amount
                'discount_percent' => $a['discount_percent'], 'discount_amount' => $a['discount_amount'],
                'subtotal' => $a['subtotal'], 'taxable' => $a['taxable'], 'tax' => $a['tax'], 'total' => $a['total'],
            ];
        });

        return [
            'id' => $this->id, 'number' => $this->number, 'status' => $this->status,
            'shop' => ['id' => $this->shop->id, 'name' => $this->shop->name],
            'staff' => $this->staff ? ['id' => $this->staff->id, 'name' => $this->staff->name] : null,
            'items' => $items,
            'subtotal' => $sub, 'discount_total' => $disc,
            // Effective % across the order (discount_total / subtotal), for display only.
            'discount_percent' => bccomp($sub, '0', 2) > 0 ? number_format(round((float) $disc / (float) $sub * 100, 2), 2, '.', '') : '0.00',
            'taxable_total' => $taxable, 'tax_total' => $tax, 'total' => $total,
            'invoice' => $this->invoice ? ['number' => $this->invoice->number, 'total' => self::money($this->invoice->total)] : null,
            'remarks' => $this->remarks, 'failure_reason' => $this->failure_reason,
            'created_at' => self::iso($this->created_at), 'delivered_at' => self::iso($this->delivered_at),
        ];
    }

    /**
     * subtotal = price × qty; discount_amount = subtotal × discount% (2 dp); taxable = subtotal − discount;
     * total = taxable + taxable × GST% (rounded once, as SalesService::lineTotal does); tax = total − taxable.
     * With a 0% discount this gives exactly SalesService::lineTotal(), so existing totals do not change.
     *
     * @return array{subtotal: string, discount_percent: string, discount_amount: string, taxable: string, tax: string, total: string}
     */
    public static function lineAmounts($price, $taxRate, int $qty, $discountPct = 0): array
    {
        $pct = number_format(min(100, max(0, (float) $discountPct)), 2, '.', '');
        $net = bcmul((string) $price, (string) $qty, 2);
        $discount = number_format(round((float) bcmul($net, $pct, 4) / 100, 2), 2, '.', '');
        $taxable = bcsub($net, $discount, 2);
        $gross = bcadd($taxable, bcdiv(bcmul($taxable, (string) $taxRate, 4), '100', 4), 2);

        return ['subtotal' => $net, 'discount_percent' => $pct, 'discount_amount' => $discount,
            'taxable' => $taxable, 'tax' => bcsub($gross, $taxable, 2), 'total' => $gross];
    }
}
