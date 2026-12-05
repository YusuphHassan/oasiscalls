<?php

use App\Http\Controllers\Api\V1\CloudSyncController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/agent/pair', [CloudSyncController::class, 'pair']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/calls/batch-sync', [CloudSyncController::class, 'batchSync']);
        Route::get('/leads/assigned', [CloudSyncController::class, 'assignedLeads']);
    });
});
