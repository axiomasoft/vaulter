<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Requests;

use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Vaulter\Documents\Content\TipTap\BlockIdentity;
use Vaulter\Documents\Http\Support\JsonDocumentContent;
use Vaulter\Http\Requests\VaulterFormRequest;

/**
 * PUT documents/{node}/content: the whole new content. The document's type decodes and
 * validates it; the lost-update guard is the If-Match header, not a body field.
 */
#[Internal]
final class UpdateDocumentContentRequest extends VaulterFormRequest
{
    protected function prepareForValidation(): void
    {
        if (!$this->isJson()) {
            return;
        }

        $content = $this->json('content');
        $body = json_decode($this->getContent(), associative: true);
        if (is_array($content) && is_array($body) && is_array($body['content'] ?? null)) {
            $raw = $body['content'];
            if ($content === $raw) {
                return;
            }

            // Keep the block-aware text fallback for rich text transformed by host middleware.
            $this->merge(['content' => JsonDocumentContent::matches($content, $raw)
                ? $raw
                : $this->restoreTextWhitespace($content, $raw)]);
        }
    }

    /**
     * @param  array<array-key, mixed> $node
     * @param  array<array-key, mixed> $rawNode
     * @return array<array-key, mixed>
     */
    private function restoreTextWhitespace(array $node, array $rawNode): array
    {
        $type = $node['type'] ?? null;
        if ($type !== ($rawNode['type'] ?? null)) {
            return $node;
        }

        $rawText = $rawNode['text'] ?? null;
        if ($type === 'text' && ($node['marks'] ?? null) === ($rawNode['marks'] ?? null)
            && ($node['attrs'] ?? null) === ($rawNode['attrs'] ?? null)
            && is_string($rawText) && array_key_exists('text', $node)) {
            // TrimStrings uses Str::trim(), and ConvertEmptyStringsToNull can then null a whitespace-only run.
            $trimmed = Str::trim($rawText);
            if ($node['text'] === $trimmed || ($trimmed === '' && $node['text'] === null)) {
                $node['text'] = $rawText;
            }
        }

        $children = $node['content'] ?? null;
        $rawChildren = $rawNode['content'] ?? null;
        if (!is_array($children) || !is_array($rawChildren)) {
            return $node;
        }

        $blocks = $this->blocksById($children);
        $rawBlocks = $this->blocksById($rawChildren);
        $matchingKeys = array_keys($children) === array_keys($rawChildren);

        foreach ($children as $index => $child) {
            $blockId = $this->blockId($child);
            if ($blockId !== null && array_key_exists($blockId, $rawBlocks)) {
                $rawChild = $rawBlocks[$blockId];
            } else {
                // Keep positional matching for unkeyed children and in-place ID rewrites.
                // A raw block whose ID survived is reserved for that block.
                $rawChild = $rawChildren[$index] ?? null;
                $rawBlockId = $this->blockId($rawChild);
                if (!$matchingKeys || ($rawBlockId !== null && array_key_exists($rawBlockId, $blocks))) {
                    continue;
                }
            }

            if (is_array($child) && is_array($rawChild)) {
                $children[$index] = $this->restoreTextWhitespace($child, $rawChild);
            }
        }

        $node['content'] = $children;

        return $node;
    }

    /**
     * @param  array<array-key, mixed>                        $children
     * @return array<array-key, array<array-key, mixed>|null>
     */
    private function blocksById(array $children): array
    {
        $blocks = [];
        foreach ($children as $child) {
            if (!is_array($child)) {
                continue;
            }

            $blockId = $this->blockId($child);
            if ($blockId !== null) {
                // Duplicate IDs cannot identify a single source block.
                $blocks[$blockId] = array_key_exists($blockId, $blocks) ? null : $child;
            }
        }

        return $blocks;
    }

    private function blockId(mixed $node): ?string
    {
        $attrs = is_array($node) ? ($node['attrs'] ?? null) : null;
        $blockId = is_array($attrs) ? ($attrs[BlockIdentity::ATTR_KEY] ?? null) : null;

        return is_string($blockId) && $blockId !== '' ? $blockId : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'content' => ['required', 'array'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function content(): array
    {
        return $this->arrayInput('content');
    }
}
