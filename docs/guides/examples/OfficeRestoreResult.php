<?php

declare(strict_types=1);

namespace App\Office;

use Illuminate\Http\Client\Response;

/** Host view of one keyed Documents v1 restore and an optional later GET of the same node. */
final class OfficeRestoreResult
{
    /** @return array{outcome: string, revision: ?string, current: string} */
    public static function observe(?Response $write, ?Response $head = null): array
    {
        $unverified = ['revision' => null, 'current' => 'unchecked'];
        if (in_array($write?->status(), [401, 403, 404], true) || in_array($head?->status(), [401, 403, 404], true)) {
            return ['outcome' => 'unavailable'] + $unverified;
        }
        if ($write === null || !$write->ok()) {
            $outcome = match ($write?->json('code')) {
                'idempotency_key_expired' => 'expired',
                'idempotency_key_reused', 'document_state_mismatch' => 'conflict',
                default => 'unknown',
            };

            return ['outcome' => $outcome] + $unverified;
        }

        $revision = $write->json('data.revision_id');
        $epoch = $write->json('data.collab_epoch');
        $tag = $write->json('data.etag');
        if (!is_string($revision) || $revision === '' || !is_int($epoch) || !is_string($tag) || $tag === '') {
            return ['outcome' => 'unknown'] + $unverified;
        }

        $current = 'unchecked';
        if ($head?->ok() === true) {
            $headEpoch = $head->json('data.collab_epoch');
            $headTag = $head->json('data.etag');
            $current = match (true) {
                !is_int($headEpoch) || !is_string($headTag) || $headTag === '' => 'unchecked',
                $headEpoch !== $epoch => 'generation_changed',
                $headTag !== $tag => 'changed',
                default => 'same',
            };
        }

        return [
            'outcome' => $write->header('Idempotent-Replayed') === 'true' ? 'replayed' : 'confirmed',
            'revision' => $revision,
            'current' => $current,
        ];
    }
}
