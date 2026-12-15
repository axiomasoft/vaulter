<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Controllers\Revisions;

use Illuminate\Http\JsonResponse;
use Packman\Attributes\Internal;
use Vaulter\Documents\DocumentsManager;
use Vaulter\Documents\Http\Requests\CopyDocumentRevisionRequest;
use Vaulter\Drive\Access\ValueObjects\NodeAbilities;
use Vaulter\Drive\Data\CopyOptions;
use Vaulter\Drive\Http\Resources\Drive\NodeResource;
use Vaulter\Drive\Http\Support\HttpOperationContextFactory;
use Vaulter\Drive\Http\Support\HttpResourceResolver;

#[Internal]
final readonly class CopyDocumentRevisionController
{
    public function __construct(
        private HttpResourceResolver $resolver,
        private HttpOperationContextFactory $contexts,
        private DocumentsManager $documents,
    ) {}

    public function __invoke(CopyDocumentRevisionRequest $request, string $node, string $revision): JsonResponse
    {
        $drive = $this->contexts->forDrive($request, $this->resolver->driveOfNode($node));
        $copied = $this->documents->in($drive)->copyFromRevision(
            document: $node,
            revision: $revision,
            destination: $request->destinationId(),
            options: new CopyOptions(name: $request->name(), onConflict: $request->onConflict()),
        );
        $resource = new NodeResource($copied, $drive->nodes()->abilitiesMany([$copied])[$copied->id] ?? NodeAbilities::denied());

        return $resource->response()->setStatusCode(201)->setEtag($resource->etag());
    }
}
