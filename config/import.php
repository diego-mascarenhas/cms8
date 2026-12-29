<?php

return [

    /*
    |--------------------------------------------------------------------------
    | External importer
    |--------------------------------------------------------------------------
    |
    | Dedicated source_provider for invoices and companies written by the
    | HTTPS importer. Team and provider always come from the import credential.
    |
    */

    'source_provider' => 'idoneo_import',

    'batch_size' => 100,

    'rate_limit_per_minute' => 120,

    'max_amount' => 99999999.99,

];
