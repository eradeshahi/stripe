<?php

use App\Http\Controllers\Api\V1\AccountController;
use Illuminate\Support\Facades\Route;

Route::get('account', [AccountController::class, 'show'])->middleware('billing.scope:account,read');
