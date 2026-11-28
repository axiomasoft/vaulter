<?php

declare(strict_types=1);

use Vaulter\Media\Schema\MediaSchema;

it('keeps MariaDB blob keys on utf8mb4_bin and leaves the other drivers alone', function (string $driver, ?string $charset, string $collation): void {
    $method = new ReflectionMethod(MediaSchema::class, 'exactKeyCollation');

    expect($method->invoke(null, $driver))->toBe([$charset, $collation]);
})->with([
    'mysql' => ['mysql', 'utf8mb4', 'utf8mb4_0900_bin'],
    'mariadb' => ['mariadb', 'utf8mb4', 'utf8mb4_bin'],
    'pgsql' => ['pgsql', null, 'C'],
    'sqlite' => ['sqlite', null, 'BINARY'],
]);
