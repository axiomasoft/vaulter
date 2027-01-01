<?php

declare(strict_types=1);

namespace Vaulter\Filament\Tests\Fixtures;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithFileUploads;
use Vaulter\Filament\Forms\Components\VaulterFileUpload;
use Vaulter\Filament\Forms\Components\VaulterMediaPicker;

/**
 * Minimal Livewire + Filament 5 form host exercising {@see VaulterFileUpload} and {@see VaulterMediaPicker}.
 *
 * @property Schema $form
 */
final class MediaFormPage extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use WithFileUploads;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public ?TestMediaOwner $record = null;

    /** @var array<string, mixed> */
    public array $submitted = [];

    public function mount(?int $recordId = null): void
    {
        $this->record = $recordId !== null ? TestMediaOwner::query()->findOrFail($recordId) : null;
        $this->form->fill($this->record?->attributesToArray());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                VaulterFileUpload::make('preview')
                    ->focalPoint()
                    ->previewConversion('thumb'),
                VaulterMediaPicker::make('gallery')
                    ->focalPoint()
                    ->reorderable(),
                VaulterMediaPicker::make('standalone_blob')
                    ->standalone()
                    ->single()
                    ->maxFileSize(1024)
                    ->image(),
            ])
            ->model($this->record ?? TestMediaOwner::class)
            ->statePath('data');
    }

    public function save(): void
    {
        $this->submitted = $this->form->getState();

        if ($this->record === null) {
            $this->record = TestMediaOwner::query()->create(['title' => 'Created via form']);
            $this->form->model($this->record);
        }

        $this->form->saveRelationships();
    }

    public function render(): View|string
    {
        return <<<'BLADE'
            <div>
                <form wire:submit="save">
                    {{ $this->form }}
                    <button type="submit">Save</button>
                </form>
                <x-filament-actions::modals />
            </div>
        BLADE;
    }
}
