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
            $items[] = $choice === 'manual'
                ? sprintf('%s:manual:%s', $id, (string) $contentDigest)
                : sprintf('%s:%s', $id, $choice);
        }
        sort($items);

        return 'sha256:'.hash('sha256', implode('|', $items));
    }
}
