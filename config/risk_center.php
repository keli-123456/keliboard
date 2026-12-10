<?php

return [
    // Cut over only after importing a reviewed snapshot; never fall back on a cache miss.
    'builtin_subscription' => env('RISK_CENTER_BUILTIN_SUBSCRIPTION', false),
];
