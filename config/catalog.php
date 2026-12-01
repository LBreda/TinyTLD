<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Catalog zone import
    |--------------------------------------------------------------------------
    |
    | Settings for the periodic import of member zones from catalog zones
    | (RFC 9432) via AXFR. Catalogs themselves are managed with the
    | `tinytld:catalog:*` commands.
    |
    */

    // Connect/read timeout, in seconds, for each zone transfer.
    'timeout' => (float) env('CATALOG_TRANSFER_TIMEOUT', 10),

];
