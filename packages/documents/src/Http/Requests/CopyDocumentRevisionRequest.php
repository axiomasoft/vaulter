<?php

declare(strict_types=1);

namespace Vaulter\Documents\Http\Requests;

use Illuminate\Validation\Rule;
use Packman\Attributes\Internal;
use Vaulter\Drive\Enums\OnNameConflict;
use Vaulter\Drive\Support\DriveNameRules;
use Vaulter\Http\Requests\VaulterFormRequest;

/** POST documents/{node}/revisions/{revision}/copy: destination folder, optional new name, and conflict policy. */
#[Internal]
final class CopyDocumentRevisionRequest extends VaulterFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'destination_id' => ['nullable', 'string', 'max:191'],
            'name' => ['nullable', ...array_values(array_diff(DriveNameRules::rules(), ['required']))],
            'on_conflict' => ['nullable', Rule::enum(OnNameConflict::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return DriveNameRules::messages();
    }

    public function destinationId(): ?string
    {
        $value = $this->input('destination_id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function name(): ?string
    {
        $name = $this->input('name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public function onConflict(): OnNameConflict
    {
        $value = $this->input('on_conflict');

        return is_string($value) ? (OnNameConflict::tryFrom($value) ?? OnNameConflict::Fail) : OnNameConflict::Fail;
    }
}
