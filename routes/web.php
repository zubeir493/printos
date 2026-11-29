<?php

use App\Http\Controllers\AccountingExportDownloadController;
use App\Http\Controllers\DielineImpositionDownloadController;
use App\Http\Controllers\JobOrderPrintController;
use App\Http\Controllers\PrivateStorageController;
use App\Http\Controllers\ProformaDownloadController;
use App\Http\Controllers\WebPushSubscriptionController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('{legacyPanel}/{path?}', function (Request $request, string $legacyPanel, ?string $path = null) {
    $query = $request->getQueryString();

    return redirect()->to(url('/'.ltrim($path ?? '', '/')).($query ? '?'.$query : ''));
})->whereIn('legacyPanel', ['design', 'finance', 'hr', 'operations', 'production', 'retail', 'sales', 'typist', 'warehouse'])
    ->where('path', '.*');

Route::get('login-home', function () {
    return redirect()->route('filament.admin.auth.login');
})->middleware('rate.requests:30,1')->name('login');

Route::get('private-storage/{disk}/{path}', [PrivateStorageController::class, 'show'])
    ->where('path', '.*')
    ->middleware(['signed', 'rate.requests:120,1'])
    ->name('private-storage.show');

Route::middleware(['auth', 'rate.requests:30,1'])->group(function (): void {
    Route::get('dieline-impositions/{dielineImposition}/{format}', DielineImpositionDownloadController::class)
        ->whereIn('format', ['pdf', 'svg', 'dxf'])
        ->name('dieline-impositions.download');

    Route::get('accounting-exports/{accountingExport}/download', AccountingExportDownloadController::class)
        ->name('accounting-exports.download');

    Route::get('job-orders/{jobOrder}/print', JobOrderPrintController::class)
        ->name('job-orders.print');

    Route::get('proformas/{proforma}/download', ProformaDownloadController::class)
        ->name('proformas.download');

    Route::post('webpush/subscriptions', [WebPushSubscriptionController::class, 'store'])
        ->name('webpush.subscriptions.store');

    Route::delete('webpush/subscriptions', [WebPushSubscriptionController::class, 'destroy'])
        ->name('webpush.subscriptions.destroy');
});
