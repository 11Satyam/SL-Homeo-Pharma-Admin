<?php

namespace App\Support;

use App\Models\DistributorInvoice;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Payment;
use App\Models\StockBalance;
use App\Models\Transfer;
use App\Models\User;

/**
 * Sidebar structure and "needs attention" counts for the admin layout.
 * Counts are scoped exactly like the pages they link to.
 */
final class AdminNav
{
    /** Who may see company → distributor finance (head-office roles only; never distributor or staff logins). */
    public const FINANCE = ['admin', 'accounts_manager', 'viewer'];

    /** The nav route to highlight: the most specific item whose route (or a child route) is the current page. */
    public static function active(): ?string
    {
        $aliases = ['erp.shops' => 'erp.shop', 'erp.invoices' => 'erp.invoice'];

        return collect(self::groups())->flatten(1)->pluck(0)
            ->filter(fn ($r) => request()->routeIs($r, $r.'.*') || (isset($aliases[$r]) && request()->routeIs($aliases[$r])))
            ->sortByDesc(fn ($r) => strlen($r))->first();
    }

    public static function groups(): array
    {
        $field = ['admin', 'distributor', 'accounts_manager', 'viewer'];

        return [
            'Overview' => [['erp.dashboard', 'Dashboard', 'grid', []]],
            'Inventory' => [
                ['erp.products', 'Products', 'pill', []],
                ['erp.stock', 'Warehouse & Stock', 'warehouse', []],
                ['erp.transfers', 'Stock Transfers', 'truck', []],
                ['erp.ledger', 'Stock Ledger', 'ledger', []],
            ],
            'Sales' => [
                ['erp.orders', 'Orders & Deliveries', 'cart', []],
                ['erp.invoices', 'Invoices & Outstanding', 'file', []],
                ['erp.payments', 'Payments & Collections', 'wallet', []],
                ['erp.shops', 'Shops', 'store', []],
            ],
            'Finance' => [
                ['erp.finance', 'Distributor Outstanding', 'rupee', self::FINANCE],
                ['erp.finance.report', 'Outstanding Report', 'ledger', self::FINANCE],
            ],
            'Field team' => [
                ['erp.attendance', 'Staff Attendance', 'pin', $field],
                ['erp.expenses', 'Staff Expenses', 'receipt', $field],
                ['erp.doctor-visits', 'Doctor Visits', 'map', $field],
            ],
            'Administration' => [
                ['erp.distributors', 'Distributors', 'building', ['admin']],
                ['erp.users', 'Users & Staff', 'users', ['admin', 'distributor']],
                ['erp.audit', 'Audit Logs', 'shield', ['admin', 'viewer']],
            ],
        ];
    }

    /** @return array<string, array{count:int, hot:bool, title:string, text:string, icon:string, tone:string}> keyed by route */
    public static function alerts(User $u): array
    {
        $did = $u->scopedDistributorId();
        $scope = fn ($q) => $did ? $q->where('distributor_id', $did) : $q;
        $a = [];

        $openOrders = $scope(Order::whereIn('status', ['confirmed', 'packed', 'out_for_delivery']))->count();
        $a['erp.orders'] = ['count' => $openOrders, 'hot' => false, 'title' => $openOrders.' open orders', 'text' => 'Awaiting packing or delivery', 'icon' => 'cart', 'tone' => 'info'];

        $overdue = $scope(Invoice::query())->whereDate('due_date', '<', now()->toDateString())->whereRaw(
            'total > (select coalesce(sum(amount),0) from payment_allocations where invoice_id = invoices.id)'
            .' + (select coalesce(sum(amount),0) from credit_notes where invoice_id = invoices.id)')->count();
        $a['erp.invoices'] = ['count' => $overdue, 'hot' => $overdue > 0, 'title' => $overdue.' overdue invoices', 'text' => 'Past due date with balance outstanding', 'icon' => 'file', 'tone' => 'bad'];

        $unverified = $scope(Payment::where('status', 'collected'))->count();
        $a['erp.payments'] = ['count' => $unverified, 'hot' => false, 'title' => $unverified.' collections to verify', 'text' => 'Cash/UPI collected by staff, not yet reconciled', 'icon' => 'wallet', 'tone' => 'warn'];

        if ($u->hasRole('admin', 'distributor', 'accounts_manager', 'viewer')) {
            $exp = $scope(Expense::where('status', 'submitted'))->count();
            $a['erp.expenses'] = ['count' => $exp, 'hot' => false, 'title' => $exp.' expenses to review', 'text' => 'Submitted from the field app', 'icon' => 'receipt', 'tone' => 'warn'];
        }

        if (! $did && $u->hasRole(...self::FINANCE)) {
            $late = DistributorInvoice::overdue()->distinct()->count('distributor_id');
            $a['erp.finance'] = ['count' => $late, 'hot' => $late > 0, 'title' => $late.' distributors overdue', 'text' => 'Stock transfer invoices past their due date', 'icon' => 'rupee', 'tone' => 'bad'];
        }

        if (! $did) {
            $pending = Transfer::whereIn('status', ['draft', 'approved'])->count();
            $a['erp.transfers'] = ['count' => $pending, 'hot' => false, 'title' => $pending.' transfers pending', 'text' => 'Drafts to approve or approved to dispatch', 'icon' => 'truck', 'tone' => 'info'];
            $low = StockBalance::whereHas('location', fn ($q) => $q->where('type', 'warehouse'))
                ->join('products', 'products.id', '=', 'stock_balances.product_id')
                ->whereColumn('stock_balances.qty', '<=', 'products.reorder_level')->count();
            $a['erp.stock'] = ['count' => $low, 'hot' => $low > 0, 'title' => $low.' low-stock items', 'text' => 'Warehouse balance at or below reorder level', 'icon' => 'alert', 'tone' => 'bad'];
        } else {
            $inbound = Transfer::where('status', 'in_transit')->whereHas('to', fn ($l) => $l->where('distributor_id', $did))->count();
            $a['erp.transfers'] = ['count' => $inbound, 'hot' => false, 'title' => $inbound.' inbound transfers', 'text' => 'In transit to your location — receive on arrival', 'icon' => 'truck', 'tone' => 'info'];
        }

        return $a;
    }
}
