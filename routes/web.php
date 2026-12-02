<?php

use App\Http\Controllers\CronController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');
Route::get('/login', fn () => redirect('/admin/login'))->name('login');

// Meta WhatsApp webhooks (one URL per client, see Clients > Webhook callback URL)
Route::get('/webhooks/whatsapp/{slug}', [WebhookController::class, 'verify']);
Route::post('/webhooks/whatsapp/{slug}', [WebhookController::class, 'handle']);

// Fallback for hosts that only allow cron via URL: wget -q -O - https://domain/cron/YOUR_TOKEN
Route::get('/cron/{token}', CronController::class);

Route::middleware('auth')->group(function () {
    Route::get('/exports/campaigns/{campaign}', [ExportController::class, 'campaign'])->name('exports.campaign');
    Route::get('/downloads/sample-contacts.csv', [ExportController::class, 'sample'])->name('sample.csv');
});
