<?php

use App\Http\Controllers\Factories\ApprovalController;
use App\Http\Controllers\Factories\ConversationController;
use App\Http\Controllers\Factories\CronController;
use App\Http\Controllers\Factories\FactoryController;
use App\Http\Controllers\Factories\FactorySettingsController;
use App\Http\Controllers\Factories\ImageController;
use App\Http\Controllers\Factories\ModelLoadController;
use App\Http\Controllers\Factories\OpenLinkController;
use App\Http\Controllers\Factories\PageController;
use App\Http\Controllers\Factories\SubagentController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::get('open/{code}', OpenLinkController::class)->middleware('throttle:10,1')->name('lsf.open');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('factories', [FactoryController::class, 'index'])->name('lsf.factories.index');

    Route::prefix('factories/{factory:uuid}')->scopeBindings()->group(function () {
        Route::get('/', [FactoryController::class, 'show'])->name('lsf.factories.show');
        Route::post('conversations', [ConversationController::class, 'store'])->name('lsf.factories.conversations.store');
        Route::post('conversations/{conversation}/messages', [ConversationController::class, 'message'])->name('lsf.factories.conversations.message');
        Route::post('conversations/{conversation}/work-items', [ConversationController::class, 'workItem'])->name('lsf.factories.conversations.work-item');
        Route::patch('agent', [FactorySettingsController::class, 'agent'])->name('lsf.factories.agent');
        Route::get('settings', [FactorySettingsController::class, 'bundle'])->name('lsf.factories.settings');
        Route::patch('theme', [FactorySettingsController::class, 'theme'])->name('lsf.factories.theme');
        Route::put('agent/tools', [FactorySettingsController::class, 'tools'])->name('lsf.factories.tools');
        Route::get('model-load', [ModelLoadController::class, 'show'])->name('lsf.factories.model-load');
        Route::post('model-load', [ModelLoadController::class, 'store'])->name('lsf.factories.model-load.store');
        Route::get('models', [FactorySettingsController::class, 'models'])->name('lsf.factories.models');
        Route::get('runtime-status', [FactorySettingsController::class, 'runtimeStatus'])->name('lsf.factories.runtime-status');
        Route::post('approvals/{approval}/decide', [ApprovalController::class, 'decide'])->name('lsf.factories.approvals.decide');
        Route::post('subagents/{subagent_run}/cancel', [SubagentController::class, 'cancel'])->name('lsf.factories.subagents.cancel');
        Route::post('cron', [CronController::class, 'store'])->name('lsf.factories.cron.store');
        Route::patch('cron/{cron_job}', [CronController::class, 'update'])->name('lsf.factories.cron.update');
        Route::delete('cron/{cron_job}', [CronController::class, 'destroy'])->name('lsf.factories.cron.destroy');
        Route::post('cron/{cron_job}/run', [CronController::class, 'run'])->name('lsf.factories.cron.run');
        Route::patch('page-batch/move', [PageController::class, 'moveMany'])->name('lsf.factories.pages.move-many');
        Route::delete('page-batch', [PageController::class, 'destroyMany'])->name('lsf.factories.pages.destroy-many');
        Route::get('images/{image}', [ImageController::class, 'show'])->name('lsf.factories.images.show');
        Route::post('pages', [PageController::class, 'store'])->name('lsf.factories.pages.store');
        Route::patch('pages/{page}', [PageController::class, 'update'])->name('lsf.factories.pages.update');
        Route::patch('pages/{page}/move', [PageController::class, 'move'])->name('lsf.factories.pages.move');
        Route::post('pages/{page}/duplicate', [PageController::class, 'duplicate'])->name('lsf.factories.pages.duplicate');
        Route::delete('pages/{page}', [PageController::class, 'destroy'])->name('lsf.factories.pages.destroy');
        Route::post('pages/{page}/send', [PageController::class, 'send'])->middleware('throttle:20,1')->name('lsf.factories.pages.send');
        Route::post('work-items/clear', [ConversationController::class, 'clear'])->name('lsf.factories.work-items.clear');
        Route::post('work-items/{work_item}/run', [ConversationController::class, 'run'])->name('lsf.factories.work-items.run');
        Route::post('work-items/{work_item}/dismiss', [ConversationController::class, 'dismiss'])->name('lsf.factories.work-items.dismiss');
    });
});

require __DIR__.'/settings.php';
