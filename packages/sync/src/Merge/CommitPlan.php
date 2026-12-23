<?php

declare(strict_types=1);

namespace Vaulter\Sync\Merge;

/**
 * Immutable commit plan validated against a persisted preview plan before owner CAS.
 */
final readonly class CommitPlan
{
    /**
     * @param  list<array{conflict_id: string, choice: string, content_digest?: string|null}>  $decisions
     */
    public function __construct(
        public string $planId,
        public string $operationId,
        public string $installation,
        public string $tenant,
        public string $actor,
        public string $clientBinding,
        public string $digest,
        public string $expectedRemoteRevisionId,
        public string $mode,
        public array $decisions,
    ) {}

    public function decisionsDigest(): string
    {
        $items = [];
        foreach ($this->decisions as $decision) {
            $id = $decision['conflict_id'];
            $choice = $decision['choice'];
            $contentDigest = $decision['content_digest'] ?? null;
            $items[] = json_encode([$id, $choice, $contentDigest], JSON_THROW_ON_ERROR);
        }
        sort($items);

        return 'sha256:'.hash('sha256', json_encode($items, JSON_THROW_ON_ERROR));
    }
}
