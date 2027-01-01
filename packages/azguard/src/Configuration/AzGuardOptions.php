<?php

declare(strict_types=1);

namespace Vaulter\AzGuard\Configuration;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Arr;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\Config\Laravel\ConfigurationValidator;
use Vaulter\AzGuard\Contracts\AzGuardGuard;
use Vaulter\AzGuard\Contracts\SubjectEnumerator;
use Vaulter\Exceptions\Configuration\InvalidConfigurationException;

#[Api]
final readonly class AzGuardOptions implements OptionsFactory
{
    #[Internal]
    public const string SUBJECT_ENUMERATOR = 'vaulter-drive.access.subject_enumerator';

    /**
     * @param array<array-key, mixed>              $values
     * @param class-string<SubjectEnumerator>|null $enumerator
     */
    private function __construct(private array $values, private ?string $enumerator) {}

    #[Internal]
    public static function fromRepository(Repository $repository): self
    {
        $raw = $repository->get('vaulter-azguard', []);

        return self::compile(is_array($raw) ? $raw : ['__invalid_root' => $raw], 'vaulter-azguard', $repository->get(self::SUBJECT_ENUMERATOR));
    }

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'vaulter-azguard'): self
    {
        return self::compile($config, $path, null);
    }

    /** @param array<array-key, mixed> $config */
    private static function compile(array $config, string $path, mixed $enumerator): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['panel_id', 'guard', 'permissions', 'create_permission', 'subject_enumerator'], $path);
        $validator->failIfAny();
        $key = self::SUBJECT_ENUMERATOR;
        if ($enumerator === null || $enumerator === '') {
            $key = $path.'.subject_enumerator';
            $enumerator = $config['subject_enumerator'] ?? null;
        }
        if ($enumerator === '') {
            $enumerator = null;
        }
        if ($enumerator !== null && (!is_string($enumerator) || !is_subclass_of($enumerator, SubjectEnumerator::class))) {
            throw new InvalidConfigurationException('[Vaulter] '.$key.' must implement '.SubjectEnumerator::class);
        }

        $options = new self($config, $enumerator);
        $options->guard();

        return $options;
    }

    public function panelId(): ?string
    {
        $value = $this->value('vaulter-azguard.panel_id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The explicit guard class the host configured, validated; null when none.
     *
     * @return class-string<AzGuardGuard>|null
     */
    public function guard(): ?string
    {
        $value = $this->value('vaulter-azguard.guard');
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw InvalidConfiguration::forMessage('[Vaulter] Config key "vaulter-azguard.guard" must be a class-string or null.');
        }
        if (!is_a($value, AzGuardGuard::class, true)) {
            throw InvalidConfiguration::forMessage('[Vaulter] vaulter-azguard.guard must implement '.AzGuardGuard::class);
        }

        return $value;
    }

    /** @return class-string<SubjectEnumerator>|null */
    public function subjectEnumerator(): ?string
    {
        return $this->enumerator;
    }

    /** @return array<string, string> */
    public function permissions(): array
    {
        $value = $this->value('vaulter-azguard.permissions', self::DEFAULT_PERMISSIONS);

        if (!is_array($value)) {
            return self::DEFAULT_PERMISSIONS;
        }

        $map = [];

        foreach ($value as $ability => $permission) {
            if (is_string($ability) && is_string($permission) && $permission !== '') {
                $map[$ability] = $permission;
            }
        }

        return $map === [] ? self::DEFAULT_PERMISSIONS : $map;
    }

    public function createPermission(): string
    {
        $value = $this->value('vaulter-azguard.create_permission', 'documents.create');

        return is_string($value) && $value !== '' ? $value : 'documents.create';
    }

    /** @var array<string, string> */
    private const array DEFAULT_PERMISSIONS = [
        'view' => 'documents.view',
        'download' => 'documents.download',
        'comment' => 'documents.comment',
        'edit' => 'documents.update',
        'create' => 'documents.create',
        'move' => 'documents.update',
        'copy' => 'documents.update',
        'trash' => 'documents.delete',
        'delete' => 'documents.delete',
        'restore' => 'documents.delete',
        'share' => 'documents.manage',
        'manage' => 'documents.manage',
    ];

    private function value(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->values, substr($key, strlen('vaulter-azguard.')), $default);
    }
}
