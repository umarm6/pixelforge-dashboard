<?php

use App\Http\Controllers\AdminReportController;
use App\Http\Controllers\CreditPurchaseController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\GenerationEstimateController;
use App\Http\Controllers\GenerationImageController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/generate');

Route::middleware('auth')->group(function () {
    // Breeze redirects here after login/registration.
    Route::redirect('/dashboard', '/generate')->name('dashboard');

    Route::get('/generate', [GenerationController::class, 'create'])->name('generations.create');
    Route::post('/generations/estimate', GenerationEstimateController::class)->name('generations.estimate');
    Route::post('/generations', [GenerationController::class, 'store'])
        ->middleware('throttle:20,1')
        ->name('generations.store');
    Route::get('/history', [GenerationController::class, 'index'])->name('generations.index');
    Route::get('/generations/{generation:uuid}/image', GenerationImageController::class)->name('generations.image');

    Route::post('/credits', CreditPurchaseController::class)->middleware('throttle:10,1')->name('credits.purchase');

    Route::get('/admin/report', AdminReportController::class)->middleware('can:view-admin-report')->name('admin.report');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
