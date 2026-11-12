<?php

use App\Http\Controllers\BrandingImageController;
use Illuminate\Support\Facades\Route;

// Branding images: no session or cookies, the random file name is the whole credential.
Route::get('/branding/{file}', BrandingImageController::class)
    ->where('file', '[A-Za-z0-9]{40}\.(png|jpg)')
    ->middleware('throttle:120,1,branding-images')
    ->name('branding.image');
