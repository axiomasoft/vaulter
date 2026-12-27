<?php

declare(strict_types=1);

namespace Vaulter\Sync\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Http\Middleware\AddApiVersionHeader;
use Vaulter\Http\Middleware\AssignCorrelationId;
use Vaulter\Http\Problems\ProblemCatalog;
use Vaulter\Http\Problems\Retryable;

final class RequireSyncScope
{
    public function __construct(private readonly ?SyncHost $host = null) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->host === null) {
            return self::problem(
                request: $request,
                status: 503,
                code: 'sync_host_unavailable',
                title: 'Sync host unavailable',
                detail: 'Sync host is not configured for this application.',
                retryable: Retryable::WithBackoff,
            );
        }

        $scope = $this->host->scope($request);
        foreach (['installation', 'tenant', 'actor', 'client_binding'] as $field) {
            $value = self::scopeField($scope, $field);
            if ($value === null || ($request->exists($field) && $request->input($field) !== $value)) {
                return self::problem(
                    request: $request,
                    status: 403,
                    code: 'scope_mismatch',
                    title: 'Sync scope mismatch',
                    detail: 'The request scope does not match the authenticated sync session.',
                    retryable: Retryable::Never,
                );
            }
            $request->merge([$field => $value]);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * @param array<string, mixed> $scope
     */
    private static function scopeField(array $scope, string $field): ?string
    {
        $value = $scope[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function problem(
        Request $request,
        int $status,
        string $code,
        string $title,
        string $detail,
        Retryable $retryable,
    ): JsonResponse {
        $requestId = AssignCorrelationId::resolve($request);

        return new JsonResponse(
            [
                'type' => ProblemCatalog::TYPE_BASE.$code,
                'title' => $title,
                'status' => $status,
                'code' => $code,
                'detail' => $detail,
                'retryable' => $retryable->value,
                'request_id' => $requestId,
                'errors' => null,
                'meta' => new stdClass,
            ],
            $status,
            [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'private, no-store',
                AddApiVersionHeader::HEADER => AddApiVersionHeader::VERSION,
                AssignCorrelationId::HEADER => $requestId,
            ],
        );
    }
}
