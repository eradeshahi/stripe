<?php

use App\Http\Controllers\HostedInvoiceController;
use App\Http\Controllers\ReportDownloadController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

// Hosted invoices (M4): the unguessable token is the credential.
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/i/{token}', [HostedInvoiceController::class, 'show']);
    Route::get('/i/{token}/pdf', [HostedInvoiceController::class, 'pdf']);
    Route::post('/i/{token}/pay', [HostedInvoiceController::class, 'pay']);
    Route::get('/cn/{token}', [HostedInvoiceController::class, 'creditNote']);
    Route::get('/cn/{token}/pdf', [HostedInvoiceController::class, 'creditNotePdf']);
});

// Report run CSVs: a signed link (one hour) or an API key of the run's account.
Route::get('/files/report_runs/{reportRun}', ReportDownloadController::class)->middleware('throttle:60,1')->name('reports.download');
