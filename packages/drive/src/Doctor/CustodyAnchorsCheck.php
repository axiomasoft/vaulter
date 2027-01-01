<?php

declare(strict_types=1);

namespace Vaulter\Drive\Doctor;

use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Vaulter\Custody\NodeDeletionGuard;
use Vaulter\Custody\RetentionProfileRegistry;
use Vaulter\Drive\Configuration\DriveModelsOptions;
use Vaulter\Support\Identity;

#[Internal]
final readonly class CustodyAnchorsCheck implements DoctorCheck
{
    public function __construct(private DriveModelsOptions $models) {}

    public function key(): string
    {
        return 'drive.custody_anchors';
    }

    public function title(): string
    {
        return 'Calendar retention anchors';
    }

    public function run(DoctorContext $context): array
    {
        $count = 0;
        $sample = [];
        $nodes = $this->models->node::query()
            ->select(['id', 'properties'])
            ->whereNotNull('properties')
            ->orderBy('id')
            ->limit($context->sampleLimit)
            ->get();

        foreach ($nodes as $node) {
            $state = NodeDeletionGuard::extractFromProperties($node->properties);
            $code = $state['retention_profile'] ?? null;
            if ($code === null || isset($state['anchor_at']) || isset($state['retention_until'])) {
                continue;
            }
            if (!RetentionProfileRegistry::has($code) || RetentionProfileRegistry::get($code)['kind'] !== 'calendar') {
                continue;
            }

            $count++;
            $sample[] = Identity::stringify($node->id);
        }

        if ($count === 0) {
            return [DoctorFinding::ok(
                code: 'drive.custody_anchors_ok',
                message: 'All sampled calendar retention profiles have an anchor or retention deadline.',
                evidence: ['sample' => $context->sampleLimit],
            )];
        }

        return [DoctorFinding::warning(
            code: 'drive.custody_anchors_missing',
            message: $count.' sampled node(s) with calendar retention lack both anchor_at and retention_until.',
            remediation: 'Backfill anchor_at or retention_until after reviewing the retention policy. Consider created_at as a candidate anchor.',
            evidence: ['count' => $count, 'sample' => $context->sampleLimit, 'sample_ids' => implode(', ', $sample)],
        )];
    }
}
