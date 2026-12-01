<?php

return [
    'singular' => 'Dominio',
    'plural' => 'Domini',
    'new' => 'Nuovo dominio',
    'edit' => 'Modifica :name',
    'search' => 'Cerca domini...',
    'empty' => 'Nessun dominio trovato.',
    'none' => 'Nessun dominio.',
    'saved' => 'Dominio salvato.',
    'deleted' => 'Dominio eliminato.',
    'delete_confirm' => 'Eliminare questo dominio?',
    'managed_by_registry' => 'Nessuno (gestito dal registro)',
    'fields' => [
        'label_help' => 'Le etichette Unicode vengono convertite automaticamente in Punycode.',
        'registrant' => 'Intestatario',
        'admin_contacts' => 'Contatti amministrativi',
        'tech_contacts' => 'Contatti tecnici',
        'billing_contacts' => 'Contatti per la fatturazione',
        'contact_search' => 'Cerca per identificativo o nome...',
        'registered' => 'Registrato',
        'expires' => 'Scadenza',
        'auth_code' => 'Codice di autorizzazione',
        'statuses' => 'Stati',
        'nameservers_help' => 'Un nome host per riga. Gli host sconosciuti vengono creati.',
        'ds_records' => 'Record DS',
        'ds_records_help' => 'Uno per riga: key tag, algoritmo, tipo di digest, digest.',
    ],

    'roles' => [
        'admin' => 'Amministrativo',
        'tech' => 'Tecnico',
        'billing' => 'Fatturazione',
    ],

    'show' => [
        'registration' => 'Registrazione',
        'last_update' => 'Ultimo aggiornamento',
        'dnssec' => 'DNSSEC',
        'unsigned' => 'Delega non firmata.',
        'no_nameservers' => 'Nessun nameserver.',
    ],

    'errors' => [
        'invalid_label' => 'Etichetta del dominio non valida.',
        'already_registered' => 'Questo dominio è già registrato.',
        'unknown_contacts' => 'Contatti sconosciuti: :handles',
        'invalid_ds_record' => 'Record DS non valido: :line',
    ],
];