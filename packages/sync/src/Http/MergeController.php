<?php

declare(strict_types=1);

namespace Vaulter\Sync\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Sync\Merge\CommitPlan;
use Vaulter\Sync\Merge\MergeOwner;
use Vaulter\Sync\Merge\PlanService;

final class MergeController
{
    public function __construct(
        private readonly PlanService $plans,
        private readonly SyncHost $host,
        private readonly ?MergeOwner $owner = null,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
            'document_id' => ['required', 'string', 'min:1'],
            'base_revision_id' => ['required', 'string', 'min:1'],
            'local_revision_id' => ['required', 'string', 'min:1'],
            'expected_remote_revision_id' => ['required', 'string', 'min:1'],
            'mode' => ['nullable', 'string', 'in:snapshot,live'],
        ]);

        /** @var array{tenant: string, actor: string, client_binding: string, document_id: string, base_revision_id: string, local_revision_id: string, expected_remote_revision_id: string, mode?: string, conflict_ids?: list<string>} $input */
        if ($this->owner === null) {
            return new JsonResponse(['error_code' => 'merge_owner_unavailable'], 503);
        }
        if (!$this->owner->canCommit($data['tenant'], $data['actor'], $data['document_id'])) {
            return new JsonResponse(['error_code' => 'access_revoked'], 403);
        }
        $input = $data;
        $input['conflict_ids'] = $this->host->conflicts($data);

        return new JsonResponse($this->plans->preview($input), 201);
    }

    public function commit(Request $request, string $planId): JsonResponse
    {
        if ($this->owner === null) {
            return new JsonResponse([
                'ok' => false,
                'error_code' => 'merge_owner_unavailable',
            ], 503);
        }

        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'installation' => ['required', 'string', 'min:1'],
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
            'operation_id' => ['required', 'string', 'min:1'],
            'digest' => ['required', 'string', 'min:1'],
            'expected_remote_revision_id' => ['required', 'string', 'min:1'],
            'mode' => ['required', 'string', 'in:snapshot,live'],
            'decisions' => ['present', 'array', 'list'],
            'decisions.*.conflict_id' => ['required', 'string', 'min:1'],
            'decisions.*.choice' => ['required', 'string', 'in:local,remote,manual'],
            'decisions.*.content_digest' => ['nullable', 'string'],
        ]);

        /** @var list<array{conflict_id: string, choice: string, content_digest?: string|null}> $decisions */
        $decisions = $data['decisions'];

        $plan = new CommitPlan(
            planId: $planId,
            operationId: (string) $data['operation_id'],
            installation: (string) $data['installation'],
            tenant: (string) $data['tenant'],
            actor: (string) $data['actor'],
            clientBinding: (string) $data['client_binding'],
            digest: (string) $data['digest'],
            expectedRemoteRevisionId: (string) $data['expected_remote_revision_id'],
            mode: (string) $data['mode'],
            decisions: $decisions,
        );

        $result = $this->plans->commit($plan, $this->owner);

        return new JsonResponse($result, (int) ($result['http_status'] ?? 409));
    }

    public function status(Request $request, string $planId): JsonResponse
    {
        /** @var array{tenant: string, actor: string, client_binding: string} $data */
        $data = $request->validate([
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
        ]);

        $plan = $this->plans->status($planId, $data['tenant'], $data['actor'], $data['client_binding']);
        if ($plan === null || $this->owner === null
            || !$this->owner->canCommit($data['tenant'], $data['actor'], $plan['document_id'])) {
            return new JsonResponse([
                'plan_id' => $planId,
                'error_code' => 'plan_not_found',
            ], 404);
        }

        return new JsonResponse($plan, 200);
    }
}
