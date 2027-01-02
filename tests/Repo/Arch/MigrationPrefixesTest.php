<?php

declare(strict_types=1);

it('keeps migration numbers unique across packages and in their ADR-0030 blocks', function (): void {
    $blocks = [
        'core' => '0000',
        'media' => '0001',
        'drive' => '0002',
        'documents' => '0003',
        'webhooks' => '0004',
        'sync' => '0009',
    ];

    $root = dirname(__DIR__, 3).'/';
    $files = glob($root.'packages/*/database/migrations/*.php', GLOB_ERR);
    expect($files)->toBeArray()->not->toBeEmpty();

    $seen = [];
    $errors = [];
    foreach ($files as $file) {
        $path = substr($file, strlen($root));
        $package = basename(dirname($file, 3));
        if (preg_match('/^0001_01_01_(\d{6})_.+\.php$/', basename($file), $matches) !== 1) {
            $errors[] = "Expected 0001_01_01_NNNNNN_description.php in $path";

            continue;
        }

        $number = $matches[1];
        if (isset($seen[$number])) {
            $errors[] = "Duplicate migration number $number in $seen[$number] and $path";
        }
        $seen[$number] = $path;

        if (!isset($blocks[$package])) {
            $errors[] = "Reserve a migration block in ADR-0030 for $package before adding $path";
        } elseif ($number === '000000' || !str_starts_with($number, $blocks[$package])) {
            $errors[] = "$path is outside the ".$blocks[$package].'NN block';
        }
    }

    expect($errors)->toBe([]);
});
