<?php

use App\Http\Controllers\Api\LegacyApiController;
use App\Http\Controllers\Api\LegacyApiExtraController;
use App\Http\Controllers\Api\LegacyApiWriteController;
use App\Http\Controllers\Api\Rest\V1\DepositController as RestDepositController;
use App\Http\Controllers\Api\Rest\V1\OrderController as RestOrderController;
use App\Http\Controllers\Api\Rest\V1\ProfileController as RestProfileController;
use App\Http\Controllers\Api\Rest\V1\ServiceController as RestServiceController;
use App\Http\Middleware\ApiKeyAuth;
use Illuminate\Support\Facades\Route;

// Kontrak API publik legacy CI (dibekukan): POST secret_key (terenkripsi) + api_key.
// Route match GET+POST agar controller tetap membalas 'Permintaan salah' untuk non-POST seperti CI lama.
Route::match(['get', 'post'], '/profile', [LegacyApiController::class, 'profile'])->name('legacy.profile');
Route::match(['get', 'post'], '/services', [LegacyApiController::class, 'services'])->name('legacy.services');
Route::match(['get', 'post'], '/status', [LegacyApiController::class, 'status'])->name('legacy.status');
Route::match(['get', 'post'], '/order', [LegacyApiWriteController::class, 'order'])->name('legacy.order');
Route::match(['get', 'post'], '/cancel', [LegacyApiWriteController::class, 'cancel'])->name('legacy.cancel');
Route::match(['get', 'post'], '/refill', [LegacyApiWriteController::class, 'refill'])->name('legacy.refill');
Route::match(['get', 'post'], '/status_refill', [LegacyApiWriteController::class, 'status_refill'])->name('legacy.status_refill');
Route::match(['get', 'post'], '/deposit', [LegacyApiWriteController::class, 'deposit'])->name('legacy.deposit');
Route::match(['get', 'post'], '/deposit_methods', [LegacyApiWriteController::class, 'deposit_methods'])->name('legacy.deposit_methods');
Route::match(['get', 'post'], '/deposit_status', [LegacyApiWriteController::class, 'deposit_status'])->name('legacy.deposit_status');

// API v2 (CI Api::v2) — POST key+action, kontrak dibekukan.
Route::post('/v2', [LegacyApiExtraController::class, 'v2'])->name('legacy.v2');

/*
|--------------------------------------------------------------------------
| REST API v1 (resource, pelengkap — kontrak legacy di atas tidak berubah)
|--------------------------------------------------------------------------
| Auth: Authorization: Bearer {api_key} atau X-Api-Key: {api_key}
| (user.api_key + status=1). Envelope sukses {"data":...} (+meta di list).
*/
Route::prefix('v1')->middleware(ApiKeyAuth::class)->group(function () {
    Route::get('/profile', [RestProfileController::class, 'show'])->name('v1.profile');
    Route::get('/services', [RestServiceController::class, 'index'])->name('v1.services.index');
    Route::get('/services/{id}', [RestServiceController::class, 'show'])->whereNumber('id')->name('v1.services.show');
    Route::get('/orders', [RestOrderController::class, 'index'])->name('v1.orders.index');
    Route::post('/orders', [RestOrderController::class, 'store'])->name('v1.orders.store');
    Route::get('/orders/{id}', [RestOrderController::class, 'show'])->whereNumber('id')->name('v1.orders.show');
    Route::post('/orders/{id}/cancel', [RestOrderController::class, 'cancel'])->whereNumber('id')->name('v1.orders.cancel');
    Route::post('/orders/{id}/refill', [RestOrderController::class, 'refill'])->whereNumber('id')->name('v1.orders.refill');
    Route::get('/deposits', [RestDepositController::class, 'index'])->name('v1.deposits.index');
    Route::post('/deposits', [RestDepositController::class, 'store'])->name('v1.deposits.store');
    Route::get('/deposits/{id}', [RestDepositController::class, 'show'])->whereNumber('id')->name('v1.deposits.show');
});
