<?php

use Illuminate\Support\Facades\Route;
use Modules\Operations\Purchasing\Http\Controllers\ProcurementWorkspaceController;
use Modules\Operations\Purchasing\Http\Controllers\PurchaseOrderController;
use Modules\Operations\Purchasing\Http\Controllers\PurchaseRequestController;
use Modules\Operations\Purchasing\Http\Controllers\VendorController;

Route::middleware(['web', 'auth'])
    ->prefix('operations/procurement')
    ->name('operations.procurement.')
    ->group(function (): void {
        Route::get('/', [ProcurementWorkspaceController::class, 'index'])->name('workspace');
    });


// Explicit browser-session transports for the existing workspace mutations.
// The web group establishes CSRF, session governance and permission team;
// active.property verifies the server-bound Property before the existing
// controller policy/service is invoked. The bearer API routes are unchanged.
Route::middleware(['web', 'auth', 'active.property'])
    ->prefix('operations/procurement/actions')
    ->name('operations.procurement.actions.')
    ->group(function (): void {
        Route::post('vendors', [VendorController::class, 'store'])->name('vendors.store');
        Route::put('vendors/{vendor}', [VendorController::class, 'update'])->name('vendors.update');
        Route::post('vendors/{vendor}/approve', [VendorController::class, 'approve'])->name('vendors.approve');

        Route::post('purchase-requests', [PurchaseRequestController::class, 'store'])->name('purchase-requests.store');
        Route::put('purchase-requests/{purchase_request}', [PurchaseRequestController::class, 'update'])->name('purchase-requests.update');
        Route::post('purchase-requests/{purchase_request}/submit', [PurchaseRequestController::class, 'submit'])->name('purchase-requests.submit');
        Route::post('purchase-requests/{purchase_request}/revise', [PurchaseRequestController::class, 'revise'])->name('purchase-requests.revise');
        Route::post('purchase-requests/{purchase_request}/approve', [PurchaseRequestController::class, 'approve'])->name('purchase-requests.approve');
        Route::post('purchase-requests/{purchase_request}/reject', [PurchaseRequestController::class, 'reject'])->name('purchase-requests.reject');
        Route::post('purchase-requests/{purchase_request}/cancel', [PurchaseRequestController::class, 'cancel'])->name('purchase-requests.cancel');

        Route::post('purchase-orders', [PurchaseOrderController::class, 'store'])->name('purchase-orders.store');
        Route::put('purchase-orders/{purchase_order}', [PurchaseOrderController::class, 'update'])->name('purchase-orders.update');
        Route::post('purchase-orders/{purchase_order}/submit', [PurchaseOrderController::class, 'submit'])->name('purchase-orders.submit');
        Route::post('purchase-orders/{purchase_order}/revise', [PurchaseOrderController::class, 'revise'])->name('purchase-orders.revise');
        Route::post('purchase-orders/{purchase_order}/approve', [PurchaseOrderController::class, 'approve'])->name('purchase-orders.approve');
        Route::post('purchase-orders/{purchase_order}/reject', [PurchaseOrderController::class, 'reject'])->name('purchase-orders.reject');
        Route::post('purchase-orders/{purchase_order}/issue', [PurchaseOrderController::class, 'issue'])->name('purchase-orders.issue');
        Route::post('purchase-orders/{purchase_order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-orders.cancel');
    });
