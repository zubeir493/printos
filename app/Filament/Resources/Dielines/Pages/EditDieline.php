<?php

namespace App\Filament\Resources\Dielines\Pages;

use App\Filament\Resources\Dielines\DielineResource;
use App\Filament\Resources\Dielines\Pages\Concerns\PreparesDielineData;
use App\Jobs\EstimateDielineImposition;
use App\Jobs\GenerateDielineImposition;
use App\Models\DielineImposition;
use App\Services\Dielines\DielineGeometryService;
use App\Services\Dielines\DielineTemplateRegistry;
use App\Services\Dielines\Renderers\SvgDielineRenderer;
use App\Support\Permissions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EditDieline extends EditRecord
{
    use PreparesDielineData;

    protected static string $resource = DielineResource::class;

    protected string $view = 'filament.resources.dielines.pages.edit-dieline';

    #[Locked]
    public ?int $impositionId = null;

    #[Locked]
    public bool $impositionNotified = true;

    public array $impositionSettings = ['width' => 594, 'height' => 841, 'horizontal_spacing' => 0, 'vertical_spacing' => 0, 'minimum_parallel_clearance' => 3];

    #[Locked]
    public ?array $impositionPreview = null;

    #[Locked]
    public ?string $impositionPreviewError = null;

    #[Locked]
    public ?string $impositionPreviewKey = null;

    #[Locked]
    public bool $impositionPreviewPending = false;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->impositionId = DielineImposition::query()->where('user_id', auth()->id())->where('dieline_id', $this->record->getKey())->latest('id')->value('id');
        $this->impositionNotified = ! in_array($this->currentImposition()?->status, ['queued', 'processing'], true);
    }

    public function updatedImpositionSettings(): void
    {
        $this->refreshImpositionPreview();
    }

    public function refreshImpositionPreview(): void
    {
        $this->impositionPreview = null;
        $this->impositionPreviewError = null;
        $this->impositionPreviewPending = false;
        $this->impositionPreviewKey = null;

        try {
            $draft = $this->impositionDraft();
        } catch (ValidationException) {
            $this->impositionPreviewError = 'Enter valid sheet and dieline measurements to calculate copies.';

            return;
        }

        $key = 'dieline-imposition-preview:v4:'.hash('sha256', json_encode($draft->getAttributes(), JSON_THROW_ON_ERROR));
        $this->impositionPreviewKey = $key;

        if ($this->applyCachedPreview($key)) {
            return;
        }

        if (Cache::add("{$key}:pending", true, now()->addSeconds(50))) {
            EstimateDielineImposition::dispatch(
                $draft->attributesToArray(),
                $key,
                (int) config('dielines.imposition.preview_search_ms'),
            );
        }

        if (! $this->applyCachedPreview($key)) {
            if (Cache::has("{$key}:pending")) {
                $this->impositionPreviewPending = true;
            } else {
                $this->impositionPreviewError = 'The copy estimate could not be calculated. Please try again.';
            }
        }
    }

    public function checkImpositionPreview(): void
    {
        if (! $this->impositionPreviewPending || ! $this->impositionPreviewKey) {
            return;
        }

        if (! $this->applyCachedPreview($this->impositionPreviewKey) && ! Cache::has("{$this->impositionPreviewKey}:pending")) {
            $this->impositionPreviewPending = false;
            $this->impositionPreviewError = 'The copy estimate could not be calculated. Please try again.';
        }
    }

    private function applyCachedPreview(string $key): bool
    {
        $cached = Cache::get($key);

        if (! is_array($cached)) {
            return false;
        }

        $this->impositionPreviewPending = false;

        if (($cached['status'] ?? null) === 'ready') {
            $this->impositionPreview = [
                'copies' => (int) $cached['copies'],
                'utilisation' => (float) $cached['utilisation'],
            ];
            $this->impositionPreviewError = null;

            return true;
        }

        $this->impositionPreview = null;
        $this->impositionPreviewError = (string) ($cached['message'] ?? 'The copy estimate could not be calculated. Please try again.');

        return true;
    }

    private function impositionDraft(): DielineImposition
    {
        abort_unless(Permissions::allows('dielines', 'impose'), 403);
        $settings = $this->validate([
            'impositionSettings.width' => ['required', 'integer', 'min:1', 'max:5000'],
            'impositionSettings.height' => ['required', 'integer', 'min:1', 'max:5000'],
            'impositionSettings.horizontal_spacing' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'impositionSettings.vertical_spacing' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'impositionSettings.minimum_parallel_clearance' => ['required', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
        ], [], [
            'impositionSettings.width' => 'sheet width', 'impositionSettings.height' => 'sheet height',
            'impositionSettings.horizontal_spacing' => 'horizontal spacing',
            'impositionSettings.vertical_spacing' => 'vertical spacing',
            'impositionSettings.minimum_parallel_clearance' => 'minimum cut-line distance',
        ])['impositionSettings'];

        $data = $this->prepareDielineData($this->form->getState());

        return new DielineImposition([
            'user_id' => auth()->id(), 'dieline_id' => $this->record->getKey(), 'name' => $data['name'],
            'paper_size' => 'custom', 'paper_width' => (int) $settings['width'], 'paper_height' => (int) $settings['height'],
            'margin' => 0, 'gap' => 0,
            'horizontal_gap' => $settings['horizontal_spacing'], 'vertical_gap' => $settings['vertical_spacing'],
            'minimum_parallel_clearance' => $settings['minimum_parallel_clearance'],
            'status' => 'queued', 'source_geometry' => $data['geometry'],
        ]);
    }

    public function currentImposition(): ?DielineImposition
    {
        return $this->impositionId ? DielineImposition::query()->where('user_id', auth()->id())->find($this->impositionId) : null;
    }

    public function startImposition(): void
    {
        abort_unless(Permissions::allows('dielines', 'impose'), 403);
        if (in_array($this->currentImposition()?->status, ['queued', 'processing'], true)) {
            return;
        }
        $imposition = $this->impositionDraft();
        $imposition->save();
        $this->impositionId = $imposition->getKey();
        $this->impositionNotified = false;
        GenerateDielineImposition::dispatch($imposition->getKey())->afterCommit();
        $this->dispatch('close-modal', id: 'dieline-imposition-picker');
        Notification::make()->info()->title('Generating imposition')->body('You can keep working. We will notify you when your '.$imposition->sheetLabel().' sheet is ready.')->send();
    }

    public function checkImposition(): void
    {
        $imposition = $this->currentImposition();
        if ($this->impositionNotified || ! $imposition || ! in_array($imposition->status, ['completed', 'failed'], true)) {
            return;
        }
        $this->impositionNotified = true;
        if ($imposition->status === 'completed') {
            $imposition->completedNotification()->send();
        } else {
            Notification::make()->danger()->title('Imposition failed')->body($imposition->error_message)->send();
        }
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function backUrl(): string
    {
        return (! Permissions::isAdmin() && Permissions::allows('dielines', 'viewAny'))
            ? DielineResource::getUrl('index')
            : url('/');
    }

    public function backLabel(): string
    {
        return (! Permissions::isAdmin() && Permissions::allows('dielines', 'viewAny'))
            ? 'Back to dielines'
            : 'Back to dashboard';
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * @return array<string, string>
     */
    public function templateOptions(): array
    {
        return app(DielineTemplateRegistry::class)->options();
    }

    /** @return array<int, array{key: string, name: string, description: string, thumbnail: string}> */
    public function templateCards(): array
    {
        $registry = app(DielineTemplateRegistry::class);
        $cards = [];

        foreach ($registry->options() as $key => $name) {
            $cards[] = ['key' => $key, 'name' => $name, 'description' => $registry->template($key)->description(), 'thumbnail' => asset('dieline-assets/thumbnails/'.$key.'.svg')];
        }

        return $cards;
    }

    public function selectTemplate(string $key): void
    {
        if (! array_key_exists($key, $this->templateOptions())) {
            throw ValidationException::withMessages(['data.template_key' => 'Choose an available blueprint.']);
        }

        data_set($this->data, 'template_key', $key);
        $this->updatedDataTemplateKey($key);
        $this->resetValidation();
        $this->dispatch('close-modal', id: 'dieline-template-picker');
    }

    /**
     * @return array<int, array{key: string, label: string, suffix: string, min: float|int, max?: float|int, step: string|int}>
     */
    public function dimensionFields(): array
    {
        $templateKey = (string) data_get($this->data, 'template_key', 'reverse-tuck-flap-box');
        $labels = app(DielineTemplateRegistry::class)->template($templateKey)->baseDimensionLabels();
        $fields = [
            ['key' => 'l', 'label' => $labels['l'], 'suffix' => 'mm', 'min' => 1, 'step' => 'any'],
            ['key' => 'w', 'label' => $labels['w'], 'suffix' => 'mm', 'min' => 1, 'step' => 'any'],
            ['key' => 'h', 'label' => $labels['h'], 'suffix' => 'mm', 'min' => 1, 'step' => 'any'],
        ];

        foreach (app(DielineTemplateRegistry::class)->fieldsForTemplate($templateKey) as $field) {
            $fields[] = [...$field, 'suffix' => $field['suffix'] ?? 'mm', 'min' => $field['min'] ?? 0, 'step' => ($field['integer'] ?? false) ? 1 : 'any'];
        }

        return $fields;
    }

    public function preview(): HtmlString
    {
        try {
            $geometry = app(DielineGeometryService::class)->generate(
                (string) data_get($this->data, 'template_key', 'reverse-tuck-flap-box'),
                (array) data_get($this->data, 'dimensions', []),
            );

            return app(SvgDielineRenderer::class)->preview($geometry);
        } catch (\Throwable) {
            return new HtmlString('<div class="dieline-preview-frame dieline-preview-empty">Enter valid measurements to preview the dieline.</div>');
        }
    }

    public function updatedDataTemplateKey(?string $templateKey): void
    {
        $template = app(DielineTemplateRegistry::class)->template($templateKey ?: 'reverse-tuck-flap-box');

        foreach ($template->defaults() as $key => $value) {
            data_set($this->data, "dimensions.{$key}", $value);
        }
    }

    public function downloadInstantSvg(): StreamedResponse
    {
        return $this->downloadInstant('svg');
    }

    public function downloadInstantPdf(): StreamedResponse
    {
        return $this->downloadInstant('pdf');
    }

    public function downloadInstantDxf(): StreamedResponse
    {
        return $this->downloadInstant('dxf');
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Dieline saved';
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->prepareDielineData($data);
    }

    public function getTitle(): string|Htmlable
    {
        return $this->record->name;
    }

    protected function hasFullWidthFormActions(): bool
    {
        return false;
    }
}
