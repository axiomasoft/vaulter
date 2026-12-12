<?php

declare(strict_types=1);

namespace App\Office;

use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Vaulter\Events\Outbox\OutboxConsumer;
use Vaulter\Modules\PluginModuleSpec;
use Vaulter\Modules\WithModuleRuntime;

final class OfficeProjectionModule implements ExtensionPlugin, WithModuleRuntime, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'vaulter.office-projections', version: '1.0.0', requires: ['vaulter.drive']);
    }

    public function register(PluginRegistrar $registrar): void {}

    public function moduleRuntime(): PluginModuleSpec
    {
        return new PluginModuleSpec(plugin: self::class);
    }

    public function definedSlots(): array
    {
        return [];
    }

    public function slotContributions(): array
    {
        return [[
            'slot' => OutboxConsumer::class,
            'implementation' => OfficeProjection::class,
            'id' => 'office.reviews',
        ]];
    }
}
