<?php

namespace App\Filament\Imports;

use App\Models\InventoryItem;
use App\Models\User;
use App\Support\InventoryItemMedia;
use App\Support\Permissions;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Forms\Components\FileUpload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use ZipArchive;

class InventoryItemImporter extends Importer
{
    protected static ?string $model = InventoryItem::class;

    private const int MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** @var array<string, array{exact: array<string, string>, basename: array<string, string>}> */
    private static array $zipEntriesCache = [];

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name')
                ->guess(['name', 'item_name', 'item name'])
                ->example('Miller Spare Part 0001')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255']),
            ImportColumn::make('image')
                ->guess(['image', 'photo', 'thumbnail', 'image_file'])
                ->example('photos/photo_1@14-12-2026_14-57-46.jpg')
                ->fillRecordUsing(fn (): null => null)
                ->rules(['nullable', 'string', 'max:500']),
            ImportColumn::make('sku')
                ->label('SKU')
                ->guess(['sku', 'item_sku'])
                ->example('MSP-0001')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255']),
            ImportColumn::make('unit')
                ->label('Base Unit')
                ->guess(['unit', 'base_unit', 'base unit'])
                ->example('piece')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255']),
            ImportColumn::make('average_cost')
                ->guess(['average_cost', 'average cost', 'cost'])
                ->example('0')
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->fillRecordUsing(function (InventoryItem $record, ?float $state): void {
                    if ($state !== null) {
                        $record->average_cost = $state;
                    } elseif (! $record->exists) {
                        $record->average_cost = 0;
                    }
                })
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('low_stock_threshold')
                ->guess(['low_stock_threshold', 'minimum_stock_level', 'min_stock'])
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('purchase_unit')
                ->guess(['purchase_unit', 'purchase unit'])
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('conversion_factor')
                ->guess(['conversion_factor', 'conversion factor'])
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0.000001']),
            ImportColumn::make('type')
                ->guess(['type', 'item_type'])
                ->example('spare_parts')
                ->requiredMapping()
                ->castStateUsing(fn (?string $state): ?string => self::normalizeType($state))
                ->rules(['required', Rule::in(['raw_material', 'finished_good', 'tools', 'spare_parts', 'wip'])]),
            ImportColumn::make('category')
                ->guess(['category'])
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('is_sellable')
                ->guess(['is_sellable', 'sellable'])
                ->example('0')
                ->boolean()
                ->fillRecordUsing(function (InventoryItem $record, mixed $state): void {
                    if ($state !== null) {
                        $record->is_sellable = (bool) $state;
                    } elseif (! $record->exists) {
                        $record->is_sellable = false;
                    }
                })
                ->rules(['nullable', 'boolean']),
            ImportColumn::make('price')
                ->guess(['price', 'selling_price'])
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('gsm')
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('width')
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('height')
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0']),
            ImportColumn::make('default_waste_percent')
                ->numeric()
                ->castStateUsing(fn (mixed $state): ?float => filled($state) ? (float) $state : null)
                ->rules(['nullable', 'numeric', 'min:0', 'max:100']),
        ];
    }

    public static function getOptionsFormComponents(): array
    {
        return [
            FileUpload::make('images_archive')
                ->label('Item images archive (.zip, optional)')
                ->helperText('Optional ZIP containing images referenced by the CSV Image column (for example: photo_1.jpg or photos/photo_1.jpg).')
                ->disk('local')
                ->directory('imports/item-images')
                ->visibility('private')
                ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed', 'application/x-zip'])
                ->maxSize(102400),
        ];
    }

    public function resolveRecord(): InventoryItem
    {
        $sku = trim((string) ($this->data['sku'] ?? ''));

        return InventoryItem::query()->firstOrNew([
            'sku' => $sku,
        ]);
    }

    protected function beforeSave(): void
    {
        $actor = $this->import->user instanceof User ? $this->import->user : auth()->user();

        if (! $actor instanceof User) {
            throw new AuthorizationException('Authentication is required to import inventory items.');
        }

        $ability = $this->record->exists ? 'update' : 'create';
        $allowed = Permissions::allows('inventory-items', $ability, null, $actor)
            && Permissions::allows('inventory-items', 'import', null, $actor);

        if (! $allowed) {
            throw new AuthorizationException('You are not authorized to import inventory items.');
        }

        $rawImage = trim((string) ($this->data['image'] ?? ''));

        if ($rawImage !== '') {
            $this->record->image = $this->resolveAndStoreImage($rawImage);
        }
    }

    /** @param array<string, mixed> $options */
    public static function cleanup(Import $import, array $options = []): void
    {
        $archive = self::extractArchivePathOption($options);

        if ($archive !== null) {
            unset(self::$zipEntriesCache[$archive]);

            if (str_starts_with($archive, 'imports/item-images/')) {
                Storage::disk('local')->delete($archive);
            }
        }
    }

    public function getJobConnection(): ?string
    {
        return 'sync';
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Your inventory item import has completed and '.Number::format($import->successful_rows).' '.str('row')->plural($import->successful_rows).' imported.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to import.';
        }

        return $body;
    }

    private static function normalizeType(?string $state): ?string
    {
        if ($state === null) {
            return null;
        }

        $normalized = str_replace(['-', ' '], '_', strtolower(trim($state)));

        return match ($normalized) {
            'spare_part', 'spare_parts', 'sparepart', 'spareparts' => 'spare_parts',
            'tool', 'tools' => 'tools',
            'raw_material', 'raw_materials' => 'raw_material',
            'finished_good', 'finished_goods' => 'finished_good',
            default => $normalized,
        };
    }

    private function resolveAndStoreImage(string $rawImage): string
    {
        $archiveRelativePath = self::extractArchivePathOption($this->options);

        if ($archiveRelativePath !== null) {
            return $this->storeImageFromZip($archiveRelativePath, $rawImage);
        }

        $directory = isset($this->options['images_directory']) && is_string($this->options['images_directory'])
            ? trim($this->options['images_directory'])
            : '';

        if ($directory !== '') {
            return $this->storeImageFromDirectory($directory, $rawImage);
        }

        if (filter_var($rawImage, FILTER_VALIDATE_URL) !== false) {
            return $rawImage;
        }

        $normalized = ltrim(str_replace('\\', '/', $rawImage), '/');

        if (str_starts_with($normalized, InventoryItemMedia::DIRECTORY.'/')
            && ! str_contains($normalized, '..')
            && Storage::disk(InventoryItemMedia::diskName())->exists($normalized)) {
            return $normalized;
        }

        throw new RowImportFailedException("Image '{$rawImage}' could not be resolved. Upload the images ZIP archive or reference an already stored inventory image.");
    }

    private function storeImageFromZip(string $archiveRelativePath, string $rawImage): string
    {
        $disk = Storage::disk('local');

        if (! $disk->exists($archiveRelativePath)) {
            throw new RowImportFailedException('The uploaded images ZIP archive could not be found.');
        }

        $fullArchivePath = $disk->path($archiveRelativePath);
        $entryName = $this->findZipEntry($fullArchivePath, $archiveRelativePath, $rawImage);

        if ($entryName === null) {
            throw new RowImportFailedException("Image '{$rawImage}' was not found inside the uploaded ZIP archive.");
        }

        $zip = new ZipArchive;

        if ($zip->open($fullArchivePath) !== true) {
            throw new RowImportFailedException('Could not read the uploaded images ZIP archive.');
        }

        try {
            $stat = $zip->statName($entryName);

            if ($stat === false || ($stat['size'] ?? 0) > self::MAX_IMAGE_BYTES) {
                throw new RowImportFailedException("Image '{$rawImage}' exceeds the 5 MB limit.");
            }

            $contents = $zip->getFromName($entryName);
        } finally {
            $zip->close();
        }

        if (! is_string($contents) || $contents === '') {
            throw new RowImportFailedException("Image '{$rawImage}' inside the ZIP archive is empty or unreadable.");
        }

        return $this->validateAndStoreImageBytes($contents, $rawImage);
    }

    private function storeImageFromDirectory(string $directory, string $rawImage): string
    {
        $baseDir = realpath($directory);

        if ($baseDir === false || ! is_dir($baseDir)) {
            throw new RowImportFailedException('Configured images directory does not exist.');
        }

        $relative = ltrim(str_replace('\\', '/', $rawImage), '/');

        if (str_contains($relative, '..')) {
            throw new RowImportFailedException("Invalid image path '{$rawImage}'.");
        }

        $candidate = realpath($baseDir.DIRECTORY_SEPARATOR.$relative);

        if ($candidate === false || ! is_file($candidate)) {
            $candidate = realpath($baseDir.DIRECTORY_SEPARATOR.basename($relative));
        }

        if ($candidate === false || ! is_file($candidate) || ! str_starts_with(Str::lower($candidate), Str::lower($baseDir))) {
            throw new RowImportFailedException("Image '{$rawImage}' was not found in the local images directory.");
        }

        if ((filesize($candidate) ?: 0) > self::MAX_IMAGE_BYTES) {
            throw new RowImportFailedException("Image '{$rawImage}' exceeds the 5 MB limit.");
        }

        $contents = file_get_contents($candidate);

        if (! is_string($contents) || $contents === '') {
            throw new RowImportFailedException("Image '{$rawImage}' is empty or unreadable.");
        }

        return $this->validateAndStoreImageBytes($contents, $rawImage);
    }

    private function validateAndStoreImageBytes(string $contents, string $rawImage): string
    {
        $info = @getimagesizefromstring($contents);

        $extension = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => throw new RowImportFailedException("Image '{$rawImage}' must be a valid JPEG, PNG, or WebP image."),
        };

        $hint = trim((string) ($this->record->sku ?: pathinfo($rawImage, PATHINFO_FILENAME)));

        return InventoryItemMedia::store($hint, $contents, $extension);
    }

    private function findZipEntry(string $fullArchivePath, string $cacheKey, string $rawImage): ?string
    {
        $normalized = ltrim(str_replace('\\', '/', $rawImage), './');

        if ($normalized === '' || str_contains($normalized, '..')) {
            return null;
        }

        if (! isset(self::$zipEntriesCache[$cacheKey])) {
            $zip = new ZipArchive;

            if ($zip->open($fullArchivePath) !== true) {
                throw new RowImportFailedException('Could not open the uploaded images ZIP archive.');
            }

            $exact = [];
            $basename = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);

                if (! is_string($name) || str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/')) {
                    continue;
                }

                $clean = ltrim(str_replace('\\', '/', $name), './');
                $exact[Str::lower($clean)] = $name;
                $basename[Str::lower(basename($clean))] = $name;
            }

            $zip->close();

            self::$zipEntriesCache[$cacheKey] = [
                'exact' => $exact,
                'basename' => $basename,
            ];
        }

        $index = self::$zipEntriesCache[$cacheKey];

        return $index['exact'][Str::lower($normalized)]
            ?? $index['basename'][Str::lower(basename($normalized))]
            ?? null;
    }

    /** @param array<string, mixed> $options */
    private static function extractArchivePathOption(array $options): ?string
    {
        $value = $options['images_archive'] ?? null;

        if (is_array($value)) {
            $value = reset($value) ?: null;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
