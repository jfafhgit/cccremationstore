<?php

use App\Http\Controllers\Admin\StripeConnectController;
use App\Http\Middleware\ValidateWorkOSSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', ValidateWorkOSSession::class])->group(function (): void {
    // Existing WorkOS post-login destination. Approved admins go straight into
    // the admin area; anyone still waiting on approval is told so.
    Route::get('dashboard', fn () => Auth::guard('web')->user()->isApproved()
        ? redirect('/admin/stores')
        : redirect()->route('pending-approval'))->name('dashboard');

    Route::middleware('can:access-admin')->prefix('admin')->name('admin.')->group(function (): void {
        Route::redirect('/', '/admin/stores');

        Route::livewire('stores', 'pages::admin.stores.index')->name('stores.index');
        Route::livewire('stores/{store}', 'pages::admin.stores.show')->withTrashed()->name('stores.show');
        Route::livewire('stores/{store}/products', 'pages::admin.stores.products')->name('stores.products');
        Route::livewire('stores/{store}/locations', 'pages::admin.stores.locations')->name('stores.locations');
        Route::livewire('stores/{store}/orders', 'pages::admin.stores.orders')->withTrashed()->name('stores.orders');
        Route::livewire('stores/{store}/orders/{order}', 'pages::admin.stores.order-detail')->withTrashed()->name('stores.order-detail');
        Route::livewire('leads', 'pages::admin.leads')->name('leads');

        Route::livewire('users', 'pages::admin.users')->middleware('can:manage-admins')->name('users');

        Route::get('stores/{store}/stripe/{mode}/connect', [StripeConnectController::class, 'connect'])->name('stores.stripe.connect');
        Route::get('stores/{store}/stripe/{mode}/return', [StripeConnectController::class, 'return'])->name('stores.stripe.return');
        Route::get('stores/{store}/stripe/{mode}/refresh', [StripeConnectController::class, 'refresh'])->name('stores.stripe.refresh');
    });
});
