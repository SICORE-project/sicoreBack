<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Synchronisation automatique des engagements
    |--------------------------------------------------------------------------
    */

    'enabled' => env(
        'DELEGATION_ENGAGEMENTS_ENABLED',
        false
    ),

    'auto_apply' => env(
        'DELEGATION_ENGAGEMENTS_AUTO_APPLY',
        false
    ),

];