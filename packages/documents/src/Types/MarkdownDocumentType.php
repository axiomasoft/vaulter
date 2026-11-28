<?php

declare(strict_types=1);

namespace Vaulter\Documents\Types;

use Packman\Attributes\Api;
use Vaulter\Documents\Content\TipTap\TipTapCodec;
use Vaulter\Documents\Content\TipTap\TipTapContent;
use Vaulter\Documents\Content\TipTap\TipTapSchema;
use Vaulter\Documents\Contracts\DocumentCodec;
use Vaulter\Documents\Contracts\DocumentContent;
use Vaulter\Documents\Contracts\DocumentType;
use Vaulter\Documents\Contracts\SupportsCollaboration;
use Vaulter\Documents\Data\Types\DocumentFeatures;
use Vaulter\Documents\Data\Types\DocumentViewer;

/**
 * Collaborative TipTap documents using the Markdown schema. The Markdown exporter
 * reports any flattened list or quote structure in its loss flag.
 */
#[Api]
final readonly class MarkdownDocumentType implements DocumentType, SupportsCollaboration
{
    public const string KEY = 'vaulter/markdown';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Markdown';
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function codec(): DocumentCodec
    {
        return new TipTapCodec(TipTapSchema::markdown());
    }

    public function defaultContent(): DocumentContent
    {
        return TipTapContent::empty();
    }

    public function viewer(): DocumentViewer
    {
        return new DocumentViewer(key: 'vaulter/tiptap', props: ['preset' => 'markdown']);
    }

    public function features(): DocumentFeatures
    {
        return new DocumentFeatures(editable: true, previewable: true, thumbnailable: false, downloadable: false);
    }

    public function collaborationStateFormat(): string
    {
        return 'yjs-update-v1';
    }

    public function collaborationProtocol(): string
    {
        return 'yjs';
    }

    /** The hub sends the JSON projection with the state. */
    public function projectFromState(string $state): ?DocumentContent
    {
        return null;
    }
}
