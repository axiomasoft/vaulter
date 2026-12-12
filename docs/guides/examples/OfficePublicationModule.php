<?php

declare(strict_types=1);

namespace App\Office;

use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Modules\PluginModuleSpec;
use Vaulter\Modules\WithModuleRuntime;

final class OfficePublicationModule implements ExtensionPlugin, WithModuleRuntime, WithSlots
{
    use ContributesToSlots;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'vaulter.publications', version: '1.0.0', requires: ['vaulter.documents']);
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
            'slot' => RevisionPruneProtection::class,
            'implementation' => OfficePublications::class,
            'id' => 'publications.editions',
            'key' => 'publications.editions',
        ]];
    }
}
