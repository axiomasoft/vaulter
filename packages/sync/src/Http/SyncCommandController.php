<?php

declare(strict_types=1);

namespace Vaulter\Sync\Http;

use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\OperationStatus;

final class SyncCommandController
{
    public function __construct(
        private readonly CommandLedger $ledger,
        private readonly SyncHost $host,
        private readonly ValidatorFactory $validator,
    ) {}

    public function submit(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $this->validator->make($request->all(), [
            'installation' => ['required', 'string', 'min:1'],
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
            'operation_id' => ['required', 'string', 'min:1'],
            'action' => ['required', 'string', 'in:'.implode(',', CommandLedger::ALLOWED_ACTIONS)],
            'payload_digest' => ['required', 'string', 'min:1'],
            'base_remote_revision' => ['nullable', 'string'],
            'upload_handle' => ['nullable', 'string'],
        ])->validate();

        /** @var array{installation: string, tenant: string, actor: string, client_binding: string, operation_id: string, action: string, payload_digest: string, base_remote_revision?: string|null, upload_handle?: string|null} $command */
        $command = $data;

        if ($command['action'] === 'merge.commit') {
            return new JsonResponse(['error_code' => 'merge_plan_required'], 422);
        }
        $receipt = $this->ledger->submit(
            $command,
            fn (): string => $this->host->apply($command),
        );

        $status = match ($receipt['status']) {
            OperationStatus::Applied->value => 201,
            OperationStatus::Duplicate->value => 200,
            OperationStatus::InProgress->value => 202,
            OperationStatus::Conflict->value => 409,
            OperationStatus::Unknown->value => 410,
            default => 422,
        };

        return new JsonResponse($receipt, $status);
    }

    public function status(Request $request, string $operationId): JsonResponse
    {
        /** @var array{installation: string, tenant: string, actor: string, client_binding: string} $validated */
        $validated = $this->validator->make($request->all(), [
            'installation' => ['required', 'string', 'min:1'],
            'tenant' => ['required', 'string', 'min:1'],
            'actor' => ['required', 'string', 'min:1'],
            'client_binding' => ['required', 'string', 'min:1'],
        ])->validate();

        $receipt = $this->ledger->status([
            ...$validated,
            'operation_id' => $operationId,
        ]);

        if ($receipt === null) {
            return new JsonResponse([
                'operation_id' => $operationId,
                'status' => OperationStatus::Unknown->value,
                'error_code' => 'operation_not_found',
            ], 404);
        }

        return new JsonResponse($receipt, 200);
    }
}
