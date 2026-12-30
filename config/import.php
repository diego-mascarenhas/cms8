<?php

return [

    /*
    |--------------------------------------------------------------------------
    | External importer
    |--------------------------------------------------------------------------
    |
    | Dedicated source_provider for companies, invoices, and contacts written by the
    | HTTPS importer. Team comes from the import credential or team token.
    | Import credentials carry their own source_provider. Team tokens use this default.
    |
    */

    'source_provider' => 'idoneo_import',

    'batch_size' => 100,

    'rate_limit_per_minute' => 120,

    'max_amount' => 99999999.99,

];
