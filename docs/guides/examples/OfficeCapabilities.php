<?php

declare(strict_types=1);

namespace App\Office;

use Vaulter\Documents\Data\Documents\DocumentMetadata;
use Vaulter\Documents\Data\Snapshots\DocumentSnapshot;
use Vaulter\Documents\Types\DocumentTypeRegistry;
use Vaulter\Kernel;

/**
 * Example host policy for Office. Rebuild the deployment inputs at boot and
 * evaluate permissions for the current actor, resource and write mode on every request.
 */
final readonly class OfficeCapabilities
{
    /** @var array<string, array{module?: string, command?: string, type?: string, adapter?: true, mode?: string}> */
    public const array CHECKS = [
        'drive.files' => ['module' => 'drive', 'command' => 'drive.files.upload'],
        'drive.folders.ensure_path' => ['module' => 'drive', 'command' => 'drive.folders.ensure_path'],
        'drive.share_links' => ['module' => 'drive', 'command' => 'drive.shares.create', 'adapter' => true],
        'documents.rich_text' => ['module' => 'documents', 'command' => 'documents.documents.update_content', 'type' => 'vaulter/rich-text', 'mode' => 'snapshot'],
        'documents.revisions.copy' => ['module' => 'documents', 'command' => 'documents.documents.copy_from_revision'],
        'documents.comments' => ['module' => 'documents', 'command' => 'documents.comments.add', 'adapter' => true],

        'collaboration.hub' => ['module' => 'collaboration', 'command' => 'collaboration.hub.protocol', 'adapter' => true],
        'collaboration.durable_drafts' => ['module' => 'collaboration', 'adapter' => true],
        'collaboration.checkpoint_revision_evidence' => ['module' => 'collaboration', 'command' => 'collaboration.hub.protocol', 'adapter' => true],

        'sheets.workbooks' => ['module' => 'sheets', 'type' => 'vaulter/spreadsheet', 'adapter' => true],
        'sheets.tables' => ['module' => 'sheets', 'type' => 'vaulter/spreadsheet', 'adapter' => true],
        'sheets.semantic_references' => ['module' => 'sheets', 'type' => 'vaulter/spreadsheet', 'adapter' => true],
        'sheets.reconcile' => ['module' => 'sheets', 'type' => 'vaulter/spreadsheet', 'adapter' => true],

        'review.proposals' => ['module' => 'review', 'command' => 'review.suggestions.save'],
        'review.holds' => ['module' => 'review', 'command' => 'review.holds.acquire'],
        'review.approvals' => ['module' => 'review', 'command' => 'review.approvals.bind'],
        'review.releases' => ['module' => 'exchange', 'command' => 'exchange.releases.create'],
        'exchange.docx' => ['module' => 'exchange', 'command' => 'exchange.jobs.register', 'adapter' => true],

        'ai.proposals' => ['adapter' => true],
        'ai.comments' => ['adapter' => true],
        'ai.cross_document_citations' => ['adapter' => true],
        'ai.mcp' => ['adapter' => true],
        'ai.python_client' => ['adapter' => true],
    ];

    /**
     * @param array<string, string> $owners   Operation => module from vaulter:operations --json.
     * @param array<string, bool>   $adapters Capability => readiness. Omit an absent adapter.
     */
    public function __construct(
        private Kernel $kernel,
        private ?DocumentTypeRegistry $types,
        private array $owners,
        private array $adapters = [],
    ) {}

    /** Deployment diagnostics, for the host operator only. */
    public function status(string $key): string
    {
        $check = self::CHECKS[$key] ?? null;
        if ($check === null) {
            return 'unsupported';
        }
        if (!$this->kernel->isValid()) {
            return 'invalid_graph';
        }
        if (isset($check['module']) && !$this->kernel->isActive($check['module'])) {
            foreach ($this->kernel->modules() as $module) {
                if ($module->id->value === $check['module']) {
                    return 'disabled';
                }
            }

            return 'missing_module';
        }
        if (isset($check['type']) && $this->types?->has($check['type']) !== true) {
            return 'missing_type';
        }
        if (isset($check['command']) && ($this->owners[$check['command']] ?? null) !== ($check['module'] ?? null)) {
            return 'missing_command';
        }
        if (isset($check['adapter'])) {
            if (!isset($this->adapters[$key])) {
                return 'missing_adapter';
            }
            if ($this->adapters[$key] !== true) {
                return 'disabled';
            }
        }

        return 'ready';
    }

    /**
     * Supply a snapshot read through the acting user's handle for document actions.
     * The owner checks permissions and the version again when executing a command.
     *
     * @param  list<string>           $client Supported keys for this view and client version.
     * @param  callable(string): bool $allows Current host and owner policy for this actor and target.
     * @return list<string>
     */
    public function available(
        array $client,
        callable $allows,
        ?DocumentSnapshot $document = null,
        ?DocumentMetadata $metadata = null,
    ): array {
        if ($document !== null && (!$document->editable || !$document->typeAvailable
            || $this->types?->has($document->type) !== true
            || $metadata === null || $metadata->documentId !== $document->documentId
            || $metadata->type !== $document->type || $metadata->schemaVersion !== $document->schemaVersion
            || $metadata->generation !== $document->epoch || $metadata->stateVersion !== $document->stateVersion
            || !in_array($metadata->writeMode, ['snapshot', 'journal'], true))) {
            return [];
        }

        $result = [];
        foreach (self::CHECKS as $key => $check) {
            if (!in_array($key, $client, true) || $this->status($key) !== 'ready') {
                continue;
            }
            if ($document === null && ($check['module'] ?? null) !== 'drive') {
                continue;
            }
            if (isset($check['type']) && $check['type'] !== $document?->type) {
                continue;
            }
            if (isset($check['mode']) && $check['mode'] !== $metadata->writeMode) {
                continue;
            }
            if ($allows($key) === true) {
                $result[] = $key;
            }
        }

        return $result;
    }
}
