<?php

use App\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index']);
Route::get('/about', [HomeController::class, 'about']);
Route::get('/contact', [HomeController::class, 'contact']);
Route::get('/service', [HomeController::class, 'service']);
Route::get('/project', [HomeController::class, 'project']);
Route::get('/product/{id}', [HomeController::class, 'productDetail']);
Route::get('/terms', [HomeController::class, 'terms']);
Route::get('/privacy', [HomeController::class, 'privacy']);
Route::get('/faq', [HomeController::class, 'faq']);
Route::get('/video', [HomeController::class, 'video']);

// ---------------- Distribution ERP ----------------
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DistributorFinanceController as F;
use App\Http\Controllers\DistributorStockController as DS;
use App\Http\Controllers\DoctorVisitController as DV;
use App\Http\Controllers\DeleteController as DEL;
use App\Http\Controllers\ErpController as E;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::redirect('/admin', '/login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');
    Route::get('/forgot-password', [AuthController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendReset'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:5,1')->name('password.update');
});
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::prefix('erp')->name('erp.')->middleware(['auth', 'role'])->group(function () {
    Route::get('/', [E::class, 'dashboard'])->name('dashboard');
    Route::get('/help', [E::class, 'help'])->name('help');
    Route::get('/products', [E::class, 'products'])->name('products');
    Route::get('/stock', [E::class, 'stock'])->name('stock');
    Route::get('/ledger', [E::class, 'ledger'])->name('ledger');
    Route::get('/transfers', [E::class, 'transfers'])->name('transfers');
    Route::get('/transfers/{transfer}/invoice', [E::class, 'transferInvoice'])->whereNumber('transfer')->name('transfers.invoice');
    Route::post('/transfers/{transfer}/{action}', [E::class, 'transferAction'])->whereIn('action', ['approve', 'dispatch', 'receive'])->name('transfers.action');
    Route::get('/shops', [E::class, 'shops'])->name('shops');
    Route::get('/shops/{shop}', [E::class, 'shop'])->name('shop');
    Route::get('/orders', [E::class, 'orders'])->name('orders');
    Route::get('/orders/stock', [E::class, 'orderStock'])->name('orders.stock');
    Route::get('/invoices', [E::class, 'invoices'])->name('invoices');
    Route::get('/invoices/{invoice}', [E::class, 'invoice'])->name('invoice');
    Route::get('/payments', [E::class, 'payments'])->name('payments');

    Route::middleware('role:distributor,staff')->group(function () {
        Route::post('/orders', [E::class, 'saveOrder'])->name('orders.store');
        Route::post('/orders/{order}/{action}', [E::class, 'orderAction'])->name('orders.action');
        Route::post('/payments', [E::class, 'savePayment'])->name('payments.store');
    });
    // Invoice correction: admin and the distributor (owner) only; staff cannot change an issued bill.
    Route::middleware('role:distributor')->post('/invoices/{invoice}/correct', [E::class, 'correctInvoice'])->whereNumber('invoice')->name('invoices.correct');
    Route::middleware('role:distributor')->group(function () {
        Route::post('/invoices/{invoice}/delete', [DEL::class, 'invoice'])->whereNumber('invoice')->name('invoices.delete');
        Route::post('/payments/{payment}/delete', [DEL::class, 'payment'])->whereNumber('payment')->name('payments.delete');
        Route::post('/shops/{shop}/delete', [DEL::class, 'shop'])->whereNumber('shop')->name('shops.delete');
        Route::post('/users/{user}/delete', [DEL::class, 'user'])->whereNumber('user')->name('users.delete');
        Route::post('/doctor-visits/{visit}/delete', [DEL::class, 'doctorVisit'])->whereNumber('visit')->name('doctor-visits.delete');
    });
    Route::middleware('role:distributor,accounts_manager')->group(function () {
        Route::post('/payments/{payment}/verify', [E::class, 'verifyPayment'])->name('payments.verify');
        Route::post('/expenses/{expense}/review', [E::class, 'reviewExpense'])->name('expenses.review');
        Route::post('/expenses/{expense}/delete', [DEL::class, 'expense'])->whereNumber('expense')->name('expenses.delete');
    });
    // Field staff records: managers and auditors, not other staff.
    Route::middleware('role:distributor,accounts_manager,viewer')->group(function () {
        Route::get('/attendance', [E::class, 'attendance'])->name('attendance');
        Route::get('/expenses', [E::class, 'expenses'])->name('expenses');
        Route::get('/expenses/{expense}/receipt', [E::class, 'expenseReceipt'])->name('expenses.receipt');
        Route::get('/doctor-visits', [DV::class, 'index'])->name('doctor-visits');
        Route::get('/doctor-visits/{visit}', [DV::class, 'show'])->whereNumber('visit')->name('doctor-visits.show');
        Route::get('/doctor-visits/{visit}/photo', [DV::class, 'photo'])->whereNumber('visit')->name('doctor-visits.photo');
    });
    Route::middleware('role:distributor')->group(function () {
        Route::post('/shops', [E::class, 'saveShop'])->name('shops.store');
        Route::post('/shops/{shop}', [E::class, 'updateShop'])->name('shops.update');
        Route::get('/users', [E::class, 'users'])->name('users');
        Route::post('/users', [E::class, 'saveUser'])->name('users.store');
        Route::post('/users/{user}/status', [E::class, 'setUserStatus'])->name('users.status');
        Route::post('/users/{user}/password', [E::class, 'setUserPassword'])->name('users.password');
        Route::post('/users/{user}/phone', [E::class, 'setUserPhone'])->name('users.phone');
    });
    Route::middleware('role:inventory_manager')->group(function () {
        Route::post('/products', [E::class, 'saveProduct'])->name('products.store');
        Route::post('/products/categories', [E::class, 'saveCategory'])->name('categories.store');
        Route::post('/products/categories/{category}', [E::class, 'saveCategory'])->whereNumber('category')->name('categories.update');
        Route::post('/products/categories/{category}/delete', [E::class, 'deleteCategory'])->whereNumber('category')->name('categories.delete');
        Route::post('/products/{product}', [E::class, 'saveProduct'])->whereNumber('product')->name('products.update');
        Route::post('/products/{product}/delete', [DEL::class, 'product'])->whereNumber('product')->name('products.delete');
        Route::post('/transfers/{transfer}/delete', [DEL::class, 'transfer'])->whereNumber('transfer')->name('transfers.delete');
        Route::post('/warehouses', [E::class, 'saveWarehouse'])->name('warehouses.store');
        Route::post('/stock/receive', [E::class, 'receiveStock'])->name('stock.receive');
        Route::post('/stock/adjust', [E::class, 'adjustStock'])->name('stock.adjust');
        Route::post('/transfers', [E::class, 'saveTransfer'])->name('transfers.store');
        Route::get('/transfers/stock', [E::class, 'transferStock'])->name('transfers.stock');
    });
    Route::middleware('role:viewer')->get('/audit', [E::class, 'audit'])->name('audit');

    // Distributor finance (company → distributor receivables). Read: admin, accounts manager, viewer. Change money: admin, accounts manager.
    Route::prefix('finance')->name('finance')->middleware('role:accounts_manager,viewer')->group(function () {
        Route::get('/', [F::class, 'index'])->name('');
        Route::get('/report', [F::class, 'report'])->name('.report');
        Route::get('/distributors/{distributor}', [F::class, 'show'])->whereNumber('distributor')->name('.distributor');
        Route::get('/invoices/{invoice}', [F::class, 'invoice'])->whereNumber('invoice')->name('.invoice');
        Route::get('/payments/{payment}', [F::class, 'receipt'])->whereNumber('payment')->name('.receipt');
        Route::get('/payments/{payment}/proof', [F::class, 'proof'])->whereNumber('payment')->name('.proof');
        Route::middleware('role:accounts_manager')->group(function () {
            Route::post('/distributors/{distributor}/payments', [F::class, 'storePayment'])->whereNumber('distributor')->name('.payments.store');
            Route::post('/distributors/{distributor}/apply-advance', [F::class, 'applyAdvances'])->whereNumber('distributor')->name('.advance.apply');
            Route::post('/distributors/{distributor}/remind', [F::class, 'remind'])->whereNumber('distributor')->middleware('throttle:30,1')->name('.remind');
            Route::post('/payments/{payment}/allocate', [F::class, 'allocate'])->whereNumber('payment')->name('.payments.allocate');
            Route::post('/payments/{payment}/reverse', [F::class, 'reversePayment'])->whereNumber('payment')->name('.payments.reverse');
            Route::post('/allocations/{allocation}/release', [F::class, 'releaseAllocation'])->whereNumber('allocation')->name('.allocations.release');
            Route::post('/invoices/{invoice}/cancel', [F::class, 'cancelInvoice'])->whereNumber('invoice')->name('.invoices.cancel');
            Route::post('/invoices/{invoice}/gst', [F::class, 'changeGst'])->whereNumber('invoice')->name('.invoices.gst');
        });
    });
    // Admin-only: Role middleware always admits admin, and no real role is named "__admin_only".
    Route::middleware('role:__admin_only')->group(function () {
        Route::get('/distributors', [E::class, 'distributors'])->name('distributors');
        Route::get('/distributors/report', [DS::class, 'report'])->name('distributors.report');
        Route::get('/distributors/{distributor}', [DS::class, 'show'])->whereNumber('distributor')->name('distributors.show');
        Route::get('/distributors/{distributor}/export', [DS::class, 'export'])->whereNumber('distributor')->name('distributors.export');
        Route::post('/distributors/{distributor}/stock', [DS::class, 'operate'])->whereNumber('distributor')->name('distributors.stock');
        Route::get('/ledger/{movement}', [DS::class, 'movement'])->whereNumber('movement')->name('ledger.show');
        Route::post('/distributors', [E::class, 'saveDistributor'])->name('distributors.store');
        Route::post('/distributors/{distributor}', [E::class, 'updateDistributor'])->name('distributors.update');
        Route::post('/distributors/{distributor}/status', [E::class, 'setDistributorStatus'])->name('distributors.status');
        Route::post('/distributors/{distributor}/delete', [DEL::class, 'distributor'])->whereNumber('distributor')->name('distributors.delete');
        Route::post('/distributors/{distributor}/geofence', [E::class, 'setGeofence'])->name('distributors.geofence');
        Route::post('/ledger/{movement}/reverse', [E::class, 'reverseMovement'])->name('ledger.reverse');
        Route::post('/warehouses/{location}/delete', [E::class, 'deleteWarehouse'])->name('warehouses.delete');
        Route::post('/expenses/categories', [E::class, 'saveExpenseCategory'])->name('expense-categories.store');
        Route::post('/expenses/categories/{category}', [E::class, 'saveExpenseCategory'])->whereNumber('category')->name('expense-categories.update');
        Route::post('/expenses/categories/{category}/delete', [E::class, 'deleteExpenseCategory'])->whereNumber('category')->name('expense-categories.delete');
    });
});
