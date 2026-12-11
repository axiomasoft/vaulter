<?php

declare(strict_types=1);

namespace Vaulter\Documents\Data\Documents;

use Packman\Attributes\Internal;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Drive\Enums\OnNameConflict;
use Vaulter\Drive\Models\Drive;
use Vaulter\Drive\Models\Node;

#[Internal]
final readonly class CopyDocumentFromRevisionInput
{
    public function __construct(
        public Drive $storage,
        public Node $source,
        public string|int $revision,
        public ?Node $parent = null,
        public ?string $name = null,
        public OnNameConflict $onConflict = OnNameConflict::Fail,
        public ?DocumentContent $preparedContent = null,
    ) {}
}
