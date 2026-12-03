<?php

return [
    // This gate is deliberately not exposed as an environment or browser toggle yet.
    'allow_live' => false,
    'allowed_test_machine_ids' => [],
    'supported_regions' => ['sg-sin-2', 'jp-tyo-3'],
    'supported_sizes' => ['g6-standard-4'],
    'supported_images' => ['linode/debian12'],
    // Narrow defaults; the credential's live catalog and regional availability still have to match.
    'providers' => [
        'digitalocean' => ['regions' => ['sgp1'], 'sizes' => ['s-1vcpu-1gb'], 'images' => ['debian-12-x64']],
        'vultr' => ['regions' => ['sgp'], 'sizes' => ['vc2-1c-1gb'], 'images' => ['2136']],
    ],
    'timeout_seconds' => 1200,
    'poll_seconds' => 20,
    // Zero disables only the rolling 24-hour fuse, never concurrency or ownership checks.
    'daily_limit_per_account' => env('MACHINE_PROVISION_DAILY_LIMIT_PER_ACCOUNT', 0),
];
