<?php

use App\Http\Controllers\HostedInvoiceController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Hosted invoices (M4): the unguessable token is the credential.
Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/i/{token}', [HostedInvoiceController::class, 'show']);
    Route::get('/i/{token}/pdf', [HostedInvoiceController::class, 'pdf']);
    Route::post('/i/{token}/pay', [HostedInvoiceController::class, 'pay']);
    Route::get('/cn/{token}/pdf', [HostedInvoiceController::class, 'creditNotePdf']);
});
