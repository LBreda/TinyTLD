<?php

return [
    'title' => 'Autenticazione a due fattori',
    'manage' => 'Gestisci le impostazioni dell\'autenticazione a due fattori',
    'enable' => 'Attiva la 2FA',
    'disable' => 'Disattiva la 2FA',
    'enabled_description' => 'Durante l\'accesso ti verrà richiesto un PIN sicuro e casuale, disponibile nell\'applicazione compatibile con TOTP sul tuo telefono.',
    'disabled_description' => 'Quando attivi l\'autenticazione a due fattori, durante l\'accesso ti verrà richiesto un PIN sicuro. Puoi ottenere questo PIN da un\'applicazione compatibile con TOTP sul tuo telefono.',
    'required_description' => 'L\'autenticazione a due fattori è obbligatoria quando accedi con una password. Configurala per accedere al tuo account.',
    'passkey_setup_description' => 'In alternativa, registra una passkey da usare come secondo fattore.',
    'otp_code' => 'Codice OTP',
    'setup' => [
        'enable_title' => 'Attiva l\'autenticazione a due fattori',
        'enable_description' => 'Per completare l\'attivazione dell\'autenticazione a due fattori, scansiona il codice QR o inserisci la chiave di configurazione nella tua app di autenticazione.',
        'enabled_title' => 'Autenticazione a due fattori attivata',
        'enabled_description' => 'L\'autenticazione a due fattori è ora attiva. Scansiona il codice QR o inserisci la chiave di configurazione nella tua app di autenticazione.',
        'verify_title' => 'Verifica il codice di autenticazione',
        'verify_description' => 'Inserisci il codice a 6 cifre della tua app di autenticazione.',
        'manual_entry' => 'oppure inserisci il codice manualmente',
    ],

    'challenge' => [
        'authentication_code' => 'Codice di autenticazione',
        'authentication_code_description' => 'Inserisci il codice di autenticazione fornito dalla tua app di autenticazione.',
        'recovery_code' => 'Codice di recupero',
        'recovery_code_description' => 'Conferma l\'accesso al tuo account inserendo uno dei tuoi codici di recupero di emergenza.',
        'or_you_can' => 'oppure puoi',
        'use_recovery_code' => 'accedere usando un codice di recupero',
        'use_authentication_code' => 'accedere usando un codice di autenticazione',
        'use_passkey' => 'Verifica con una passkey',
        'passkey_description' => 'Usa la passkey registrata per completare l\'accesso.',
    ],

    'recovery_codes' => [
        'title' => 'Codici di recupero della 2FA',
        'label' => 'Codici di recupero',
        'description' => 'I codici di recupero ti permettono di riottenere l\'accesso se perdi il dispositivo per la 2FA. Conservali in un gestore di password sicuro.',
        'view' => 'Mostra codici di recupero',
        'hide' => 'Nascondi codici di recupero',
        'regenerate' => 'Rigenera codici',
        'usage' => 'Ogni codice di recupero può essere usato una sola volta per accedere al tuo account e sarà rimosso dopo l\'uso. Se te ne servono altri, fai clic su Rigenera codici qui sopra.',
    ],
];