<?php

use App\Http\AdministrationController;
use App\Http\AuthController;
use App\Http\AuditController;
use App\Http\AuditMutation;
use App\Http\DirectoryController;
use App\Http\EnsureActiveSession;
use App\Http\GiftCardsController;
use App\Http\ImportController;
use App\Http\InventoryController;
use App\Http\PaymentsController;
use App\Http\PurchasesController;
use App\Http\RegisterController;
use App\Http\ReportsController;
use App\Http\ReturnsController;
use App\Http\RolesController;
use App\Http\SalePaymentIntentsController;
use App\Http\SalesController;
use App\Http\SubscriptionController;
use App\Http\TaxCategoriesController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

foreach (['id', 'shop', 'customer', 'invoice', 'attempt', 'branch', 'product', 'register', 'sale', 'shift', 'gift_card', 'paymentId', 'role'] as $parameter) {
    Route::pattern($parameter, '[a-z0-9]{20}');
}
Route::pattern('clientUuid', '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}');

Route::prefix('v1')->group(function (): void {
    Route::post('billing/mpesa/callback', [SubscriptionController::class, 'callback'])
        ->middleware('throttle:120,1,mpesa-callback:');
    Route::post('payments/mpesa/callback', [SalePaymentIntentsController::class, 'callback'])
        ->middleware('throttle:120,1,pos-mpesa-callback:');

    Route::middleware('throttle:10,1')->group(function (): void {
        Route::post('auth/login', [AuthController::class, 'login']);
        Route::post('auth/forgot-password', [AuthController::class, 'forgot']);
        Route::post('auth/reset-password', [AuthController::class, 'reset']);
    });

    Route::middleware([EnsureActiveSession::class, 'auth:sanctum', 'throttle:180,1'])->group(function (): void {
        Route::get('audit-events', [AuditController::class, 'index'])->middleware('throttle:30,1,audit:');
        Route::get('me', fn (Request $request) => $request->user());
        Route::post('auth/logout', [AuthController::class, 'logout'])->middleware(AuditMutation::class.':auth.logout');
        Route::get('shops', [AdministrationController::class, 'shops']);
        Route::post('shops', [AdministrationController::class, 'onboard'])->middleware(AuditMutation::class.':shop.create,shop');
        Route::post('shops/{shop}/administrators', [AdministrationController::class, 'addAdministrator'])
            ->middleware(AuditMutation::class.':shop.administrator.create,user');
        Route::get('settings', [AdministrationController::class, 'settings']);
        Route::put('settings', [AdministrationController::class, 'updateCapabilities'])->middleware(AuditMutation::class.':settings.capabilities.update,shop');
        Route::patch('settings', [AdministrationController::class, 'updateSettings'])->middleware(AuditMutation::class.':settings.update,shop');
        Route::get('roles', [RolesController::class, 'index']);
        Route::post('roles', [RolesController::class, 'store'])->middleware(AuditMutation::class.':role.create,role');
        Route::get('roles/{role}', [RolesController::class, 'show']);
        Route::put('roles/{role}', [RolesController::class, 'update'])->middleware(AuditMutation::class.':role.update,role');
        Route::patch('roles/{role}', [RolesController::class, 'update'])->middleware(AuditMutation::class.':role.update,role');
        Route::delete('roles/{role}', [RolesController::class, 'destroy'])->middleware(AuditMutation::class.':role.delete,role');
        Route::get('tax-categories', [TaxCategoriesController::class, 'index']);
        Route::post('tax-categories', [TaxCategoriesController::class, 'store'])->middleware(AuditMutation::class.':tax_category.create,tax_category');
        Route::get('receipt-settings', [AdministrationController::class, 'receiptSettings']);
        Route::patch('receipt-settings', [AdministrationController::class, 'updateReceiptSettings'])
            ->middleware(AuditMutation::class.':receipt.settings.update,shop');
        Route::post('receipt-settings/logo', [AdministrationController::class, 'uploadReceiptLogo'])
            ->middleware(AuditMutation::class.':receipt.logo.upload,shop');
        Route::delete('receipt-settings/logo', [AdministrationController::class, 'deleteReceiptLogo'])
            ->middleware(AuditMutation::class.':receipt.logo.delete,shop');
        Route::patch('preferences', [AdministrationController::class, 'preferences'])->middleware(AuditMutation::class.':preferences.update,user');
        Route::get('team/{id?}', [AdministrationController::class, 'team']);
        Route::get('users/{id?}', [AdministrationController::class, 'team']);
        Route::post('users/invitations', [AdministrationController::class, 'invite'])->middleware('throttle:10,1')->middleware(AuditMutation::class.':user.invite,user');
        Route::post('users', [AdministrationController::class, 'user'])->middleware(AuditMutation::class.':user.create,user');
        Route::patch('users/{id}', [AdministrationController::class, 'user'])->middleware(AuditMutation::class.':user.update,user');

        Route::get('{resource}/template', [ImportController::class, 'template'])->whereIn('resource', array_keys(ImportController::COLUMNS));
        Route::post('{resource}/import', [ImportController::class, 'import'])->whereIn('resource', array_keys(ImportController::COLUMNS))->middleware('throttle:5,1,imports:')->middleware(AuditMutation::class.':records.import');
        Route::post('products/{id}/image', [DirectoryController::class, 'uploadProductImage'])
            ->middleware(AuditMutation::class.':product.image.upload,product');
        Route::delete('products/{id}/image', [DirectoryController::class, 'deleteProductImage'])
            ->middleware(AuditMutation::class.':product.image.delete,product');

        Route::get('inventory', [InventoryController::class, 'index']);
        Route::get('inventory/movements', [InventoryController::class, 'movements']);
        Route::get('inventory/{branch}/{product}', [InventoryController::class, 'show']);
        Route::put('inventory/{branch}/{product}', [InventoryController::class, 'configure'])->middleware(AuditMutation::class.':inventory.configure,product');
        Route::post('inventory/adjustments', [InventoryController::class, 'adjust'])->middleware(AuditMutation::class.':inventory.adjust,product');
        Route::post('inventory/transfers', [InventoryController::class, 'transfer'])->middleware(AuditMutation::class.':inventory.transfer,product');

        Route::get('registers', [RegisterController::class, 'index']);
        Route::post('registers', [RegisterController::class, 'create'])->middleware(AuditMutation::class.':register.create,register');
        Route::patch('registers/{register}', [RegisterController::class, 'update'])->middleware(AuditMutation::class.':register.update,register');
        Route::post('registers/{register}/shifts', [RegisterController::class, 'open'])->middleware(AuditMutation::class.':shift.open,register_shift');
        Route::get('shifts/current', [RegisterController::class, 'current']);
        Route::get('shifts/{shift}', [RegisterController::class, 'show']);
        Route::get('shifts/{shift}/report', [RegisterController::class, 'report']);
        Route::post('shifts/{shift}/cash-movements', [RegisterController::class, 'movements'])->middleware(AuditMutation::class.':shift.cash_movement,shift_cash_movement');
        Route::post('shifts/{shift}/close', [RegisterController::class, 'close'])->middleware(AuditMutation::class.':shift.close,register_shift');

        Route::get('purchases/{id?}', [PurchasesController::class, 'index']);
        Route::post('purchases', [PurchasesController::class, 'save'])->middleware(AuditMutation::class.':purchase.create,purchase');
        Route::patch('purchases/{id}', [PurchasesController::class, 'save'])->middleware(AuditMutation::class.':purchase.update,purchase');
        Route::post('purchases/{id}/receive', [PurchasesController::class, 'receive'])->middleware(AuditMutation::class.':purchase.receive,purchase');

        Route::post('sales/payment-intents', [SalePaymentIntentsController::class, 'create'])
            ->middleware('throttle:5,1,pos-mpesa-start:');
        Route::get('sales/payment-intents/{attempt}', [SalePaymentIntentsController::class, 'show']);
        Route::post('sales/payment-intents/{attempt}/reconcile', [SalePaymentIntentsController::class, 'reconcile'])
            ->middleware('throttle:15,1,pos-mpesa-reconcile:');
        Route::post('sales/checkout', [SalesController::class, 'checkout'])->middleware(AuditMutation::class.':sale.checkout,sale');
        Route::get('products/lookup', [DirectoryController::class, 'lookup']);
        Route::get('products/search', [DirectoryController::class, 'search']);
        Route::post('products', [DirectoryController::class, 'save'])->middleware(AuditMutation::class.':product.create,product');
        Route::patch('products/{id}', [DirectoryController::class, 'save'])->middleware(AuditMutation::class.':product.update,product');
        Route::put('products/{id}', [DirectoryController::class, 'save'])->middleware(AuditMutation::class.':product.update,product');
        Route::post('sales', [SalesController::class, 'createCart'])->middleware(AuditMutation::class.':sale.cart.create,sale_cart');
        Route::patch('sales/{sale}', [SalesController::class, 'updateCart'])->middleware(AuditMutation::class.':sale.cart.update,sale_cart');
        Route::post('sales/{sale}/discount', [SalesController::class, 'discountCart'])->middleware(AuditMutation::class.':sale.discount,sale_cart');
        Route::post('sales/{sale}/override-price', [SalesController::class, 'overrideCartPrice'])->middleware(AuditMutation::class.':sale.price_override,sale_cart');
        Route::post('sales/{sale}/complete', [SalesController::class, 'completeCart'])->middleware(AuditMutation::class.':sale.complete,sale');
        Route::get('sync/sales/{clientUuid}', [SalesController::class, 'syncStatus']);
        Route::post('sync/sales', [SalesController::class, 'sync'])->middleware(AuditMutation::class.':sale.sync,sale');
        Route::get('sales/{sale}/receipt', [SalesController::class, 'receiptEndpoint']);
        Route::post('sales/{sale}/payments', [PaymentsController::class, 'createForSale'])->middleware(AuditMutation::class.':sale.payment.create,payment');
        Route::post('sales/{sale}/payments/{paymentId}/confirm', [PaymentsController::class, 'confirmForSale'])->middleware(AuditMutation::class.':sale.payment.confirm,payment');
        Route::post('sales/{sale}/payments/{paymentId}/fail', [PaymentsController::class, 'failForSale'])->middleware(AuditMutation::class.':sale.payment.fail,payment');
        Route::post('sales/{sale}/payments/{paymentId}/refund', [PaymentsController::class, 'refundForSale'])->middleware(AuditMutation::class.':sale.payment.refund,payment');
        Route::post('sales/{sale}/refund', [ReturnsController::class, 'fullRefund'])->middleware(AuditMutation::class.':sale.refund,sale_return');
        Route::get('sales/{sale}/returns', [ReturnsController::class, 'index']);
        Route::post('sales/{sale}/returns', [ReturnsController::class, 'create'])->middleware(AuditMutation::class.':sale.return,sale_return');
        Route::get('sales/{id?}', [SalesController::class, 'index']);
        Route::get('receipts/{id?}', [SalesController::class, 'index']);
        Route::get('payments/{id?}', [PaymentsController::class, 'index']);
        Route::post('payments', [PaymentsController::class, 'save'])->middleware(AuditMutation::class.':payment.create,payment');
        Route::get('gift-cards', [GiftCardsController::class, 'index']);
        Route::post('gift-cards', [GiftCardsController::class, 'create'])->middleware(AuditMutation::class.':gift_card.issue,gift_card');
        Route::get('credit-customers', [PaymentsController::class, 'creditCustomers']);
        Route::post('credit-customers/{customer}/repayments', [PaymentsController::class, 'save'])->middleware(AuditMutation::class.':credit.repay,payment');
        Route::middleware('throttle:30,1,analytics:')->group(function (): void {
            Route::get('reports/sales/today', [ReportsController::class, 'today']);
            Route::get('reports/sales', [ReportsController::class, 'sales']);
            Route::get('reports/products/top', [ReportsController::class, 'topProducts']);
            Route::get('reports/shifts/{shift}', [ReportsController::class, 'shift']);
            Route::get('analytics', [ReportsController::class, 'index']);
            Route::get('reports', [ReportsController::class, 'index']);
            Route::get('dashboard', [ReportsController::class, 'index']);
        });

        Route::prefix('billing')->group(function (): void {
            Route::get('plans', [SubscriptionController::class, 'plans']);
            Route::post('plans', [SubscriptionController::class, 'savePlan'])
                ->middleware(AuditMutation::class.':subscription.plan.create,subscription_plan');
            Route::patch('plans/{id}', [SubscriptionController::class, 'savePlan'])
                ->middleware(AuditMutation::class.':subscription.plan.update,subscription_plan');
            Route::get('subscription', [SubscriptionController::class, 'status']);
            Route::get('invoices/{id?}', [SubscriptionController::class, 'invoices']);
            Route::post('invoices', [SubscriptionController::class, 'invoice'])
                ->middleware(AuditMutation::class.':subscription.invoice.create,subscription_invoice');
            Route::post('invoices/{id}/cancel', [SubscriptionController::class, 'cancel'])
                ->middleware(AuditMutation::class.':subscription.invoice.cancel,subscription_invoice');
            Route::post('invoices/{invoice}/mpesa', [SubscriptionController::class, 'start'])
                ->middleware('throttle:5,1,mpesa-start:');
            Route::post('payments/{attempt}/reconcile', [SubscriptionController::class, 'reconcile'])
                ->middleware('throttle:15,1,mpesa-reconcile:');
            Route::get('reconciliation', [SubscriptionController::class, 'reconciliation']);
            Route::post('reconciliation/{attempt}/close-review', [SubscriptionController::class, 'closeReview']);
        });

        $directories = ['branches', 'customers', 'products', 'suppliers', 'expenses'];
        Route::get('{resource}/{id?}', [DirectoryController::class, 'index'])->whereIn('resource', $directories);
        Route::post('{resource}', [DirectoryController::class, 'save'])->whereIn('resource', $directories)->middleware(AuditMutation::class.':record.create');
        Route::patch('{resource}/{id}', [DirectoryController::class, 'save'])->whereIn('resource', $directories)->middleware(AuditMutation::class.':record.update');
    });
});
