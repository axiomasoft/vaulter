<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Requests;

use Illuminate\Support\Str;
use Packman\Attributes\Internal;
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
        if (is_array($content) && is_array($body['content'] ?? null)) {
            $this->merge(['content' => $this->restoreTextWhitespace($content, $body['content'])]);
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

        // Insertions and removals can shift the remaining children to different indices.
        if (is_array($node['content'] ?? null) && is_array($rawNode['content'] ?? null)
            && array_keys($node['content']) === array_keys($rawNode['content'])) {
            foreach ($node['content'] as $index => $child) {
                $rawChild = $rawNode['content'][$index] ?? null;
                if (is_array($child) && is_array($rawChild)) {
                    $node['content'][$index] = $this->restoreTextWhitespace($child, $rawChild);
                }
            }
        }

        return $node;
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
