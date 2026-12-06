<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\OutletController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;


// PUBLIC ROUTES
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);

// Route::middleware([
//     'auth:sanctum',
//     CheckRole::class . ':admin_pusat',
// ])->group(function () {
//     Route::apiResource('outlets', OutletController::class);
// });

Route::middleware(['auth:sanctum', 'role:admin_pusat'])
    ->apiResource('outlets', OutletController::class);

Route::middleware(['auth:sanctum', 'role:admin_pusat'])
    ->apiResource('accounts', AccountController::class);

Route::post(
    '/midtrans/notification',
    [TransactionController::class, 'notification']
);

// PROTECTED ROUTES
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/roles', [RoleController::class, 'index']);

    Route::get('/dashboard/summary', [DashboardController::class, 'summary']);

    Route::post('/vouchers/validate', [VoucherController::class, 'validateVoucher']);

    // Authentication
    Route::get('/user', [AuthController::class, 'profile']);
    Route::get('/profile', [AuthController::class, 'profile']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Produk: semua role boleh membaca
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show']);

    // Kategori: semua role boleh membaca
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{category}', [CategoryController::class, 'show']);

    // TRANSAKSI
    Route::get('/transactions', [TransactionController::class, 'index']);
    Route::post('/transactions', [TransactionController::class, 'store']);
    Route::get('/transactions/{id}', [TransactionController::class, 'show']);
    Route::delete('/transactions/{id}', [TransactionController::class, 'destroy']);

    // Admin pusat dan admin outlet
    Route::middleware('role:admin_pusat,admin_outlet')->group(function () {

        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        Route::patch('/products/{product}', [ProductController::class, 'update']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{category}', [CategoryController::class, 'update']);
        Route::patch('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        Route::apiResource('vouchers', VoucherController::class);
    });
});
