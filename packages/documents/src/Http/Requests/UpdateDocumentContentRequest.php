<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Requests;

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

        // Laravel normalizes JSON input before the form request. Document content must
        // preserve whitespace, including spaces next to marks and whitespace-only runs.
        $body = json_decode($this->getContent(), associative: true);
        if (is_array($body['content'] ?? null)) {
            $this->merge(['content' => $body['content']]);
        }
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
