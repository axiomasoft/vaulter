<?php

declare(strict_types=1);

use Vaulter\Sync\Tests\TestCase;

uses(TestCase::class)->in(
    __DIR__.'/CommandLedgerTest.php',
    __DIR__.'/HttpScopeTest.php',
    __DIR__.'/MergeProtocolTest.php',
    __DIR__.'/MergeRaceTest.php',
);
