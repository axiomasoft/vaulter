<?php

declare(strict_types=1);

use Vaulter\Contracts\Modules\PluginActivationResolver;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Modules\VaulterPluginActivationGate;

it('consults PluginActivationResolver per tenant and falls back to kernel defaults when returning null', function (): void {
    $app = app();
    $resolver = new class implements PluginActivationResolver
    {
        /** @var array<string, bool> */
        public array $overrides = [
            'tenant-a:vaulter.drive' => false,
            'tenant-b:vaulter.drive' => true,
        ];

        public function isEnabled(string $pluginId, int|string|null $tenantId): ?bool
        {
            if ($tenantId === null) {
                return null;
            }

            return $this->overrides[(string) $tenantId.':'.$pluginId] ?? null;
        }
    };

    $app->instance(PluginActivationResolver::class, $resolver);
    $gate = new VaulterPluginActivationGate($app);

    expect($gate->isEnabled('vaulter.drive', 'tenant-a'))->toBeFalse()
        ->and($gate->isEnabled('vaulter.drive', 'tenant-b'))->toBeTrue()
        ->and($gate->isEnabled('vaulter.drive', 'tenant-c'))->toBeTrue();

    // Also respects runtime TenantResolver when $tenantId is omitted.
    config()->set('vaulter.tenancy.enabled', true);
    $app->instance(TenantResolver::class, new class implements TenantResolver
    {
        public string $current = 'tenant-a';

        public function current(): int|string|null
        {
            return $this->current;
        }
    });

    expect($gate->isEnabled('vaulter.drive'))->toBeFalse();
});
