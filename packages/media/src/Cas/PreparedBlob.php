<?php

declare(strict_types=1);

namespace Vaulter\Media\Cas;

use Carbon\CarbonImmutable;
use Packman\Attributes\Internal;
use Vaulter\Media\ValueObjects\Cas\BlobScope;

/** Storage evidence only. No row or reference is reserved until publication. */
#[Internal]
final readonly class PreparedBlob
{
    public function __construct(
        public string $storageKey,
        public string $disk,
        public string $sha256,
        public int $sizeBytes,
        public BlobScope $scope,
        public ?string $etag,
        public ?string $storageVersion,
        public ?string $wrappedDek,
        public int|string|null $encryptionKeyId,
        public ?int $keyVersion,
        public ?string $encryptionAlgorithm,
        public ?int $segmentSize,
        public int $storedSizeBytes,
        public bool $verified,
        public bool $needsRepair,
        public bool $wroteObject,
        public ?CarbonImmutable $observedIntegrityFailure,
    ) {}
}
