<?php

declare(strict_types=1);

namespace Vaulter\Integration\Tests\Authorization;

use AzGuard\AzGuardServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Application;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use RyanChandler\BladeCaptureDirective\BladeCaptureDirectiveServiceProvider;
use Vaulter\AzGuard\Tests\RealAzGuard\Stubs\AzGuardUser;
use Vaulter\AzGuard\Tests\RealAzGuard\Stubs\DocumentsPanel;
use Vaulter\AzGuard\Tests\RealAzGuard\Stubs\WorkspaceModel;
use Vaulter\AzGuard\VaulterAzGuardServiceProvider;
use Vaulter\Drive\VaulterDriveServiceProvider;
use Vaulter\Filament\Tests\Fixtures\TestPanelProvider;
use Vaulter\Filament\VaulterFilamentServiceProvider;
use Vaulter\Media\VaulterMediaServiceProvider;
use Vaulter\Testing\Concerns\RefreshesDatabaseForSchemaVariant;
use Vaulter\Testing\Concerns\UsesSuiteDatabase;
use Vaulter\VaulterServiceProvider;

/**
 * Dual-host Testbench case booting both real AzGuard v1 (panel + DB grants on its
 * dedicated connection so reads stay outside Vaulter OperationRunner transactions)
 * and Filament 5 admin resources in a single application process.
 */
abstract class FilamentAzGuardTestCase extends OrchestraTestCase
{
    use RefreshesDatabaseForSchemaVariant;
    use UsesSuiteDatabase;

    /**
     * Keep AzGuard on a separate SQLite connection so OperationRunner transactions
     * on `testing` never wrap AzGuard authority reads while RefreshDatabase still
     * isolates both connections per test.
     *
     * @var array<int, string>
     */
    protected $connectionsToTransact = ['testing', 'azguard_testing'];

    /**
     * @param  Application              $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class,
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            BladeCaptureDirectiveServiceProvider::class,
            SupportServiceProvider::class,
            ActionsServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            FilamentServiceProvider::class,

            AzGuardServiceProvider::class,
            DocumentsPanel::class,

            VaulterServiceProvider::class,
            VaulterMediaServiceProvider::class,
            VaulterDriveServiceProvider::class,
            VaulterAzGuardServiceProvider::class,
            VaulterFilamentServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $this->pinSuiteConnection($app);
        $this->pinOpenSuite($app);

        $app['config']->set('database.connections.azguard_testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('azguard.storages.default.connection', 'azguard_testing');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('vaulter-drive.access.permission_driver', 'azguard');

        Relation::morphMap([
            'user' => AzGuardUser::class,
            'project' => WorkspaceModel::class,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->migrateSuiteDatabase();
        $this->loadMigrationsFrom([dirname(__DIR__, 3).'/packages/azguard/tests/RealAzGuard/database/migrations']);
    }
}
