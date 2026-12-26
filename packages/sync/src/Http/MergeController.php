<?php

declare(strict_types=1);

namespace Vaulter\Sync\Http;

use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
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
        private readonly ValidatorFactory $validator,
        private readonly ?MergeOwner $owner = null,
    ) {}

    public function preview(Request $request): JsonResponse
    {
        /** @var array{tenant: string, actor: string, client_binding: string, document_id: string, base_revision_id: string, local_revision_id: string, expected_remote_revision_id: string, mode?: string} $data */
        $data = $this->validator->make($request->all(), [
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
            'document_id' => ['required', 'string', 'min:1'],
            'base_revision_id' => ['required', 'string', 'min:1'],
            'local_revision_id' => ['required', 'string', 'min:1'],
            'expected_remote_revision_id' => ['required', 'string', 'min:1'],
            'mode' => ['nullable', 'string', 'in:snapshot,live'],
        ])->validate();

        if ($this->owner === null) {
            return new JsonResponse(['error_code' => 'merge_owner_unavailable'], 503);
        }
        if (!$this->owner->canCommit($data['tenant'], $data['actor'], $data['document_id'])) {
            return new JsonResponse(['error_code' => 'access_revoked'], 403);
        }

        $input = [
            ...$data,
            'conflict_ids' => $this->host->conflicts($data),
        ];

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

        /** @var array{installation: string, tenant: string, actor: string, client_binding: string, operation_id: string, digest: string, expected_remote_revision_id: string, mode: string, decisions: list<array{conflict_id: string, choice: string, content_digest?: string|null}>} $data */
        $data = $this->validator->make($request->all(), [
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
        ])->validate();

        $plan = new CommitPlan(
            planId: $planId,
            operationId: $data['operation_id'],
            installation: $data['installation'],
            tenant: $data['tenant'],
            actor: $data['actor'],
            clientBinding: $data['client_binding'],
            digest: $data['digest'],
            expectedRemoteRevisionId: $data['expected_remote_revision_id'],
            mode: $data['mode'],
            decisions: $data['decisions'],
        );

        $result = $this->plans->commit($plan, $this->owner);
        $httpStatus = is_int($result['http_status'] ?? null) ? $result['http_status'] : 409;

        return new JsonResponse($result, $httpStatus);
    }

    public function status(Request $request, string $planId): JsonResponse
    {
        /** @var array{tenant: string, actor: string, client_binding: string} $data */
        $data = $this->validator->make($request->all(), [
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
        ])->validate();

        $plan = $this->plans->status($planId, $data['tenant'], $data['actor'], $data['client_binding']);
        $documentId = is_array($plan) && is_string($plan['document_id'] ?? null) ? $plan['document_id'] : null;
        if ($plan === null || $documentId === null || $this->owner === null
            || !$this->owner->canCommit($data['tenant'], $data['actor'], $documentId)) {
            return new JsonResponse([
                'plan_id' => $planId,
                'error_code' => 'plan_not_found',
            ], 404);
        }

        return new JsonResponse($plan, 200);
    }
}
