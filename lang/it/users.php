<?php

return [
    'singular' => 'Utente',
    'plural' => 'Utenti',
    'new' => 'Nuovo utente',
    'search' => 'Cerca utenti...',
    'saved' => 'Utente salvato.',
    'delete_confirm' => 'Vuoi eliminare questo utente?',
    'fields' => [
        'role' => 'Ruolo',
        'password_help' => 'Lascia vuoto per mantenere la password attuale.',
        'registry_administrator' => 'Amministratore del registro',
        'operators_help' => 'Gli operatori vedono solo i domini e i contatti del proprio registrar.',
    ],

    'roles' => [
        'admin' => 'Amministratore del registro',
        'operator' => 'Operatore del registrar',
        'none' => 'Nessun accesso',
    ],

    'send_reset_link' => 'Invia link di reimpostazione',
    'reset_link_sent' => 'Link di reimpostazione della password inviato.',
    'errors' => [
        'cannot_delete_self' => 'Non puoi eliminare il tuo utente.',
        'cannot_remove_own_admin' => 'Non puoi rimuovere i tuoi diritti di amministratore.',
    ],
];