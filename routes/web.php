<?php

use App\Http\Controllers\Factories\ActivityController;
use App\Http\Controllers\Factories\ApprovalController;
use App\Http\Controllers\Factories\BlueprintController;
use App\Http\Controllers\Factories\ChangeSetController;
use App\Http\Controllers\Factories\ConversationController;
use App\Http\Controllers\Factories\CronController;
use App\Http\Controllers\Factories\DecisionController;
use App\Http\Controllers\Factories\FactoryController;
use App\Http\Controllers\Factories\FactorySettingsController;
use App\Http\Controllers\Factories\ImageController;
use App\Http\Controllers\Factories\ModelLoadController;
use App\Http\Controllers\Factories\OpenLinkController;
use App\Http\Controllers\Factories\PageController;
use App\Http\Controllers\Factories\ProjectCommandsController;
use App\Http\Controllers\Factories\RoomController;
use App\Http\Controllers\Factories\SubagentController;
use App\Http\Controllers\Factories\TeamController;
use App\Http\Controllers\Factories\WorkItemSpecController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::get('open/{code}', OpenLinkController::class)->middleware('throttle:10,1')->name('factory.open');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('factories', [FactoryController::class, 'index'])->name('factory.index');
    Route::post('projects/{project}/factories', [FactoryController::class, 'store'])->whereNumber('project')->name('factory.store');
    Route::delete('factories/{factory:uuid}', [FactoryController::class, 'destroy'])->name('factory.destroy');

    Route::prefix('factories/{factory:uuid}')->scopeBindings()->group(function () {
        Route::get('/', [FactoryController::class, 'show'])->name('factory.show');
        Route::post('conversations', [ConversationController::class, 'store'])->name('factory.conversations.store');
        Route::post('conversations/{conversation}/messages', [ConversationController::class, 'message'])->name('factory.conversations.message');
        Route::post('conversations/{conversation}/compact', [ConversationController::class, 'compact'])->name('factory.conversations.compact');
        Route::post('preferences', [FactorySettingsController::class, 'preferenceStore'])->name('factory.preferences.store');
        Route::patch('preferences/{preference}', [FactorySettingsController::class, 'preferenceUpdate'])->whereNumber('preference')->name('factory.preferences.update');
        Route::delete('preferences/{preference}', [FactorySettingsController::class, 'preferenceDestroy'])->whereNumber('preference')->name('factory.preferences.destroy');
        Route::post('conversations/{conversation}/stop', [ConversationController::class, 'stop'])->name('factory.conversations.stop');
        Route::post('conversations/{conversation}/work-items', [ConversationController::class, 'workItem'])->name('factory.conversations.work-item');
        Route::post('team', [TeamController::class, 'store'])->name('factory.team.store');
        Route::post('rooms', [RoomController::class, 'store'])->middleware('throttle:30,1')->name('factory.rooms.store');
        Route::post('rooms/{room}/messages', [RoomController::class, 'message'])->middleware('throttle:30,1')->name('factory.rooms.message');
        Route::post('rooms/{room}/members', [RoomController::class, 'invite'])->name('factory.rooms.invite');
        Route::delete('rooms/{room}/members/{handle}', [RoomController::class, 'dismiss'])->name('factory.rooms.dismiss');
        Route::patch('rooms/{room}', [RoomController::class, 'update'])->name('factory.rooms.update');
        Route::patch('collaboration', [RoomController::class, 'collaboration'])->name('factory.collaboration');
        Route::patch('conversation-prompt', [RoomController::class, 'prompt'])->name('factory.conversation-prompt');
        Route::delete('team/{agent:handle}', [TeamController::class, 'destroy'])->name('factory.team.destroy');
        Route::delete('conversations/{conversation}', [ConversationController::class, 'destroy'])->name('factory.conversations.destroy');
        Route::delete('work-items/{work_item}', [ConversationController::class, 'destroyWorkItem'])->name('factory.work-items.destroy');
        Route::patch('agent', [FactorySettingsController::class, 'agent'])->name('factory.agent');
        Route::get('settings', [FactorySettingsController::class, 'bundle'])->name('factory.settings');
        Route::patch('theme', [FactorySettingsController::class, 'theme'])->name('factory.theme');
        Route::put('agent/tools', [FactorySettingsController::class, 'tools'])->name('factory.tools');
        Route::get('model-load', [ModelLoadController::class, 'show'])->name('factory.model-load');
        Route::post('model-load', [ModelLoadController::class, 'store'])->name('factory.model-load.store');
        Route::get('models', [FactorySettingsController::class, 'models'])->name('factory.models');
        Route::get('runtime-status', [FactorySettingsController::class, 'runtimeStatus'])->name('factory.runtime-status');
        Route::post('approvals/{approval}/decide', [ApprovalController::class, 'decide'])->name('factory.approvals.decide');
        Route::patch('commands', [ProjectCommandsController::class, 'update'])->name('factory.commands');
        Route::post('blueprints/{key}/{version}/activate', [BlueprintController::class, 'activate'])->whereNumber('version')->name('factory.blueprints.activate');
        Route::post('blueprints/{key}/{version}/retire', [BlueprintController::class, 'retire'])->whereNumber('version')->name('factory.blueprints.retire');
        Route::post('meta/factories/{target}/upgrade', [BlueprintController::class, 'upgrade'])->name('factory.meta.upgrade');
        Route::post('decisions/{decision}/answer', [DecisionController::class, 'answer'])->whereNumber('decision')->name('factory.decisions.answer');
        Route::post('activity/{event}/undo', [ActivityController::class, 'undo'])->whereNumber('event')->name('factory.activity.undo');
        Route::post('activity/keep', [ActivityController::class, 'keep'])->name('factory.activity.keep');
        Route::post('decisions/{decision}/dismiss', [DecisionController::class, 'dismiss'])->whereNumber('decision')->name('factory.decisions.dismiss');
        Route::post('subagents/{subagent_run}/cancel', [SubagentController::class, 'cancel'])->name('factory.subagents.cancel');
        Route::post('cron', [CronController::class, 'store'])->name('factory.cron.store');
        Route::patch('cron/{cron_job}', [CronController::class, 'update'])->name('factory.cron.update');
        Route::delete('cron/{cron_job}', [CronController::class, 'destroy'])->name('factory.cron.destroy');
        Route::post('cron/{cron_job}/run', [CronController::class, 'run'])->name('factory.cron.run');
        Route::put('cron/{cron_job}/template', [CronController::class, 'template'])->name('factory.cron.template');
        Route::patch('page-batch/move', [PageController::class, 'moveMany'])->name('factory.pages.move-many');
        Route::delete('page-batch', [PageController::class, 'destroyMany'])->name('factory.pages.destroy-many');
        Route::get('images/{image}', [ImageController::class, 'show'])->name('factory.images.show');
        Route::post('pages', [PageController::class, 'store'])->name('factory.pages.store');
        Route::patch('pages/{page}', [PageController::class, 'update'])->name('factory.pages.update');
        Route::patch('pages/{page}/move', [PageController::class, 'move'])->name('factory.pages.move');
        Route::post('pages/{page}/duplicate', [PageController::class, 'duplicate'])->name('factory.pages.duplicate');
        Route::delete('pages/{page}', [PageController::class, 'destroy'])->name('factory.pages.destroy');
        Route::post('pages/{page}/send', [PageController::class, 'send'])->middleware('throttle:20,1')->name('factory.pages.send');
        Route::post('work-items/clear', [ConversationController::class, 'clear'])->name('factory.work-items.clear');
        Route::post('work-items/{work_item}/run', [ConversationController::class, 'run'])->name('factory.work-items.run');
        Route::post('work-items/{work_item}/dismiss', [ConversationController::class, 'dismiss'])->name('factory.work-items.dismiss');
        Route::put('work-items/{work_item}/spec', [WorkItemSpecController::class, 'update'])->name('factory.work-items.spec');
        Route::post('work-items/{work_item}/spec/approve', [WorkItemSpecController::class, 'approve'])->name('factory.work-items.spec.approve');
        Route::post('work-items/{work_item}/spec/reopen', [WorkItemSpecController::class, 'reopen'])->name('factory.work-items.spec.reopen');
        Route::post('work-items/{work_item}/spec/send-back', [WorkItemSpecController::class, 'sendBack'])->name('factory.work-items.spec.send-back');
        Route::post('work-items/{work_item}/change-set/decide', [ChangeSetController::class, 'decide'])->name('factory.work-items.change-set.decide');
        Route::post('work-items/{work_item}/change-set/retry', [ChangeSetController::class, 'retry'])->name('factory.work-items.change-set.retry');
    });
});

require __DIR__.'/settings.php';
