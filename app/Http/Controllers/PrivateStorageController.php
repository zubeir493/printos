<?php

namespace App\Http\Controllers;

use App\Support\InventoryItemMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PrivateStorageController extends Controller
{
    public function show(Request $request, string $disk, string $path): StreamedResponse
    {
        $path = ltrim($path, '/');
        $allowedDisks = array_unique(array_filter([
            config('filesystems.private_disk'),
            's3',
            'b2',
        ]));
        $allowLocalInventoryMedia = $disk === 'local'
            && str_starts_with($path, InventoryItemMedia::DIRECTORY.'/')
            && ! str_contains($path, '..');

        abort_unless(in_array($disk, $allowedDisks, true) || $allowLocalInventoryMedia, 404);

        $storage = Storage::disk($disk);

        try {
            $stream = $storage->readStream($path);
        } catch (Throwable $e) {
            throw new RuntimeException('Private storage file could not be read: '.$e->getMessage(), 0, $e);
        }

        abort_if($stream === false, 404);

        $name = basename((string) $request->query('name', basename($path)));
        $disposition = $request->query('disposition') === 'attachment' ? 'attachment' : 'inline';
        $mimeType = $this->mimeTypeFromPath($path);

        $isCacheableInventoryThumbnail = $disposition === 'inline'
            && str_starts_with($path, InventoryItemMedia::DIRECTORY.'/');

        return response()->stream(function () use ($stream): void {
            fpassthru($stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, array_filter([
            'Content-Type' => $mimeType,
            'Content-Disposition' => (new ResponseHeaderBag)->makeDisposition($disposition, $name, $this->fallbackName($name)),
            'Cache-Control' => $isCacheableInventoryThumbnail ? 'private, max-age=1800' : 'private, max-age=0, no-store',
        ]));
    }

    private function fallbackName(string $name): string
    {
        $filename = (string) Str::of(pathinfo($name, PATHINFO_FILENAME))
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9._-]+/', '-')
            ->trim('-._');

        $extension = (string) Str::of(pathinfo($name, PATHINFO_EXTENSION))
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9]+/', '');

        if ($filename === '') {
            $filename = 'download';
        }

        return $extension === '' ? $filename : "{$filename}.{$extension}";
    }

    private function mimeTypeFromPath(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'tif', 'tiff' => 'image/tiff',
            'csv' => 'text/csv',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };
    }
}
