<?php

declare(strict_types=1);

namespace Vaulter\Media\Cas;

use Carbon\CarbonImmutable;
use Closure;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use RuntimeException;
use Throwable;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Media\Configuration\MediaOptions;
use Vaulter\Media\Contracts\Cas\BlobStore as BlobStoreContract;
use Vaulter\Media\Contracts\Cas\ContentStore;
use Vaulter\Media\Contracts\Cas\StagedObject;
use Vaulter\Media\Data\Snapshots\BlobSnapshot;
use Vaulter\Media\Encryption\InvalidEncryptedSegment;
use Vaulter\Media\Encryption\KeyManagementPort;
use Vaulter\Media\Encryption\SegmentedSecretStreamCipher;
use Vaulter\Media\Enums\Cas\BlobStatus;
use Vaulter\Media\Models\Cas\Blob;
use Vaulter\Media\Repositories\Cas\BlobStoreRepository;
use Vaulter\Media\ValueObjects\Cas\BlobScope;
use Vaulter\Support\Identity;

/**
 * Reserve the address, promote or verify without a CAS transaction, then publish
 * under the same address lock. Pending rows own their bytes but cannot be pinned.
 */
#[Api]
final readonly class BlobStore implements BlobStoreContract
{
    private const int CHUNK_BYTES = 1_048_576;

    /** @param (Closure(): ?KeyManagementPort)|null $resolveKeys */
    #[Internal]
    public function __construct(
        private ContentStore $content,
        private BlobLock $lock,
        private BlobStoreRepository $blobs,
        private VaulterDatabase $database,
        private MediaOptions $mediaConfig,
        private ?Closure $resolveKeys = null,
    ) {}

    /**
     * @param resource $stream
     */
    public function commit(mixed $stream, BlobScope $scope, ?string $disk = null): BlobSnapshot
    {
        $staged = $this->content->stage($stream);

        try {
            return $this->commitStaged($staged, $scope, $disk);
        } finally {
            $staged->discard();
        }
    }

    public function commitStaged(StagedObject $staged, BlobScope $scope, ?string $disk = null): BlobSnapshot
    {
        return BlobSnapshot::fromModel($this->commitStagedRow($staged, $scope, $disk));
    }

    /**
     * commitStaged() for the media and drive internals that go on with the committed row in their own transaction
     * (link it, pin it): the row is the one the snapshot of commitStaged() is taken from.
     *
     * @internal
     */
    #[Internal]
    public function commitStagedRow(StagedObject $staged, BlobScope $scope, ?string $disk = null): Blob
    {
        if (!$this->content instanceof Sha256ContentStore && $this->resolveKeys?->__invoke() !== null) {
            throw new RuntimeException('Segmented encryption requires the default content store.');
        }
        $disk ??= $this->mediaConfig->disk();
        $storageKey = $this->content->keyFor(scope: $scope, sha256: $staged->sha256());

        $blob = $this->database->transaction(fn (): Blob => $this->reserve($staged, $scope, $disk, $storageKey));

        // Only a successful write gives us an object to reclaim. A conditional loser
        // may have read the winner's version into its model too.
        $written = null;
        try {
            $verified = $this->ensureObject($blob, $staged, $scope, $written);
            $published = $this->publish($blob, $scope, $verified, $staged, $written);
        } catch (Throwable $failure) {
            if ($written !== null) {
                $this->recoverPromotion($written);
            }

            throw $failure;
        }

        if ($written !== null && $published->storage_version !== $written->storage_version) {
            $this->recoverPromotion($written);
        }

        return $published;
    }

    /** Prepare bytes without taking ownership of the address. */
    #[Internal]
    public function prepareStaged(StagedObject $staged, BlobScope $scope, ?string $disk = null): PreparedBlob
    {
        if ($this->database->connection()->transactionLevel() !== 0) {
            throw new RuntimeException('Blob preparation must run outside a transaction.');
        }
        if (!$this->content instanceof Sha256ContentStore && $this->resolveKeys?->__invoke() !== null) {
            throw new RuntimeException('Segmented encryption requires the default content store.');
        }
        $key = $this->content->keyFor($scope, $staged->sha256());
        $blob = $this->blobs->findByStorageKey($key);
        if ($blob === null) {
            $blob = new ($this->mediaConfig->blobModel());
            $blob->forceFill([
                'scope_key' => $scope->key(), 'sha256' => $staged->sha256(), 'size_bytes' => $staged->sizeBytes(),
                'storage_key' => $key, 'disk' => $disk ?? $this->mediaConfig->disk(), 'status' => BlobStatus::Pending,
            ]);
        } elseif ($blob->scope_key !== $scope->key() || $blob->sha256 !== $staged->sha256() || $blob->size_bytes !== $staged->sizeBytes()) {
            throw new RuntimeException('Stored blob address or size differs from the staged content.');
        }

        $written = null;
        if (in_array($blob->status, [BlobStatus::Committed, BlobStatus::Tombstoned], true)) {
            $verified = $this->ensureObject($blob, $staged, $scope, $written);
        } else {
            $adopted = $this->content instanceof Sha256ContentStore
                ? $this->content->adoptObject($blob, $scope->encryptionTenantId())
                : $this->content->exists($key, $blob->disk);
            if (!$adopted) {
                $adopted = $this->promote($blob, $staged, $scope, $written, created: true);
            }
            $verified = !$adopted || $this->holds($blob, $staged) ? true : null;
        }

        $encrypted = $blob->wrapped_dek !== null;

        return new PreparedBlob(
            storageKey: $key, disk: $blob->disk, sha256: $blob->sha256, sizeBytes: $blob->size_bytes, scope: $scope,
            etag: $blob->etag, storageVersion: $blob->storage_version, wrappedDek: $blob->wrapped_dek,
            encryptionKeyId: $blob->encryption_key_id, keyVersion: null,
            encryptionAlgorithm: $encrypted ? 'secretstream_xchacha20poly1305' : null,
            segmentSize: $encrypted ? SegmentedSecretStreamCipher::SEGMENT_BYTES : null,
            storedSizeBytes: $this->content instanceof Sha256ContentStore ? $this->content->storedSize($blob) : $blob->size_bytes,
            verified: $verified === true, needsRepair: $verified === null, wroteObject: $written !== null,
            observedIntegrityFailure: $blob->integrity_failed_at,
        );
    }

    /** Reclaim only our write, after the outer transaction has settled. */
    #[Internal]
    public function discardPrepared(PreparedBlob $prepared): void
    {
        if (!$prepared->wroteObject || !$this->content instanceof Sha256ContentStore) {
            return;
        }

        try {
            $this->database->transaction(function () use ($prepared): void {
                $this->lock->acquire($prepared->scope->key(), $prepared->sha256);
                $object = new ($this->mediaConfig->blobModel());
                $object->forceFill([
                    'scope_key' => $prepared->scope->key(), 'sha256' => $prepared->sha256,
                    'disk' => $prepared->disk, 'storage_key' => $prepared->storageKey,
                    'storage_version' => $prepared->storageVersion, 'etag' => $prepared->etag,
                ]);
                $this->serializeStorageMutation($object);
                $owner = $this->blobs->findByStorageKey($prepared->storageKey, $prepared->disk, lock: true);
                if ($owner === null || $owner->status === BlobStatus::Deleted) {
                    $this->content->deleteBlob($object, leaveMarker: false);
                }
            });
        } catch (Throwable $cleanupFailure) {
            report($cleanupFailure);
        }
    }

    /** Publish under the caller's address lock lifetime, through the revision pin. */
    #[Internal]
    public function commitPrepared(PreparedBlob $prepared, StagedObject $staged): Blob
    {
        if ($this->database->connection()->transactionLevel() === 0 || $prepared->sha256 !== $staged->sha256()
            || $prepared->sizeBytes !== $staged->sizeBytes()) {
            throw new RuntimeException('Prepared publication requires a transaction and the matching staged bytes.');
        }
        $blob = $this->reserve($staged, $prepared->scope, $prepared->disk, $prepared->storageKey);
        if ($prepared->wroteObject && $blob->disk !== $prepared->disk) {
            // A rolled-back attempt may still need the prepared object on retry.
            $this->database->afterCommit(fn () => $this->discardPrepared($prepared));
        }
        $sameAddress = $blob->disk === $prepared->disk && $blob->storage_key === $prepared->storageKey;
        $candidate = clone $blob;
        $candidate->forceFill([
            'disk' => $prepared->disk, 'storage_key' => $prepared->storageKey,
            'storage_version' => $prepared->storageVersion, 'etag' => $prepared->etag,
            'wrapped_dek' => $prepared->wrappedDek, 'encryption_key_id' => $prepared->encryptionKeyId,
        ]);

        $committed = $blob->status === BlobStatus::Committed && $blob->isIntact();
        $different = !$sameAddress || $blob->storage_version !== $prepared->storageVersion
            || $blob->etag !== $prepared->etag || $blob->wrapped_dek !== $prepared->wrappedDek;
        if ($committed && $different && $this->content instanceof Sha256ContentStore
            && $this->content->matchesMetadata(clone $blob, pinned: true) === true) {
            if ($sameAddress && $prepared->wroteObject && $prepared->storageVersion !== null && $prepared->storageVersion !== $prepared->etag
                && $prepared->storageVersion !== $blob->storage_version) {
                $this->content->deleteBlob($candidate, leaveMarker: false);
            }

            return $blob;
        }

        $newFailure = $blob->integrity_failed_at !== null
            && ($prepared->observedIntegrityFailure === null || !$blob->integrity_failed_at->equalTo($prepared->observedIntegrityFailure));
        $valid = !$newFailure && $sameAddress && !$prepared->needsRepair && ($prepared->verified || $committed)
            && ($prepared->storageVersion !== null || $prepared->etag !== null
                ? $this->content instanceof Sha256ContentStore && $this->content->matchesMetadata(clone $candidate) === true
                : $this->content->exists($blob->storage_key, $blob->disk));
        if ($valid && !$different && $committed && !$prepared->verified) {
            return $blob;
        }

        // A sweep and a second conditional create can replace local ciphertext
        // without leaving a version ID. Check just the envelope before publishing it.
        if ($valid && $candidate->wrapped_dek !== null && $candidate->storage_version === null
            && $this->content instanceof Sha256ContentStore) {
            $valid = $this->content->adoptObject($candidate, $prepared->scope->encryptionTenantId())
                && $candidate->wrapped_dek === $prepared->wrappedDek;
        }
        if (!$valid || ($committed && $different && $prepared->storageVersion === null)) {
            // A new row has no envelope of its own. Preserve encryption on a gap repair.
            if (!$sameAddress || $blob->status === BlobStatus::Committed) {
                $candidate = $blob;
            }
            $written = null;
            $this->repair($candidate, $staged, $prepared->scope, $written);
        }

        return $this->publishVerified($blob, $candidate);
    }

    private function reserve(StagedObject $staged, BlobScope $scope, string $disk, string $storageKey): Blob
    {
        $this->lock->acquire(scope: $scope->key(), sha256: $staged->sha256());
        $result = $this->blobs->findOrCreate(
            sha256: $staged->sha256(),
            sizeBytes: $staged->sizeBytes(),
            storageKey: $storageKey,
            disk: $disk,
            scope: $scope,
            tenantId: $scope->tenantId(),
            storageId: $scope->storageId(),
        );
        // The same digest with another size is a collision or a corrupted row: refuse the ingest, never
        // overwrite. The throw rolls back the resurrection findOrCreate() may have written.
        if (!$result['created'] && $result['blob']->size_bytes !== $staged->sizeBytes()) {
            throw new RuntimeException(
                '[Vaulter] Blob ['.Identity::stringify($result['blob']->getKey()).'] holds sha256 '.$staged->sha256().' with '
                .$result['blob']->size_bytes.' bytes, the staged content has '.$staged->sizeBytes().': the ingest is refused '
                .'and the stored object is left untouched. Fix: inspect the blob row and its object — a size that does not match its digest is a corrupted row.',
            );
        }

        return $result['blob'];
    }

    private function publishVerified(Blob $fresh, Blob $blob): Blob
    {
        $fresh->forceFill([
            'storage_version' => $blob->storage_version,
            'etag' => $blob->etag,
            'wrapped_dek' => $blob->wrapped_dek,
            'encryption_key_id' => $blob->encryption_key_id,
            'integrity_checked_at' => now(),
            'integrity_failed_at' => null,
        ]);
        $this->blobs->resurrect($fresh, pending: true);
        if ($fresh->isDirty() && !$fresh->save()) {
            throw new RuntimeException('Blob publication was cancelled.');
        }

        return $fresh;
    }

    private function publish(Blob $blob, BlobScope $scope, ?bool $verified, StagedObject $staged, ?Blob &$written): Blob
    {
        return $this->database->transaction(function () use ($blob, $scope, $verified, $staged, &$written): Blob {
            $this->lock->acquire(scope: $scope->key(), sha256: $blob->sha256);
            if ($verified === null) {
                $this->serializeStorageMutation($blob);
            }
            $fresh = $this->blobs->lockRow($blob);
            if ($fresh->size_bytes !== $blob->size_bytes || $fresh->storage_key !== $blob->storage_key
                || $fresh->disk !== $blob->disk || $fresh->sha256 !== $blob->sha256 || $fresh->scope_key !== $scope->key()
                || in_array($fresh->status, [BlobStatus::Deleting, BlobStatus::Deleted], true)) {
                throw new RuntimeException('Blob changed or was swept during promotion.');
            }

            if ($fresh->status !== BlobStatus::Pending && $fresh->integrity_failed_at === null
                && ($blob->status === BlobStatus::Pending || $blob->integrity_failed_at !== null)) {
                // A concurrent writer published first. Preserve its version and key envelope.
                $this->blobs->resurrect($fresh);

                return $fresh;
            }
            if (($fresh->status !== BlobStatus::Tombstoned && $fresh->status !== $blob->status)
                || $fresh->getRawOriginal('first_seen_at') !== $blob->getRawOriginal('first_seen_at')) {
                throw new RuntimeException('Blob was reserved again during verification.');
            }
            foreach (['storage_version', 'etag', 'wrapped_dek', 'encryption_key_id', 'integrity_failed_at'] as $field) {
                if ($fresh->getRawOriginal($field) !== $blob->getRawOriginal($field)) {
                    throw new RuntimeException('Blob identity or integrity changed during verification.');
                }
            }

            if ($verified === null) {
                $this->repair($fresh, $staged, $scope, $written);
                $blob = $fresh;
            }

            if ($verified === false) {
                $this->blobs->resurrect($fresh);

                return $fresh;
            }

            return $this->publishVerified($fresh, $blob);
        });
    }

    // SQLite ignores FOR UPDATE. Take its writer lock before inspecting ownership or bytes.
    private function serializeStorageMutation(Blob $blob): void
    {
        if ($this->database->driver() === 'sqlite') {
            $blob->newQuery()->where('scope_key', $blob->scope_key)->where('sha256', $blob->sha256)
                ->toBase()->update(['sha256' => $blob->sha256]);
        }
    }

    /** Recheck ownership after rollback, including a commit whose outcome was uncertain. */
    private function recoverPromotion(Blob $blob): void
    {
        if (!$this->content instanceof Sha256ContentStore) {
            return;
        }
        try {
            $this->database->transaction(function () use ($blob): void {
                $this->lock->acquire($blob->scope_key, $blob->sha256);
                $this->serializeStorageMutation($blob);
                $owner = $blob->newQuery()->where('scope_key', $blob->scope_key)->where('sha256', $blob->sha256)
                    ->lockForUpdate()->first();
                if ($owner !== null && !in_array($owner->status, [BlobStatus::Deleted, BlobStatus::Deleting], true)) {
                    // A shared path or an adopted version belongs to the winner.
                    if ($blob->storage_version === null || $blob->storage_version === $blob->etag
                        || $owner->storage_version === $blob->storage_version) {
                        return;
                    }
                    if ($owner->disk === $blob->disk && $owner->storage_key === $blob->storage_key && $owner->storage_version === null) {
                        // An in-flight adopter may already be reading this version. Let the sweep reclaim it.
                        if ($owner->status === BlobStatus::Pending) {
                            $owner->forceFill(['storage_version' => $blob->storage_version, 'etag' => $blob->etag])->saveQuietly();
                        }

                        return;
                    }
                }
                $this->content->deleteBlob($blob, leaveMarker: false);
            });
        } catch (Throwable $cleanupFailure) {
            report($cleanupFailure);
        }
    }

    /** True for fresh verification, false for a metadata hit, null to recheck and repair under lock. */
    private function ensureObject(Blob $blob, StagedObject $staged, BlobScope $scope, ?Blob &$written): ?bool
    {
        if ($blob->status === BlobStatus::Pending) {
            $adopted = $this->promote($blob, $staged, $scope, $written, created: true);
            if ($adopted && !$this->holds($blob, $staged)) {
                throw new RuntimeException('The existing storage object does not match the staged content.');
            }

            return true;
        }

        $metadata = $this->content instanceof Sha256ContentStore
            ? $this->content->matchesMetadata($blob)
            : ($this->content->exists($blob->storage_key, $blob->disk) ? false : null);
        $heal = $blob->integrity_failed_at !== null;
        try {
            $checked = $blob->getAttribute('integrity_checked_at');
        } catch (InvalidArgumentException) {
            $checked = null;
        }
        $interval = $this->mediaConfig->integrityCheckIntervalSeconds;
        if ($metadata === true && $blob->status === BlobStatus::Committed && !$heal && $interval > 0 && $checked instanceof CarbonImmutable
            && !$checked->isFuture() && $checked->greaterThan(now()->subSeconds($interval))) {
            return false;
        }

        if ($metadata !== null) {
            return $this->holds($blob, $staged) ? true : null;
        }

        $this->promote($blob, $staged, $scope, $written);
        $this->verifyRepair($blob, $staged);

        return true;
    }

    private function repair(Blob $blob, StagedObject $staged, BlobScope $scope, ?Blob &$written): void
    {
        // Refresh the object identity as well as the row before taking any backup.
        if ($this->content instanceof Sha256ContentStore && $this->content->matchesMetadata($blob) === null) {
            $this->promote($blob, $staged, $scope, $written);
        } elseif ($this->holds($blob, $staged)) {
            return;
        } elseif ($blob->wrapped_dek !== null) {
            $this->promote($blob, $staged, $scope, $written, rewrite: true);
        } else {
            $this->replace($blob, $staged, $scope, $written);
        }

        $this->verifyRepair($blob, $staged);
    }

    private function verifyRepair(Blob $blob, StagedObject $staged): void
    {
        if (!$this->holds($blob, $staged)) {
            $reason = $blob->integrity_failed_at !== null ? 'was not healed' : 'was not rewritten';
            throw new RuntimeException('[Vaulter] Blob ['.Identity::stringify($blob->getKey()).'] '.$reason.': the object does not match the staged bytes.');
        }
    }

    /**
     * @return resource|null
     */
    public function read(BlobSnapshot|int|string $blob): mixed
    {
        $model = $this->mediaConfig->blobModel();
        $row = $model::query()->whereKey($blob instanceof BlobSnapshot ? $blob->id : $blob)->first();

        return $row instanceof Blob && !in_array($row->status, [BlobStatus::Pending, BlobStatus::Deleting, BlobStatus::Deleted], true)
            ? $this->readRow($row)
            : null;
    }

    private function promote(Blob $blob, StagedObject $staged, BlobScope $scope, ?Blob &$written, bool $rewrite = false, bool $created = false): bool
    {
        if ($this->content instanceof Sha256ContentStore) {
            $adopted = $this->content->promoteBlob($blob, $staged, $scope->encryptionTenantId(), $rewrite, $created);
            if (!$adopted) {
                $written = $blob;
            }

            return $adopted;
        }
        $this->content->promote($staged, $blob->storage_key, $blob->disk);

        // A custom store cannot distinguish a conditional conflict from a write.
        return true;
    }

    /** @return resource|null */
    private function readRow(Blob $blob): mixed
    {
        if ($this->content instanceof Sha256ContentStore) {
            return $this->content->readBlob($blob);
        }
        if ($blob->encryption_key_id !== null) {
            throw new RuntimeException('Encrypted objects require the default content store.');
        }

        return $this->content->get($blob->storage_key, $blob->disk);
    }

    /**
     * Replace the canonical object only after the staged bytes have landed on a sibling key.
     * Under the address lock, the canonical key is removed after that
     * copy checks out, then the staged bytes are put there. A failed swap keeps the previous
     * object or writes it back; the sibling is removed either way.
     */
    private function replace(Blob $blob, StagedObject $staged, BlobScope $scope, ?Blob &$written): void
    {
        $canonical = $blob->storage_key;
        $disk = $blob->disk;
        $sibling = $canonical.'.swap-'.bin2hex(random_bytes(8));
        $backup = null;

        try {
            $this->content->promote(staged: $staged, key: $sibling, disk: $disk);

            if (!$this->matches(key: $sibling, disk: $disk, staged: $staged)) {
                throw new RuntimeException(
                    '[Vaulter] Blob ['.Identity::stringify($blob->getKey()).'] was not rewritten: the staged bytes did not land on the sibling key, so the canonical object was left untouched.',
                );
            }

            $backup = $this->capture(key: $canonical, disk: $disk);
            if ($backup !== null && $backup->sizeBytes() !== $staged->sizeBytes()) {
                throw new RuntimeException('Stored object size differs from the staged content. Refusing to overwrite.');
            }

            try {
                $this->content->delete($canonical, $disk);
                $this->promote($blob, $staged, $scope, $written);
            } catch (Throwable $exception) {
                try {
                    $this->restore(key: $canonical, disk: $disk, backup: $backup);
                } catch (Throwable $restoreFailure) {
                    throw new RuntimeException($exception->getMessage(), previous: $restoreFailure);
                }

                throw $exception;
            }

            if (!$this->holds($blob, $staged)) {
                $this->restore(key: $canonical, disk: $disk, backup: $backup);
            }
        } finally {
            $this->deleteQuietly(key: $sibling, disk: $disk);
            $backup?->discard();
        }
    }

    /** A staged copy of the current object, or null when it is already absent. */
    private function capture(string $key, ?string $disk): ?StagedObject
    {
        $stream = $this->content->get($key, $disk);

        if (!is_resource($stream)) {
            return null;
        }

        try {
            return $this->content->stage($stream);
        } finally {
            fclose($stream);
        }
    }

    /** Put the captured object back when the canonical key no longer holds it. */
    private function restore(string $key, ?string $disk, ?StagedObject $backup): void
    {
        if (!$backup instanceof StagedObject) {
            return;
        }

        if ($this->matches(key: $key, disk: $disk, staged: $backup)) {
            return;
        }

        if ($this->content->exists($key, $disk)) {
            $this->content->delete($key, $disk);
        }

        if ($this->content->exists($key, $disk)) {
            return;
        }

        $this->content->promote(staged: $backup, key: $key, disk: $disk);
    }

    /** A sibling left behind must not replace the rewrite's own failure. */
    private function deleteQuietly(string $key, ?string $disk): void
    {
        try {
            $this->content->delete($key, $disk);
        } catch (Throwable) {
            // The reconciler ignores a non-canonical sibling. Hiding this failure would drop the rewrite error.
        }
    }

    /** Whether the object of $blob, streamed back, has the size and sha256 of the staged bytes. */
    private function holds(Blob $blob, StagedObject $staged): bool
    {
        try {
            return $this->matchesStream($this->readRow($blob), $staged);
        } catch (InvalidEncryptedSegment) {
            return false;
        }
    }

    /** Whether the object at $key, streamed back, has the size and sha256 of the staged bytes. */
    private function matches(string $key, ?string $disk, StagedObject $staged): bool
    {
        return $this->matchesStream($this->content->get($key, $disk), $staged);
    }

    /** @param resource|null $stream */
    private function matchesStream(mixed $stream, StagedObject $staged): bool
    {
        if (!is_resource($stream)) {
            return false;
        }

        try {
            $hash = hash_init('sha256');
            $read = 0;

            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK_BYTES);

                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    return false;
                }

                hash_update($hash, $chunk);
                $read += strlen($chunk);

                if ($read > $staged->sizeBytes()) {
                    return false;
                }
            }
        } finally {
            fclose($stream);
        }

        return $read === $staged->sizeBytes() && hash_equals(strtolower($staged->sha256()), hash_final($hash));
    }
}
