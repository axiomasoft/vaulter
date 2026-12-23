<?php

declare(strict_types=1);

namespace Vaulter\Sync\Tests;

use Vaulter\Sync\SyncServiceProvider;
use Vaulter\Tests\TestCase as CoreTestCase;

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
