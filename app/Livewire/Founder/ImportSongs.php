<?php

declare(strict_types=1);

namespace App\Livewire\Founder;

use App\Livewire\Concerns\EnsuresFounder;
use App\Services\SongCsvImporter;
use App\Services\SongCsvImportRow;
use Illuminate\View\View;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\Response;

/**
 * Founder page to add songs to the catalog from a CSV: check the file first, then import the new songs.
 */
class ImportSongs extends Component
{
    use EnsuresFounder;
    use WithFileUploads;

    /** @var TemporaryUploadedFile|null */
    public $csvFile = null;

    /** @var list<array{line: int, title: string, composer: string, arranger: string, voicing: string, status: string, note: string, song_title_id: int|null}> */
    public array $report = [];

    public bool $imported = false;

    public function mount(): void
    {
        $this->authorizeFounder();
    }

    public function updatedCsvFile(): void
    {
        $this->report = [];
        $this->imported = false;
    }

    public function check(): void
    {
        $this->runImport(dryRun: true);
    }

    public function import(): void
    {
        $this->runImport(dryRun: false);
    }

    public function render(): View
    {
        $rows = collect($this->report);

        return view('livewire.founder.import-songs', [
            'counts' => [
                SongCsvImportRow::ADDED => $rows->where('status', SongCsvImportRow::ADDED)->count(),
                SongCsvImportRow::IN_CATALOG => $rows->where('status', SongCsvImportRow::IN_CATALOG)->count(),
                SongCsvImportRow::REPEATED => $rows->where('status', SongCsvImportRow::REPEATED)->count(),
                SongCsvImportRow::NEEDS_REVIEW => $rows->where('status', SongCsvImportRow::NEEDS_REVIEW)->count(),
            ],
            'groups' => $rows->groupBy('status'),
        ])->layout('components.layouts.app', ['title' => __('Import Songs')]);
    }

    private function runImport(bool $dryRun): void
    {
        $this->authorizeFounder();

        $this->validate([
            'csvFile' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ], [
            'csvFile.required' => __('Choose a CSV file first.'),
            'csvFile.mimes' => __('The file must be a CSV.'),
            'csvFile.max' => __('The file must be 2 MB or smaller.'),
        ]);

        try {
            $rows = app(SongCsvImporter::class)->run((string) $this->csvFile->get(), $dryRun);
        } catch (\InvalidArgumentException $exception) {
            $this->addError('csvFile', $exception->getMessage());
            $this->report = [];

            return;
        }

        $this->report = array_map(fn (SongCsvImportRow $row): array => $row->toArray(), $rows);
        $this->imported = ! $dryRun;
    }

    private function authorizeFounder(): void
    {
        abort_unless(auth()->user()?->isFounder(), Response::HTTP_FORBIDDEN);
    }
}
