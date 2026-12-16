<?php

namespace App\Support;

use App\Models\InventoryItem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Throwable;

class InventoryItemMedia
{
    public const string DIRECTORY = 'inventory/items';

    public static function diskName(): string
    {
        $disk = PrivateStorage::diskName();

        if (! in_array($disk, ['s3', 'b2'], true)) {
            return $disk;
        }

        if (filled(config("filesystems.disks.{$disk}.bucket")) && filled(config("filesystems.disks.{$disk}.key"))) {
            return $disk;
        }

        try {
            if (Storage::disk($disk)->getAdapter() instanceof LocalFilesystemAdapter) {
                return $disk;
            }
        } catch (Throwable) {
            // Fall back to local disk when cloud storage credentials are not configured.
        }

        return 'local';
    }

    public static function store(string $filenameHint, string $contents, string $extension): string
    {
        $extension = strtolower(ltrim($extension, '.'));
        $slug = Str::slug(pathinfo($filenameHint, PATHINFO_FILENAME));
        $slug = $slug !== '' ? Str::limit($slug, 80, '') : 'item';
        $hash = substr(sha1($contents), 0, 12);
        $path = self::DIRECTORY."/{$slug}-{$hash}.{$extension}";
        $disk = self::diskName();

        $storage = Storage::disk($disk);

        if (! $storage->exists($path) || $storage->size($path) !== strlen($contents)) {
            RequiredStorage::put($disk, $path, $contents, ['visibility' => 'private']);
        }

        return $path;
    }

    public static function delete(?string $path): void
    {
        if (blank($path)) {
            return;
        }

        $disk = self::diskName();

        try {
            Storage::disk($disk)->delete(ltrim($path, '/'));
        } catch (Throwable) {
            // Ignore cleanup failures for missing/unconfigured remote objects.
        }
    }

    public static function thumbnailUrl(InventoryItem $item): ?string
    {
        return self::url($item->image);
    }

    public static function url(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        if (filter_var($path, FILTER_VALIDATE_URL) !== false || str_starts_with($path, 'data:')) {
            return $path;
        }

        $disk = self::diskName();

        if ($disk === 'public') {
            return Storage::disk('public')->url(ltrim($path, '/'));
        }

        return PrivateStorage::url(
            $path,
            now()->addMinutes(config('filament.temporary_file_url_expiry_minutes', 30))->endOfHour(),
            $disk,
        );
    }

    public static function placeholderDataUri(): string
    {
        static $uri = null;

        if ($uri !== null) {
            return $uri;
        }

        $svg = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 80 80" fill="none">
  <rect width="80" height="80" rx="14" fill="#F3F4F6"/>
  <rect x="0.75" y="0.75" width="78.5" height="78.5" rx="13.25" stroke="#E5E7EB" stroke-width="1.5"/>
  <path d="M27 30a4 4 0 0 1 4-4h18a4 4 0 0 1 4 4v20a4 4 0 0 1-4 4H31a4 4 0 0 1-4-4V30Z" stroke="#9CA3AF" stroke-width="2" stroke-linejoin="round"/>
  <circle cx="34.5" cy="34.5" r="2.5" fill="#9CA3AF"/>
  <path d="m28 48 8.5-8.5a2 2 0 0 1 2.83 0L44 44.17l2.67-2.67a2 2 0 0 1 2.83 0L52 44" stroke="#9CA3AF" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
</svg>
SVG;

        return $uri = 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
