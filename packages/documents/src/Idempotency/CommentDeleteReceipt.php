<?php

declare(strict_types=1);

namespace Vaulter\Documents\Idempotency;

use Packman\Attributes\Internal;
use Vaulter\Drive\Idempotency\ReceiptFields;

/**
 * A hard delete records the root, node and drive ids and the authorization for
 * the entire subtree. Authorship suffices only when the actor wrote every row.
 * Any other deletion requires Manage again on replay.
 */
#[Internal]
final readonly class CommentDeleteReceipt
{
    public function __construct(
        public string $id,
        public string $nodeId,
        public string $driveId,
        public bool $byAuthor,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'node_id' => $this->nodeId, 'drive_id' => $this->driveId, 'by_author' => $this->byAuthor];
    }

    /** @param array<array-key, mixed> $body */
    public static function fromArray(array $body): self
    {
        return new self(
            id: ReceiptFields::text($body, 'id', 'comment'),
            nodeId: ReceiptFields::text($body, 'node_id', 'comment'),
            driveId: ReceiptFields::text($body, 'drive_id', 'comment'),
            byAuthor: ReceiptFields::bool($body, 'by_author', 'comment'),
        );
    }
}
