<?php

declare(strict_types=1);

namespace App\Office;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LogicException;
use Throwable;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Documents\Contracts\RevisionPruneProtection;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Contracts\DriveHandle;
use Vaulter\Drive\Data\CopyOptions;
use Vaulter\Drive\Data\FileStream;
use Vaulter\Exceptions\VaulterException;

/** Host-owned publication of a rich-text revision and one optional file revision. */
final readonly class OfficePublications implements RevisionPruneProtection
{
    public function __construct(private VaulterDatabase $database) {}

    /** @param array{node: string, revision: string}|null $file */
    public function publish(
        DriveHandle $publisher,
        string $source,
        string $revision,
        string $privateFolder,
        int $expires,
        ?array $file = null,
        ?string $reportRelease = null,
    ): string {
        $drive = $publisher->snapshot()->id;
        $actor = $publisher->actor()->authorizable() ?? throw new LogicException('Expected an authenticated publisher.');
        Gate::forUser($actor)->authorize('publish-edition', [$drive, $source, $revision, $privateFolder, $file, $reportRelease]);
        if ($expires <= now()->getTimestamp()) {
            throw new LogicException('Publication has expired.');
        }

        $docs = Documents::in($publisher);
        $selected = $docs->content($source, $revision);
        if ($selected->type !== 'vaulter/rich-text' || $selected->nodeId !== $source || $selected->revision?->id !== $revision
            || $selected->contentHash !== $selected->content->contentHash()) {
            throw new LogicException('The exact revision is unavailable.');
        }
        $fileDigest = null;
        if ($file !== null) {
            $stream = $publisher->files()->read($file['node'], $file['revision']);
            $fileDigest = $stream->revision->sha256;
            fclose($stream->stream);
        }
        $intent = hash('sha256', json_encode([$privateFolder, $expires, $file['node'] ?? null, $file['revision'] ?? null], JSON_THROW_ON_ERROR));

        return $this->database->transaction(static function (Connection $db) use ($docs, $drive, $source, $revision, $selected, $privateFolder, $expires, $file, $intent, $fileDigest, $reportRelease): string {
            $key = ['drive' => $drive, 'source' => $source, 'revision' => $revision];
            $db->table('office_editions')->insertOrIgnore($key + [
                'id' => (string) Str::uuid(), 'source_document' => $selected->documentId,
                'report_release' => $reportRelease, 'attachment' => $file['node'] ?? null, 'attachment_revision' => $file['revision'] ?? null,
                'attachment_digest' => $fileDigest, 'expires' => $expires, 'digest' => $selected->contentHash, 'intent' => $intent,
            ]);
            $editions = $db->table('office_editions')->where($key);
            $row = (clone $editions)->lockForUpdate()->first();
            if ($row === null || $row->withdrawn || $row->intent !== $intent || $row->report_release !== $reportRelease || $row->digest !== $selected->contentHash) {
                throw new LogicException('The publication was withdrawn or has a different basis.');
            }
            if ($row->copy === null) {
                $copy = $docs->copyFromRevision($source, $revision, $privateFolder, new CopyOptions(name: 'Edition '.$row->id));
                $snapshot = $docs->content($copy);
                if ($snapshot->headRevisionId === null || $snapshot->contentHash !== $row->digest) {
                    throw new LogicException('Could not preserve the assigned content.');
                }
                $editions->update([
                    'copy' => $copy->id, 'copy_document' => $snapshot->documentId,
                    'copy_revision' => $snapshot->headRevisionId,
                ]);
            }

            return $row->id;
        });
    }

    /** @return array{id: string, content: array<string, mixed>, attachment: bool}|null */
    public function read(DriveHandle $publisher, Authorizable $viewer, string $id): ?array
    {
        $edition = $this->verified($publisher, $viewer, $id);
        if ($edition === null) {
            return null;
        }
        [$content, $file] = $edition;
        if ($file !== null) {
            fclose($file->stream);
        }

        return ['id' => $id, 'content' => $content, 'attachment' => $file !== null];
    }

    /** The caller streams the bytes, closes the stream and chooses a neutral download name. */
    public function attachment(DriveHandle $publisher, Authorizable $viewer, string $id): ?FileStream
    {
        return $this->verified($publisher, $viewer, $id)[1] ?? null;
    }

    /**
     * Only the trusted host supplies the Exchange reader. The public route accepts an edition ID alone.
     *
     * @param  Closure(DriveHandle, string, string, string): array{stream: resource, size: int, sha256: string} $open
     * @return resource|null                                                                                    Caller closes the staged DOCX. Do not copy private filenames to the response.
     */
    public function report(DriveHandle $publisher, Authorizable $viewer, string $id, Closure $open): mixed
    {
        $source = $copy = null;
        try {
            $edition = $this->resolve($publisher, $viewer, $id);
            $row = $edition[0] ?? null;
            $gate = Gate::forUser($viewer);
            if ($row?->report_release === null || $gate->denies('download-edition-report', [$row->drive, $id])) {
                return null;
            }
            $source = $open($publisher, $row->source, $row->revision, $row->report_release);
            $copy = OfficeFileDelivery::stage($source['stream'], $source['size'], $source['sha256']);
            if ($copy === null) {
                return null;
            }
            $current = $this->resolve($publisher, $viewer, $id);
            if ($current === null || (array) $current[0] !== (array) $row
                || $gate->denies('download-edition-report', [$row->drive, $id])) {
                return null;
            }
            $verified = $copy;
            $copy = null;

            return $verified;
        } catch (Throwable) {
            // A dropped workbook grant, disappearing checkpoint or failed stream hides the report.
            return null;
        } finally {
            if (is_resource($source['stream'] ?? null)) {
                fclose($source['stream']);
            }
            if (is_resource($copy)) {
                fclose($copy);
            }
        }
    }

    /** @return array{array<string, mixed>, ?FileStream}|null */
    private function verified(DriveHandle $publisher, Authorizable $viewer, string $id): ?array
    {
        $edition = $this->resolve($publisher, $viewer, $id);
        if ($edition === null) {
            return null;
        }
        [$row, $content] = $edition;
        if ($row->attachment === null) {
            return [$content, null];
        }

        $file = $this->openFile($publisher, $viewer, $row);
        try {
            // Access to the attachment and the edition are independent and may change while staging.
            $current = $this->resolve($publisher, $viewer, $id);
            if ($current === null || (array) $current[0] !== (array) $row) {
                return null;
            }
            $result = [$current[1], $file];
            $file = null;

            return $result;
        } finally {
            if ($file !== null) {
                fclose($file->stream);
            }
        }
    }

    private function openFile(DriveHandle $publisher, Authorizable $viewer, object $row): ?FileStream
    {
        if ($row->attachment === null || $row->attachment_revision === null || $row->attachment_digest === null) {
            return null;
        }

        return OfficeFileDelivery::open(
            $publisher, $viewer, $row->attachment, $row->attachment_revision, $row->attachment_digest,
        );
    }

    /** @return array{object, array<string, mixed>}|null */
    private function resolve(DriveHandle $publisher, Authorizable $viewer, string $id): ?array
    {
        $drive = $publisher->snapshot()->id;
        if ($publisher->actor()->isSystem() || Gate::forUser($viewer)->denies('read-edition', [$drive, $id])) {
            return null;
        }
        $row = $this->database->connection()->table('office_editions')->useWritePdo()
            ->where(['drive' => $drive, 'id' => $id, 'withdrawn' => false])
            ->where('expires', '>', now()->getTimestamp())->first();
        if ($row === null || $row->copy_revision === null || $row->copy === null) {
            return null;
        }
        if ($row->report_release !== null && Gate::forUser($viewer)->denies('read-edition-report', [
            $drive, $row->source, $row->revision, $row->report_release,
        ])) {
            return null;
        }
        try {
            $docs = Documents::in($publisher);
            $source = $docs->content($row->source, $row->revision);
            $copy = $docs->content($row->copy, $row->copy_revision);
            if ($source->documentId !== $row->source_document || $copy->documentId !== $row->copy_document
                || $source->contentHash !== $row->digest || $copy->content->contentHash() !== $row->digest) {
                return null;
            }

            return [$row, $copy->content->toArray()];
        } catch (VaulterException) {
            return null;
        }
    }

    public function withdraw(DriveHandle $publisher, string $id): void
    {
        $actor = $publisher->actor()->authorizable() ?? throw new LogicException('Expected an authenticated publisher.');
        $drive = $publisher->snapshot()->id;
        Gate::forUser($actor)->authorize('withdraw-edition', [$drive, $id]);
        $this->database->connection()->table('office_editions')->where(['drive' => $drive, 'id' => $id])
            ->update(['withdrawn' => true]);
    }

    /** Retention and reader visibility have independent lifetimes. */
    public function protectedRevisionIds(string $documentId): array
    {
        $editions = $this->database->connection()->table('office_editions')->useWritePdo()->where('expires', '>', now()->getTimestamp());

        return [
            ...(clone $editions)->where('source_document', $documentId)->pluck('revision')->all(),
            ...$editions->where('copy_document', $documentId)->whereNotNull('copy_revision')->pluck('copy_revision')->all(),
        ];
    }
}
