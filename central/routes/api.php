<?php

use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\HeartbeatController;
use App\Http\Controllers\Api\ResendController;
use App\Http\Controllers\Api\StatusController;
use App\Http\Middleware\VerifyInstallationSignature;
use Illuminate\Support\Facades\Route;

/*
| WHMCS-addon API (ARCHITECTURE.md §8.1), served under /api/v1.
| Every route here MUST sit behind the VerifyInstallationSignature middleware (T-05, ADR-005).
| Routes: POST /api/v1/events (T-09), POST /api/v1/heartbeat, POST /api/v1/documents (ADR-015), GET /api/v1/status, GET /api/v1/stats (T-05).
*/

Route::prefix('v1')->middleware(VerifyInstallationSignature::class)->group(function () {
    Route::post('/events', EventController::class)->name('api.events');
    Route::post('/heartbeat', HeartbeatController::class)->name('api.heartbeat');
    Route::post('/documents', DocumentController::class)->name('api.documents'); // ADR-015 invoice PDFs
    Route::post('/events/resend', ResendController::class)->name('api.events.resend'); // 0.2.12 Send on WhatsApp
    Route::get('/status', [StatusController::class, 'status'])->name('api.status');
    Route::get('/stats', [StatusController::class, 'stats'])->name('api.stats');
});
