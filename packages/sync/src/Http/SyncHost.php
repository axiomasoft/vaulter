<?php

declare(strict_types=1);

namespace Vaulter\Sync\Http;

use Illuminate\Http\Request;

/** Host operations must authenticate the session and recheck workspace and device access. */
interface SyncHost
{
    /** @return array{installation:string, tenant:string, actor:string, client_binding:string} */
    public function scope(Request $request): array;

    /**
     * Check the payload reference and digest, apply the mutation and return its persisted revision.
     *
     * @param array<string, mixed> $command
     */
    public function apply(array $command): string;

    /**
     * Resolve B, L and R under current permissions. Never trust client-supplied conflict IDs.
     *
     * @param  array<string, mixed> $preview
     * @return list<string>
     */
    public function conflicts(array $preview): array;
}
