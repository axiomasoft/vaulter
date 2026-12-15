<?php

declare(strict_types=1);

namespace App\Office;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Throwable;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Enums\Access\GrantScope;
use Vaulter\Drive\Exceptions\Access\PermissionDeniedException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Facades\Vaulter;

/**
 * @phpstan-type Material array{status: string, node?: string, template?: string}
 */
final readonly class OfficeProject
{
    public function __construct(
        private VaulterDatabase $database,
        private string $estimateType = 'vaulter/spreadsheet',
    ) {}

    /** Trusted project creation only. Opening a project never restores a revoked root grant. */
    public function register(Model $project, Model $owner): void
    {
        $system = Vaulter::drive($project)->asSystem('Register project owner');
        $this->database->transaction(static function (Connection $connection) use ($system, $owner): void {
            $id = $system->snapshot()->id;
            $connection->table('office_project_materials')->insert([
                ['drive_id' => $id, 'purpose' => 'memo'],
                ['drive_id' => $id, 'purpose' => 'estimate'],
            ]);
            $system->access()->grant($system->root(), new GrantInput(Subject::ofModel($owner), RoleRegistry::OWNER));
        });
    }

    /**
     * Resolve membership, invitations and templates on the host. Call outside an enclosing transaction.
     *
     * @param  array<string, mixed>                      $memo
     * @param  (Closure(): array<string, mixed>)|null    $estimate
     * @return array{memo: Material, estimate: Material}
     */
    public function open(
        Model $project,
        Authorizable $actor,
        string $templateVersion,
        array $memo,
        ?Closure $estimate = null,
        ?Model $reviewer = null,
        bool $createMissing = true,
    ): array {
        $drive = Vaulter::findDrive($project)?->actingAs($actor) ?? throw new LogicException('Project drive missing.');

        return [
            'memo' => $this->material($drive, 'memo', $templateVersion, $createMissing, static fn (): array => $memo, $reviewer),
            'estimate' => $this->material($drive, 'estimate', $templateVersion, $createMissing, $estimate),
        ];
    }

    /**
     * @param  (Closure(): array<string, mixed>)|null $content
     * @return Material
     */
    private function material(DriveHandle $drive, string $purpose, string $version, bool $create, ?Closure $content, ?Model $reviewer = null): array
    {
        try {
            return $this->database->transaction(function (Connection $connection) use ($drive, $purpose, $version, $create, $content, $reviewer): array {
                $binding = $connection->table('office_project_materials')->where([
                    'drive_id' => $drive->snapshot()->id,
                    'purpose' => $purpose,
                ]);
                $row = (clone $binding)->lockForUpdate()->first();
                if ($row === null) {
                    throw new LogicException('Register the project before opening it.');
                }

                if ($row->node_id !== null || $row->template_version !== null) {
                    if (!is_string($row->node_id) || !is_string($row->template_version)) {
                        throw new LogicException('Incomplete project binding.');
                    }
                    $node = $drive->nodes()->find($row->node_id);

                    return ['status' => 'ready', 'node' => $node->id, 'template' => $row->template_version];
                }

                if (!$create) {
                    return ['status' => 'pending'];
                }

                $isMemo = $purpose === 'memo';
                $type = $isMemo ? 'vaulter/rich-text' : $this->estimateType;
                if ($content === null || (!$isMemo && !Documents::types()->has($type))) {
                    return ['status' => 'optional'];
                }

                // Avoid preparing a workbook after revocation. create() also checks the actor at write time.
                if (!$isMemo && !($drive->nodes()->abilities($drive->root())->flags['create'] ?? false)) {
                    return ['status' => 'unavailable'];
                }
                if (trim($version) === '' || strlen($version) > 64) {
                    throw new LogicException('Expected a template version of 1–64 bytes.');
                }

                $node = Documents::in($drive)->create($isMemo ? 'Project memo' : 'Estimate', $type, $content());
                if ($reviewer !== null) {
                    $drive->access()->grant($node, new GrantInput(Subject::ofModel($reviewer), RoleRegistry::REVIEWER, GrantScope::Item));
                }
                if ($binding->update(['node_id' => $node->id, 'template_version' => $version]) !== 1) {
                    throw new LogicException('Could not link the project material.');
                }

                return ['status' => 'ready', 'node' => $node->id, 'template' => $version];
            });
        } catch (NodeNotFoundException|PermissionDeniedException) {
            return ['status' => 'unavailable'];
        } catch (Throwable $failure) {
            report($failure);

            return ['status' => 'failed'];
        }
    }
}
