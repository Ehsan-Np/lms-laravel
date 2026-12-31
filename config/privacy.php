<?php

return [
    // Case deletion cascades to appeals/action history. Keep disabled until the school
    // owner explicitly signs off the retention outcome for each deployment.
    'manual_case_erasure_enabled' => env('MANUAL_CASE_ERASURE_ENABLED', false),
];
