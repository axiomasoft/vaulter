<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response;
use Vaulter\Documents\Http\Support\JsonDocumentContent;

/** Restore JSON values before ReadIdempotencyKey fingerprints the new document. */
#[Internal]
final readonly class PreserveInitialContent
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isJson() && is_array($input = $request->json('content'))) {
            $body = json_decode($request->getContent(), associative: true);
            $raw = is_array($body) ? $body['content'] ?? null : null;
            if (is_array($raw) && $input !== $raw && JsonDocumentContent::matches($input, $raw)) {
                $request->merge(['content' => $raw]);
            }
        }

        return $next($request);
    }
}
