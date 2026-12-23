<?php

declare(strict_types=1);

namespace Vaulter\Sync\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireSyncScope
{
    public function __construct(private readonly ?SyncHost $host = null) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->host === null) {
            return new JsonResponse(['error_code' => 'sync_host_unavailable'], 503);
        }

        $scope = $this->host->scope($request);
        foreach (['installation', 'tenant', 'actor', 'client_binding'] as $field) {
            $value = $scope[$field] ?? null;
            if (!is_string($value) || trim($value) === ''
                || ($request->exists($field) && $request->input($field) !== $value)) {
                return new JsonResponse(['error_code' => 'scope_mismatch'], 403);
            }
            $request->merge([$field => $value]);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
