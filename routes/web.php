<?php

use App\Http\Controllers\OidcController;
use App\Http\Controllers\PasskeyTwoFactorController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['guest:'.config('fortify.guard'), 'throttle:30,1'])->group(function () {
    Route::get('oidc/redirect', [OidcController::class, 'redirect'])->name('oidc.redirect');
    Route::get('oidc/callback', [OidcController::class, 'callback'])->name('oidc.callback');
});

Route::middleware(['guest:'.config('fortify.guard'), 'throttle:two-factor'])->group(function () {
    Route::get('two-factor-challenge/passkey/options', [PasskeyTwoFactorController::class, 'options'])->name('passkey.two-factor.options');
    Route::post('two-factor-challenge/passkey/verify', [PasskeyTwoFactorController::class, 'verify'])->name('passkey.two-factor.verify');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
require __DIR__.'/registry.php';
