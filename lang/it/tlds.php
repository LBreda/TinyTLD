<?php

return [
    'singular' => 'TLD',
    'plural' => 'TLD',
    'new' => 'Nuovo TLD',
    'empty' => 'Nessun TLD configurato.',
    'saved' => 'TLD salvato.',
    'fields' => [
        'name_help' => 'Senza il punto iniziale.',
        'nameservers' => 'Nameserver autorevoli',
        'nameservers_help' => 'Un nome host per riga.',
        'default_ttl' => 'TTL predefinito',
        'soa_mname' => 'Nameserver primario SOA',
        'soa_rname' => 'Casella email del responsabile SOA',
        'soa_serial' => 'Numero seriale SOA',
        'refresh' => 'Intervallo di aggiornamento',
        'retry' => 'Intervallo di tentativo',
        'expire' => 'Scadenza',
        'negative_ttl' => 'TTL negativo',
    ],

    'zone_file' => 'File di zona',
    'errors' => [
        'invalid' => 'TLD non valido.',
        'already_exists' => 'Questo TLD esiste già.',
    ],
];