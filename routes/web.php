<?php

use App\Http\Controllers\Factories\ConversationController;
use App\Http\Controllers\Factories\FactoryController;
use App\Http\Controllers\Factories\OpenLinkController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::get('open/{code}', OpenLinkController::class)->middleware('throttle:10,1')->name('lsf.open');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');

    Route::get('factories', [FactoryController::class, 'index'])->name('lsf.factories.index');

    Route::prefix('factories/{factory:uuid}')->scopeBindings()->group(function () {
        Route::get('/', [FactoryController::class, 'show'])->name('lsf.factories.show');
        Route::post('conversations', [ConversationController::class, 'store'])->name('lsf.factories.conversations.store');
        Route::post('conversations/{conversation}/messages', [ConversationController::class, 'message'])->name('lsf.factories.conversations.message');
        Route::post('conversations/{conversation}/work-items', [ConversationController::class, 'workItem'])->name('lsf.factories.conversations.work-item');
        Route::post('work-items/{work_item}/run', [ConversationController::class, 'run'])->name('lsf.factories.work-items.run');
    });
});

require __DIR__.'/settings.php';
