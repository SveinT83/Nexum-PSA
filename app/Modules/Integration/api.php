<?php

use App\Modules\Integration\Controllers\Api\V1\AgentAccessController;
use App\Modules\Integration\Controllers\Api\V1\AgentAccessRequestController;
use App\Modules\Integration\Controllers\Api\V1\AgentBootstrapOrderController;
use App\Modules\Integration\Controllers\Api\V1\BookStackSyncController;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

$tdpsaLoadingAiTelemetryApiRoutes = true;
require __DIR__.'/routes.php';
unset($tdpsaLoadingAiTelemetryApiRoutes);

Route::prefix('agent-access')->name('agent-access.')->middleware('throttle:120,1')->group(function (): void {
    Route::get('catalogue', [AgentAccessController::class, 'catalogue'])->name('catalogue');
    Route::get('packages', [AgentAccessRequestController::class, 'packages'])->name('packages');
    Route::post('bootstrap-orders', [AgentBootstrapOrderController::class, 'store'])->name('bootstrap-orders.store');
    Route::get('bootstrap-orders/{id}', [AgentBootstrapOrderController::class, 'show'])->whereUuid('id')->name('bootstrap-orders.show');
    Route::post('bootstrap-orders/{id}/{decision}', [AgentBootstrapOrderController::class, 'decide'])
        ->whereUuid('id')->whereIn('decision', ['approve', 'reject'])->name('bootstrap-orders.decide');
    Route::post('requests', [AgentAccessRequestController::class, 'store'])->name('requests.store');
    Route::post('organization-requests', [AgentAccessRequestController::class, 'storeOrganization'])->name('organization-requests.store');
    Route::get('requests/{id}', [AgentAccessRequestController::class, 'show'])->whereUuid('id')->name('requests.show');
    Route::post('requests/{id}/{action}', [AgentAccessRequestController::class, 'transition'])
        ->whereUuid('id')->whereIn('action', ['approve', 'apply'])->name('requests.transition');
    Route::post('tools/{tool}', [AgentAccessController::class, 'execute'])
        ->where('tool', '[A-Za-z0-9_.-]+')->name('execute');
});

Route::get('integrations/book-stack/status', [BookStackSyncController::class, 'status'])
    ->name('integrations.book-stack.status')
    ->middleware(CheckAbilities::class.':integration.bookstack.read');

Route::post('integrations/book-stack/test', [BookStackSyncController::class, 'test'])
    ->name('integrations.book-stack.test')
    ->middleware(CheckAbilities::class.':integration.bookstack.run');

Route::post('integrations/book-stack/pull', [BookStackSyncController::class, 'pull'])
    ->name('integrations.book-stack.pull')
    ->middleware(CheckAbilities::class.':integration.bookstack.run');

Route::post('integrations/book-stack/push', [BookStackSyncController::class, 'push'])
    ->name('integrations.book-stack.push')
    ->middleware(CheckAbilities::class.':integration.bookstack.run');
