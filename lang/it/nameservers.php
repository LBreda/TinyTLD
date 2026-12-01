<?php

return [
    'singular' => 'Nameserver',
    'plural' => 'Nameserver',
    'new' => 'Nuovo nameserver',
    'search' => 'Cerca nameserver...',
    'empty' => 'Nessun nameserver trovato.',
    'saved' => 'Nameserver salvato.',
    'delete_confirm' => 'Eliminare questo nameserver?',
    'still_delegated' => 'Il nameserver è ancora delegato da alcuni domini.',
    'fields' => [
        'host' => 'Host',
        'host_name' => 'Nome host',
        'addresses' => 'Indirizzi',
        'ip_addresses' => 'Indirizzi IP',
        'ip_addresses_help' => 'Indirizzi glue IPv4/IPv6, uno per riga. Necessari solo per gli host interni a un TLD gestito da questo registro.',
    ],

    'errors' => [
        'invalid_host_name' => 'Nome host non valido.',
        'invalid_ip' => 'Indirizzo IP non valido: :ip',
        'already_exists' => 'Questo nameserver esiste già.',
    ],
];