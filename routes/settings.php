<?php

use App\Http\Middleware\AllowPasskeyOnboarding;
use Illuminate\Support\Facades\Route;
use Laravel\Passkeys\Http\Controllers\PasskeyRegistrationController;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('two-factor-setup', 'pages::auth.two-factor-setup')->name('two-factor.setup');

    Route::middleware(['throttle:passkeys', AllowPasskeyOnboarding::class])->group(function () {
        Route::get('two-factor-setup/passkey/options', [PasskeyRegistrationController::class, 'index'])->name('two-factor.passkey.options');
        Route::post('two-factor-setup/passkey', [PasskeyRegistrationController::class, 'store'])->name('two-factor.passkey.store');
    });

    Route::livewire('settings/appearance', 'pages::settings.appearance')->name('appearance.edit');

    Route::livewire('settings/security', 'pages::settings.security')
        ->middleware([
            'password.confirm',
        ])
        ->name('security.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
