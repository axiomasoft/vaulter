<?php

declare(strict_types=1);

namespace Vaulter\Sync\Tests;

use Vaulter\Tests\TestCase as CoreTestCase;
use Vaulter\Sync\SyncServiceProvider;

abstract class TestCase extends CoreTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            ...parent::getPackageProviders($app),
            SyncServiceProvider::class,
        ];
    }
}
