<?php

namespace App\Support;

use App\Models\Distributor;
use App\Models\DistributorInvoice;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Transfer;
use App\Services\SalesService;
use Illuminate\Support\Carbon;

/**
 * Builds the data for the printed GST tax invoice (resources/views/erp/partials/tax-invoice.blade.php), the
 * same layout for every invoice the system prints:
 *  - shop invoice: the distributor sells to a shop;
 *  - transfer / distributor invoice: SL Homoeo Pharma sells to a distributor.
 *
 * Lines show list price, discount %, net price and the taxable amount; GST is summed per rate and split into
 * CGST + SGST within the seller's state, or IGST when the buyer's GSTIN belongs to another state. Any paisa
 * difference against the stored invoice total is printed as "Round off" so the grand total always matches.
 */
final class TaxInvoice
{
    public const STATES = [
        '01' => 'Jammu & Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand',
        '06' => 'Haryana', '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura',
        '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand', '21' => 'Odisha',
        '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat', '26' => 'Dadra & Nagar Haveli and Daman & Diu',
        '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep', '32' => 'Kerala',
        '33' => 'Tamil Nadu', '34' => 'Puducherry', '35' => 'Andaman & Nicobar Islands', '36' => 'Telangana',
        '37' => 'Andhra Pradesh', '38' => 'Ladakh', '97' => 'Other Territory',
    ];

    /** GSTIN format: 2-digit state, PAN (5 letters, 4 digits, 1 letter), entity number, Z, check character. */
    public const GSTIN_REGEX = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /** Shop invoice: issued by the distributor to the shop for an order's delivered quantities. */
    public static function forShopInvoice(Invoice $invoice, Order $order): array
    {
        $d = $order->distributor;
        $lines = [];
        foreach ($order->lines->where('delivered_qty', '>', 0)->values() as $l) {
            $qty = (int) $l->delivered_qty;
            $gross = round((float) $l->price * $qty, 2);
            $disc = (float) SalesService::lineDiscount($l->price, $qty, $l->discount_pct ?? 0);
            $taxable = round($gross - $disc, 2);
            $total = (float) app(SalesService::class)->lineTotal($l->price, $l->tax_rate, $qty, $l->discount_pct ?? 0);
            $lines[] = self::line($l->product->name, $l->product->sku, $qty, $l->product->unit, $l->price, $l->discount_pct, $taxable, $l->tax_rate, $total - $taxable);
        }
        $shop = $invoice->shop;

        return self::assemble([
            'seller' => self::distributorParty($d) + ['company' => false],
            'number' => $invoice->number,
            'date' => $invoice->created_at,
            'issue_date' => $invoice->issue_date,
            'refs' => array_filter(['Order No.' => $order->number, 'Due Date' => $invoice->due_date?->format('d-m-Y')]),
            'note' => $invoice->revision ? 'Revised invoice · revision '.$invoice->revision.' · '.$invoice->revised_at?->setTimezone('Asia/Kolkata')->format('d-m-Y') : null,
            'buyer' => ['name' => $shop->name, 'contact' => $shop->owner, 'address' => $shop->address, 'area' => $shop->area, 'phone' => $shop->phone, 'gstin' => null, 'dl' => null],
            'lines' => $lines,
            'total' => (float) $invoice->total,
        ]);
    }

    /** Company → distributor invoice raised when a transfer was dispatched (amounts as billed, frozen). */
    public static function forDistributorInvoice(DistributorInvoice $invoice): array
    {
        $lines = $invoice->items->map(fn ($l) => self::line($l->product_name, $l->sku, (int) $l->qty, $l->unit, $l->unit_price, $l->discount_pct, (float) $l->taxable, $l->tax_rate, (float) $l->tax))->all();

        return self::assemble([
            'seller' => self::companyParty(),
            'number' => $invoice->number,
            'date' => $invoice->created_at,
            'issue_date' => $invoice->invoice_date,
            'refs' => array_filter(['Transfer No.' => $invoice->transfer?->number, 'Due Date' => $invoice->due_date?->format('d-m-Y')]),
            'note' => $invoice->status === 'cancelled' ? 'CANCELLED' : null,
            'buyer' => self::distributorParty($invoice->distributor, $invoice->buyer_gstin),
            'lines' => $lines,
            'total' => (float) $invoice->total,
        ]);
    }

    /** Transfer invoice: the stock transfer's own lines (before dispatch there is no distributor invoice yet). */
    public static function forTransfer(Transfer $t): array
    {
        $lines = $t->lines->map(function ($l) {
            $a = $l->totals();

            return self::line($l->product->name, $l->product->sku, (int) $l->qty, $l->product->unit, $l->unit_price, $l->discount_pct, $a['taxable'], $l->tax_rate, $a['tax']);
        })->all();
        $dist = $t->to->distributor;

        return self::assemble([
            'seller' => self::companyParty(),
            'number' => $t->invoiceNumber(),
            'date' => $t->dispatched_at ?? $t->created_at,
            'issue_date' => $t->dispatched_at ?? $t->created_at,
            'refs' => ['Transfer No.' => $t->number, 'Dispatched from' => $t->from->name],
            'note' => $t->remarks ? 'Remarks: '.$t->remarks : null,
            'buyer' => $dist ? self::distributorParty($dist, $t->buyer_gstin) : ['name' => $t->to->name, 'contact' => null, 'address' => null, 'area' => null, 'phone' => null, 'gstin' => null, 'dl' => null],
            'lines' => $lines,
            'total' => $t->totals()['total'],
        ]);
    }

    public static function companyParty(): array
    {
        return [
            'name' => config('finance.company_name'), 'address' => config('finance.company_address'),
            'gstin' => config('finance.company_gstin'), 'dl' => config('finance.drug_licence_no'),
            'phone' => config('finance.company_mobile'), 'web' => config('finance.company_web'), 'email' => null,
            'company' => true,
        ];
    }

    /** $gstin: the GSTIN chosen for one invoice; null uses the one saved on the distributor. */
    public static function distributorParty(Distributor $d, ?string $gstin = null): array
    {
        return [
            'name' => $d->business_name, 'contact' => $d->contact_person, 'address' => $d->address, 'area' => $d->area,
            'phone' => $d->phone, 'email' => $d->email, 'web' => null, 'gstin' => $gstin ?: $d->gstin, 'dl' => $d->drug_licence_no,
        ];
    }

    /** "Uttar Pradesh (09)" from a GSTIN or state code; null when unknown. */
    public static function stateName(?string $gstinOrCode): ?string
    {
        $code = substr((string) $gstinOrCode, 0, 2);

        return isset(self::STATES[$code]) ? self::STATES[$code].' ('.$code.')' : null;
    }

    private static function line(string $name, ?string $sku, int $qty, ?string $unit, $price, $discPct, float $taxable, $rate, float $tax): array
    {
        return [
            'name' => $name, 'sku' => $sku, 'hsn' => config('finance.hsn_code'), 'qty' => $qty, 'unit' => $unit,
            'price' => (float) $price, 'disc_pct' => (float) $discPct, 'net' => $qty ? round($taxable / $qty, 2) : 0.0,
            'amount' => round($taxable, 2), 'rate' => (float) $rate, 'tax' => round($tax, 2),
        ];
    }

    private static function assemble(array $doc): array
    {
        $sellerState = substr((string) ($doc['seller']['gstin'] ?: config('finance.company_gstin')), 0, 2);
        $buyerState = filled($doc['buyer']['gstin'] ?? null) ? substr($doc['buyer']['gstin'], 0, 2) : $sellerState;
        $doc['place_of_supply'] = self::stateName($buyerState) ?? '—';
        $doc['igst'] = $buyerState !== $sellerState;

        $taxes = [];
        foreach ($doc['lines'] as $l) {
            $k = number_format($l['rate'], 2, '.', '');
            $taxes[$k] ??= ['rate' => $l['rate'], 'taxable' => 0.0, 'tax' => 0.0];
            $taxes[$k]['taxable'] = round($taxes[$k]['taxable'] + $l['amount'], 2);
            $taxes[$k]['tax'] = round($taxes[$k]['tax'] + $l['tax'], 2);
        }
        ksort($taxes, SORT_NUMERIC);
        foreach ($taxes as &$t) {
            // CGST and SGST are half each; any odd paisa goes to SGST so the two always add up to the tax.
            $t['cgst'] = $doc['igst'] ? 0.0 : floor($t['tax'] * 50) / 100;
            $t['sgst'] = $doc['igst'] ? 0.0 : round($t['tax'] - $t['cgst'], 2);
            $t['igst'] = $doc['igst'] ? $t['tax'] : 0.0;
        }
        unset($t);
        $doc['taxes'] = array_values($taxes);
        $doc['qty'] = array_sum(array_column($doc['lines'], 'qty'));
        $doc['taxable'] = round(array_sum(array_column($doc['lines'], 'amount')), 2);
        $doc['tax'] = round(array_sum(array_column($doc['lines'], 'tax')), 2);
        $doc['total'] = round((float) $doc['total'], 2);
        $doc['round_off'] = round($doc['total'] - $doc['taxable'] - $doc['tax'], 2);
        $doc['words'] = self::rupeesInWords($doc['total']);
        $doc['date'] = $doc['date'] ? Carbon::parse($doc['date'])->setTimezone('Asia/Kolkata') : null;
        $doc['seller']['company'] ??= false;

        return $doc;
    }

    /** 13920 → "Rupees Thirteen Thousand Nine Hundred Twenty Only"; paise are added when present. Indian grouping (lakh, crore). */
    public static function rupeesInWords(float $amount): string
    {
        $amount = round(abs($amount), 2);
        $rupees = (int) floor($amount);
        $paise = (int) round(($amount - $rupees) * 100);
        $words = 'Rupees '.($rupees ? self::words($rupees) : 'Zero');
        if ($paise) {
            $words .= ' and '.self::words($paise).' Paise';
        }

        return $words.' Only';
    }

    private static function words(int $n): string
    {
        $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen',
            'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
        $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
        $two = fn (int $x) => $x < 20 ? $ones[$x] : trim($tens[intdiv($x, 10)].' '.$ones[$x % 10]);
        $three = fn (int $x) => trim(($x >= 100 ? $ones[intdiv($x, 100)].' Hundred ' : '').$two($x % 100));

        $parts = [];
        if ($n >= 10000000) {
            $parts[] = self::words(intdiv($n, 10000000)).' Crore';
            $n %= 10000000;
        }
        foreach ([[100000, 'Lakh'], [1000, 'Thousand']] as [$unit, $name]) {
            if ($n >= $unit) {
                $parts[] = $two(intdiv($n, $unit)).' '.$name;
                $n %= $unit;
            }
        }
        if ($n) {
            $parts[] = $three($n);
        }

        return implode(' ', $parts);
    }
}
