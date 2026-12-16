<?php

namespace App\Jobs;

use App\Models\DielineImposition;
use App\Services\Dielines\DielineImpositionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class EstimateDielineImposition implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 45;

    public bool $failOnTimeout = true;

    /** @param array<string, mixed> $draftAttributes */
    public function __construct(
        public array $draftAttributes,
        public string $cacheKey,
        public int $searchMilliseconds,
    ) {
        $this->onQueue('dielines');
    }

    public function handle(DielineImpositionService $nesting): void
    {
        try {
            if (Cache::has($this->cacheKey)) {
                return;
            }

            $draft = new DielineImposition($this->draftAttributes);
            $layout = $nesting->nest($draft, $this->searchMilliseconds);

            Cache::put($this->cacheKey, [
                'status' => 'ready',
                'copies' => (int) $layout['copies'],
                'utilisation' => (float) $layout['utilisation'],
            ], now()->addMinutes(5));
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'does not fit')) {
                Cache::put($this->cacheKey, [
                    'status' => 'error',
                    'message' => 'No copies fit at 100% scale. Increase the sheet size or reduce the spacing.',
                ], now()->addMinutes(5));

                return;
            }

            report($exception);
        } finally {
            Cache::forget("{$this->cacheKey}:pending");
        }
    }

    public function failed(Throwable $exception): void
    {
        report($exception);
        Cache::forget("{$this->cacheKey}:pending");
    }
}
