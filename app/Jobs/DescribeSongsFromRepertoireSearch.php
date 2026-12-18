<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\SongDescriptionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class DescribeSongsFromRepertoireSearch implements ShouldQueue
{
    use Queueable;

    public int $timeout = 120;

    public int $tries = 2;

    /**
     * @param  list<int>  $songTitleIds
     */
    public function __construct(
        public array $songTitleIds,
        public ?int $repertoireQueryId = null,
    ) {}

    public function handle(SongDescriptionService $service): void
    {
        $service->describeMissing($this->songTitleIds, $this->repertoireQueryId);
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error('DescribeSongsFromRepertoireSearch failed permanently', [
            'repertoire_query_id' => $this->repertoireQueryId,
            'song_title_ids' => $this->songTitleIds,
            'error' => $exception?->getMessage(),
        ]);
    }
}
