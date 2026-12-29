<?php

declare(strict_types=1);

namespace App\Livewire\Programs;

use App\Enums\AuthorshipType;
use App\Enums\DifficultyLevel;
use App\Enums\EnsembleType;
use App\Enums\SongTitleOrigin;
use App\Enums\VideoVisibility;
use App\Models\Artist;
use App\Models\DigitalProgram;
use App\Models\Ensemble;
use App\Models\Program;
use App\Models\School;
use App\Models\SongTitle;
use App\Models\SongTitleDifficultyObservation;
use App\Models\SongTitleTag;
use App\Models\UserSongFile;
use App\Models\UserSongLyrics;
use App\Services\ArtistNameParser;
use App\Services\SongTitleUserDataService;
use App\Services\YouTubeUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Mews\Purifier\Facades\Purifier;

class Edit extends Component
{
    use WithFileUploads;

    public Program $program;

    public string $eventName = '';

    public string $eventDate = '';

    public string $directorName = '';

    public string $schoolName = '';

    public bool $schoolEditable = true;

    /** @var TemporaryUploadedFile|null */
    public $programVideo;

    public string $programVideoVisibility = 'Private';

    public bool $hasProgramVideo = false;

    public ?string $programYoutubeUrl = null;

    public string $programYoutubeUrlInput = '';

    /** @var array<int, array{id: int|null, name: string, director: string, type: string, editable: bool, songs: list<array{songTitleId: int|null, title: string, titleEditable: bool, composer: string, composerEditable: bool, arranger: string, arrangerEditable: bool, composerId: int|null, arrangerId: int|null, sortOrder: int, notes: string, videoPath: string|null, videoVisibility: string, youtubeUrl: string|null, hasLyrics: bool, hasSheetMusic: bool, difficulty: string, tags: list<array{id: int, tag: string, mine: bool}>, newTag: string}>}> */
    public array $ensembles = [];

    public function mount(Program $program): void
    {
        abort_unless($program->user_id === auth()->id(), 403);

        $this->program = $program->load(['school', 'songTitles.composer', 'songTitles.arranger']);

        $this->eventName = $program->event_name;
        $this->eventDate = Carbon::parse($program->event_date)->format('Y-m-d');
        $this->directorName = $program->director_name ?? '';
        $this->schoolName = $program->school->school_name ?? '';

        $this->hasProgramVideo = $program->hasVideo();
        $this->programVideoVisibility = $program->video_visibility instanceof VideoVisibility
            ? $program->video_visibility->value
            : 'Private';
        $this->programYoutubeUrl = $program->youtube_url;
        $this->programYoutubeUrlInput = $program->youtube_url ?? '';

        $this->computeEditability();
    }

    public function addEnsemble(): void
    {
        $this->ensembles[] = [
            'id' => null,
            'name' => '',
            'director' => $this->directorName,
            'type' => EnsembleType::Unknown->value,
            'editable' => true,
            'songs' => [
                $this->newSongRow(1),
            ],
        ];
    }

    /**
     * @return array{songTitleId: int|null, title: string, titleEditable: bool, composer: string, composerEditable: bool, arranger: string, arrangerEditable: bool, composerId: int|null, arrangerId: int|null, sortOrder: int, notes: string, videoPath: string|null, videoVisibility: string, youtubeUrl: string|null, hasLyrics: bool, hasSheetMusic: bool, difficulty: string, tags: list<array{id: int, tag: string, mine: bool}>, newTag: string}
     */
    private function newSongRow(int $sortOrder): array
    {
        return [
            'songTitleId' => null,
            'title' => '',
            'titleEditable' => true,
            'composer' => '',
            'composerEditable' => true,
            'arranger' => '',
            'arrangerEditable' => true,
            'composerId' => null,
            'arrangerId' => null,
            'sortOrder' => $sortOrder,
            'notes' => '',
            'videoPath' => null,
            'videoVisibility' => 'Private',
            'youtubeUrl' => null,
            'hasLyrics' => false,
            'hasSheetMusic' => false,
            'difficulty' => '',
            'tags' => [],
            'newTag' => '',
        ];
    }

    public function moveEnsembleUp(int $index): void
    {
        if ($index <= 0) {
            return;
        }

        [$this->ensembles[$index - 1], $this->ensembles[$index]] = [$this->ensembles[$index], $this->ensembles[$index - 1]];
        $this->ensembles = array_values($this->ensembles);
    }

    public function moveEnsembleDown(int $index): void
    {
        if ($index >= count($this->ensembles) - 1) {
            return;
        }

        [$this->ensembles[$index], $this->ensembles[$index + 1]] = [$this->ensembles[$index + 1], $this->ensembles[$index]];
        $this->ensembles = array_values($this->ensembles);
    }

    public function removeEnsemble(int $index): void
    {
        unset($this->ensembles[$index]);
        $this->ensembles = array_values($this->ensembles);
    }

    public function addSong(int $ensembleIndex): void
    {
        $maxSortOrder = max(array_column($this->ensembles[$ensembleIndex]['songs'], 'sortOrder') ?: [0]);

        $this->ensembles[$ensembleIndex]['songs'][] = $this->newSongRow($maxSortOrder + 1);
    }

    public function removeSong(int $ensembleIndex, int $songIndex): void
    {
        unset($this->ensembles[$ensembleIndex]['songs'][$songIndex]);
        $this->ensembles[$ensembleIndex]['songs'] = array_values($this->ensembles[$ensembleIndex]['songs']);
    }

    public function setDifficulty(int $ensembleIndex, int $songIndex, string $value): void
    {
        $songTitleId = $this->ensembles[$ensembleIndex]['songs'][$songIndex]['songTitleId'] ?? null;
        $songTitle = $songTitleId ? SongTitle::find($songTitleId) : null;

        if (! $songTitle) {
            return;
        }

        $level = $value !== '' ? DifficultyLevel::from($value) : null;

        (new SongTitleUserDataService)->setDifficulty($songTitle, $level, auth()->id());

        $this->ensembles[$ensembleIndex]['songs'][$songIndex]['difficulty'] = $level->value ?? '';
    }

    public function addTag(int $ensembleIndex, int $songIndex): void
    {
        $songTitleId = $this->ensembles[$ensembleIndex]['songs'][$songIndex]['songTitleId'] ?? null;
        $raw = trim((string) ($this->ensembles[$ensembleIndex]['songs'][$songIndex]['newTag'] ?? ''));

        $this->ensembles[$ensembleIndex]['songs'][$songIndex]['newTag'] = '';

        $songTitle = $songTitleId ? SongTitle::find($songTitleId) : null;

        if (! $songTitle || $raw === '') {
            return;
        }

        (new SongTitleUserDataService)->addTag($songTitle, $raw, auth()->id());

        $this->refreshTags($ensembleIndex, $songIndex, $songTitle->id);
    }

    public function removeTag(int $ensembleIndex, int $songIndex, int $tagId): void
    {
        $songTitleId = $this->ensembles[$ensembleIndex]['songs'][$songIndex]['songTitleId'] ?? null;

        if (! $songTitleId) {
            return;
        }

        SongTitleTag::query()
            ->where('id', $tagId)
            ->where('song_title_id', $songTitleId)
            ->where('authorship_type', AuthorshipType::User)
            ->where('authorship_id', auth()->id())
            ->delete();

        $this->refreshTags($ensembleIndex, $songIndex, $songTitleId);
    }

    private function refreshTags(int $ensembleIndex, int $songIndex, int $songTitleId): void
    {
        $userId = auth()->id();

        $this->ensembles[$ensembleIndex]['songs'][$songIndex]['tags'] = SongTitleTag::query()
            ->where('song_title_id', $songTitleId)
            ->orderBy('tag')
            ->get()
            ->map(fn (SongTitleTag $tag) => [
                'id' => $tag->id,
                'tag' => $tag->tag,
                'mine' => $tag->authorship_type === AuthorshipType::User && $tag->authorship_id === $userId,
            ])
            ->values()
            ->all();
    }

    public function updatedProgramVideo(): void
    {
        $this->validate([
            'programVideo' => ['file', 'mimes:mp4,mov,avi,wmv', 'max:512000'],
        ]);

        $path = $this->programVideo->store('mp4s/programs');

        $this->program->update([
            'video_path' => $path,
            'video_visibility' => VideoVisibility::from($this->programVideoVisibility),
            'video_uploaded_at' => now(),
        ]);

        $this->hasProgramVideo = true;
        $this->programVideo = null;
    }

    public function removeProgramVideo(): void
    {
        if ($this->program->video_path) {
            Storage::delete($this->program->video_path);
        }

        $this->program->update([
            'video_path' => null,
            'video_visibility' => $this->programYoutubeUrl !== null ? $this->program->video_visibility : null,
            'video_uploaded_at' => null,
        ]);

        $this->hasProgramVideo = false;

        if ($this->programYoutubeUrl === null) {
            $this->programVideoVisibility = VideoVisibility::Private->value;
        }
    }

    public function saveProgramYouTubeUrl(): void
    {
        $this->validate(
            ['programYoutubeUrlInput' => ['required', 'string', 'max:2048', YouTubeUrl::rule()]],
            ['programYoutubeUrlInput.required' => __('Paste a YouTube link first.')],
        );

        $normalized = YouTubeUrl::normalize($this->programYoutubeUrlInput);

        $this->program->update([
            'youtube_url' => $normalized,
            'video_visibility' => VideoVisibility::from($this->programVideoVisibility),
        ]);

        $this->programYoutubeUrl = $normalized;
        $this->programYoutubeUrlInput = (string) $normalized;
    }

    public function removeProgramYouTubeUrl(): void
    {
        $this->program->update([
            'youtube_url' => null,
            'video_visibility' => $this->hasProgramVideo ? $this->program->video_visibility : null,
        ]);

        $this->programYoutubeUrl = null;
        $this->programYoutubeUrlInput = '';

        if (! $this->hasProgramVideo) {
            $this->programVideoVisibility = VideoVisibility::Private->value;
        }

        $this->resetErrorBag('programYoutubeUrlInput');
    }

    public function toggleProgramVideoVisibility(): void
    {
        $newVisibility = $this->program->video_visibility === VideoVisibility::Public
            ? VideoVisibility::Private
            : VideoVisibility::Public;

        $this->program->update(['video_visibility' => $newVisibility]);
        $this->programVideoVisibility = $newVisibility->value;
    }

    #[On('song-media-updated')]
    public function refreshSongMedia(int $songTitleId): void
    {
        /** @var object{video_path: string|null, video_visibility: string|null, youtube_url: string|null}|null $pivot */
        $pivot = $this->program->songTitles()
            ->wherePivot('song_title_id', $songTitleId)
            ->first()
            ?->pivot;

        if (! $pivot) {
            return;
        }

        $hasLyrics = UserSongLyrics::query()
            ->where('user_id', $this->program->user_id)
            ->where('song_title_id', $songTitleId)
            ->exists();

        $hasSheetMusic = UserSongFile::query()
            ->where('user_id', $this->program->user_id)
            ->where('song_title_id', $songTitleId)
            ->where('type', 'sheet_music')
            ->exists();

        foreach ($this->ensembles as $eIndex => $ensemble) {
            foreach ($ensemble['songs'] as $sIndex => $song) {
                if (($song['songTitleId'] ?? null) === $songTitleId) {
                    $this->ensembles[$eIndex]['songs'][$sIndex]['videoPath'] = $pivot->video_path;
                    $this->ensembles[$eIndex]['songs'][$sIndex]['videoVisibility'] = $pivot->video_visibility ?? 'Private';
                    $this->ensembles[$eIndex]['songs'][$sIndex]['youtubeUrl'] = $pivot->youtube_url;
                    $this->ensembles[$eIndex]['songs'][$sIndex]['hasLyrics'] = $hasLyrics;
                    $this->ensembles[$eIndex]['songs'][$sIndex]['hasSheetMusic'] = $hasSheetMusic;
                }
            }
        }
    }

    public function save(): void
    {
        $this->validate([
            'eventName' => ['required', 'string', 'max:255'],
            'eventDate' => ['required', 'date'],
            'directorName' => ['required', 'string', 'max:255'],
            'schoolName' => ['required', 'string', 'max:255'],
            'ensembles.*.name' => ['nullable', 'string', 'max:255'],
            'ensembles.*.director' => ['nullable', 'string', 'max:255'],
            'ensembles.*.type' => ['required', 'string', 'in:'.implode(',', array_column(EnsembleType::cases(), 'value'))],
            'ensembles.*.songs.*.title' => ['required', 'string', 'max:255'],
            'ensembles.*.songs.*.composer' => ['nullable', 'string', 'max:255'],
            'ensembles.*.songs.*.arranger' => ['nullable', 'string', 'max:255'],
            'ensembles.*.songs.*.sortOrder' => ['required', 'integer', 'min:1'],
            'ensembles.*.songs.*.notes' => ['nullable', 'string', 'max:10000'],
        ]);

        $duplicate = Program::query()
            ->where('user_id', $this->program->user_id)
            ->where('event_name', $this->eventName)
            ->whereDate('event_date', $this->eventDate)
            ->where('id', '!=', $this->program->id)
            ->exists();

        if ($duplicate) {
            $this->addError('eventName', 'A program for this event already exists. Please use a different event name or date.');

            return;
        }

        DB::transaction(function (): void {
            $artistNameParser = new ArtistNameParser;

            /*
             * Everything in $this->ensembles comes back from the browser and can be changed there,
             * so ids, file paths and "editable" flags are only trusted when they match this program.
             */
            $storedSongs = $this->program->songTitles()->get();
            $originalEnsembleIds = $storedSongs->pluck('pivot.ensemble_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $storedArtistIds = $storedSongs->flatMap(fn (SongTitle $songTitle) => [$songTitle->composer_id, $songTitle->arranger_id])->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $storedVideoUploads = $storedSongs
                ->filter(fn (SongTitle $songTitle) => $songTitle->pivot->video_path !== null)
                ->mapWithKeys(fn (SongTitle $songTitle) => [$songTitle->pivot->video_path => $songTitle->pivot->video_uploaded_at])
                ->all();

            // Update program-level fields (always editable)
            $this->program->event_name = $this->eventName;
            $this->program->event_date = $this->eventDate;
            $this->program->director_name = $this->directorName;

            // Update school if editable and changed
            if ($this->isSchoolEditable() && $this->schoolName !== $this->program->school->school_name) {
                $school = School::firstOrCreate(['school_name' => $this->schoolName]);
                $this->program->school_id = $school->id;
                auth()->user()->schools()->syncWithoutDetaching([$school->id]);
            }

            $this->program->save();

            // Rebuild song title attachments
            $songTitleAttachments = [];

            foreach ($this->ensembles as $ensembleSortOrder => $ensembleData) {
                $ensemble = null;

                $ensembleEditable = false;

                if (! empty($ensembleData['name'])) {
                    $ensemble = $this->allowedEnsemble($ensembleData['id'] ?? null, $originalEnsembleIds);

                    if ($ensemble) {
                        $ensembleEditable = ! $this->isEnsembleUsedByOtherDirectors($ensemble);

                        if ($ensembleEditable && $ensemble->ensemble_name !== $ensembleData['name']) {
                            // If an ensemble with the new name already exists for this school, reuse it
                            $existing = Ensemble::where('school_id', $this->program->school_id)
                                ->where('ensemble_name', $ensembleData['name'])
                                ->first();
                            $ensemble = $existing ?? tap($ensemble, fn (Ensemble $e) => $e->update(['ensemble_name' => $ensembleData['name']]));
                        }
                    } else {
                        $ensemble = Ensemble::firstOrCreate([
                            'school_id' => $this->program->school_id,
                            'ensemble_name' => $ensembleData['name'],
                        ]);
                        $ensembleEditable = ! $this->isEnsembleUsedByOtherDirectors($ensemble);
                    }
                }

                if ($ensemble && $ensembleEditable) {
                    $newType = EnsembleType::tryFrom($ensembleData['type'] ?? '') ?? EnsembleType::Unknown;
                    if ($ensemble->type !== $newType) {
                        $ensemble->update(['type' => $newType]);
                    }
                }

                foreach ($ensembleData['songs'] as $songData) {
                    if (empty($songData['title'])) {
                        continue;
                    }

                    $composerId = null;
                    if (! empty($songData['composer'])) {
                        if ($songData['composerEditable'] || ! in_array((int) ($songData['composerId'] ?? 0), $storedArtistIds, true)) {
                            $composerParsed = $artistNameParser->parse($songData['composer']);
                            $composer = Artist::firstOrCreate(
                                ['artist_name' => $composerParsed['artist_name']],
                                $composerParsed
                            );
                            $composerId = $composer->id;
                        } else {
                            $composerId = (int) $songData['composerId'];
                        }
                    }

                    $arrangerId = null;
                    if (! empty($songData['arranger'])) {
                        if ($songData['arrangerEditable'] || ! in_array((int) ($songData['arrangerId'] ?? 0), $storedArtistIds, true)) {
                            $arrangerParsed = $artistNameParser->parse($songData['arranger']);
                            $arranger = Artist::firstOrCreate(
                                ['artist_name' => $arrangerParsed['artist_name']],
                                $arrangerParsed
                            );
                            $arrangerId = $arranger->id;
                        } else {
                            $arrangerId = (int) $songData['arrangerId'];
                        }
                    }

                    $songTitle = SongTitle::firstOrCreate([
                        'song_title' => $songData['title'],
                        'composer_id' => $composerId,
                        'arranger_id' => $arrangerId,
                    ]);

                    if ($songTitle->origin !== SongTitleOrigin::Performed) {
                        $songTitle->update(['origin' => SongTitleOrigin::Performed]);
                    }

                    $notes = trim((string) ($songData['notes'] ?? ''));
                    $videoPath = $songData['videoPath'] ?? null;
                    $videoPath = is_string($videoPath) && array_key_exists($videoPath, $storedVideoUploads) ? $videoPath : null;

                    $songTitleAttachments[$songTitle->id] = [
                        'ensemble_id' => $ensemble?->id,
                        'sort_order' => (int) $songData['sortOrder'],
                        'ensemble_sort_order' => $ensembleSortOrder + 1,
                        'notes' => $notes !== '' ? Purifier::clean($notes, 'program_notes') : null,
                        'ensemble_director' => ! empty($ensembleData['director']) ? $ensembleData['director'] : null,
                        'video_path' => $videoPath,
                        'video_visibility' => $videoPath || ($songData['youtubeUrl'] ?? null) ? $this->videoVisibilityValue($songData['videoVisibility'] ?? null) : null,
                        'video_uploaded_at' => $videoPath ? ($storedVideoUploads[$videoPath] ?? now()) : null,
                        'youtube_url' => YouTubeUrl::normalize($songData['youtubeUrl'] ?? null),
                    ];
                }
            }

            $this->program->songTitles()->sync($songTitleAttachments);
        });

        session()->flash('success', 'Program updated successfully!');
        $this->redirectRoute('programs.index');
    }

    public function render(): View
    {
        $digitalProgram = DigitalProgram::where('program_id', $this->program->id)
            ->where('user_id', auth()->id())
            ->first();

        return view('livewire.programs.edit', ['digitalProgram' => $digitalProgram])
            ->layout('components.layouts.app', ['title' => __('Edit Program')]);
    }

    /**
     * School: editable when no other user's programs reference this school.
     */
    private function isSchoolEditable(): bool
    {
        return ! Program::query()
            ->where('school_id', $this->program->school_id)
            ->where('user_id', '!=', $this->program->user_id)
            ->exists();
    }

    /**
     * Ensemble: renaming it would change another director's programs when they link songs to it.
     */
    private function isEnsembleUsedByOtherDirectors(Ensemble $ensemble): bool
    {
        return DB::table('program_song_title')
            ->join('programs', 'programs.id', '=', 'program_song_title.program_id')
            ->where('program_song_title.ensemble_id', $ensemble->id)
            ->where('programs.user_id', '!=', $this->program->user_id)
            ->exists();
    }

    /**
     * An ensemble id from the form, accepted only if it was already in this program or belongs to its school.
     *
     * @param  list<int>  $originalEnsembleIds
     */
    private function allowedEnsemble(mixed $ensembleId, array $originalEnsembleIds): ?Ensemble
    {
        if (! is_numeric($ensembleId)) {
            return null;
        }

        $ensemble = Ensemble::find((int) $ensembleId);

        if ($ensemble === null) {
            return null;
        }

        return in_array($ensemble->id, $originalEnsembleIds, true) || $ensemble->school_id === $this->program->school_id
            ? $ensemble
            : null;
    }

    private function videoVisibilityValue(mixed $value): string
    {
        return VideoVisibility::tryFrom(is_string($value) ? $value : '')->value ?? VideoVisibility::Private->value;
    }

    private function computeEditability(): void
    {
        $userId = $this->program->user_id;

        $this->schoolEditable = $this->isSchoolEditable();

        // Group songs by ensemble, ordered by ensemble_sort_order
        $songsByEnsemble = $this->program->songTitles
            ->sortBy('pivot.ensemble_sort_order')
            ->groupBy('pivot.ensemble_id');

        $songTitleIds = $this->program->songTitles->pluck('id')->all();

        $lyricsSongIds = UserSongLyrics::query()
            ->where('user_id', $userId)
            ->whereIn('song_title_id', $songTitleIds)
            ->pluck('song_title_id')
            ->all();

        $lyricsSongIds = array_flip($lyricsSongIds);

        $sheetMusicSongIds = UserSongFile::query()
            ->where('user_id', $userId)
            ->where('type', 'sheet_music')
            ->whereIn('song_title_id', $songTitleIds)
            ->pluck('song_title_id')
            ->all();

        $sheetMusicSongIds = array_flip($sheetMusicSongIds);

        $myDifficultyBySongTitle = SongTitleDifficultyObservation::query()
            ->where('authorship_type', AuthorshipType::User)
            ->where('authorship_id', $userId)
            ->whereIn('song_title_id', $songTitleIds)
            ->get()
            ->groupBy('song_title_id')
            ->map(fn ($observations) => $observations->first()->difficulty_label->value);

        $tagsBySongTitle = SongTitleTag::query()
            ->whereIn('song_title_id', $songTitleIds)
            ->orderBy('tag')
            ->get()
            ->groupBy('song_title_id')
            ->map(fn ($tags) => $tags->map(fn (SongTitleTag $tag) => [
                'id' => $tag->id,
                'tag' => $tag->tag,
                'mine' => $tag->authorship_type === AuthorshipType::User && $tag->authorship_id === $userId,
            ])->values()->all());

        $this->ensembles = [];

        foreach ($songsByEnsemble as $ensembleId => $songs) {
            $ensemble = $ensembleId ? Ensemble::find($ensembleId) : null;

            // Ensemble: editable when no other user's programs link songs to this ensemble
            $ensembleEditable = $ensemble === null || ! $this->isEnsembleUsedByOtherDirectors($ensemble);

            $songsArray = [];

            /** @var SongTitle $songTitle */
            foreach ($songs as $songTitle) {
                // Song title: editable when no other user's programs reference this song_title_id
                $titleEditable = ! DB::table('program_song_title')
                    ->join('programs', 'programs.id', '=', 'program_song_title.program_id')
                    ->where('program_song_title.song_title_id', $songTitle->id)
                    ->where('programs.user_id', '!=', $userId)
                    ->exists();

                // Composer: editable when no other user's programs reference this artist
                $composerEditable = true;
                if ($songTitle->composer_id) {
                    $composerEditable = ! SongTitle::query()
                        ->where('composer_id', $songTitle->composer_id)
                        ->whereHas('programs', fn ($q) => $q->where('user_id', '!=', $userId))
                        ->exists();
                }

                // Arranger: editable when no other user's programs reference this artist
                $arrangerEditable = true;
                if ($songTitle->arranger_id) {
                    $arrangerEditable = ! SongTitle::query()
                        ->where('arranger_id', $songTitle->arranger_id)
                        ->whereHas('programs', fn ($q) => $q->where('user_id', '!=', $userId))
                        ->exists();
                }

                /** @var object{sort_order: int, video_path: string|null, video_visibility: string|null, youtube_url: string|null, notes: string|null, ensemble_director: string|null} $pivot */
                $pivot = $songTitle->pivot;

                $songsArray[] = [
                    'songTitleId' => $songTitle->id,
                    'title' => $songTitle->song_title,
                    'titleEditable' => $titleEditable,
                    'composer' => $songTitle->composer->artist_name ?? '',
                    'composerEditable' => $composerEditable,
                    'arranger' => $songTitle->arranger->artist_name ?? '',
                    'arrangerEditable' => $arrangerEditable,
                    'composerId' => $songTitle->composer_id,
                    'arrangerId' => $songTitle->arranger_id,
                    'sortOrder' => $pivot->sort_order ?? 0,
                    'notes' => $pivot->notes ?? '',
                    'videoPath' => $pivot->video_path,
                    'videoVisibility' => $pivot->video_visibility ?? 'Private',
                    'youtubeUrl' => $pivot->youtube_url,
                    'hasLyrics' => isset($lyricsSongIds[$songTitle->id]),
                    'hasSheetMusic' => isset($sheetMusicSongIds[$songTitle->id]),
                    'difficulty' => $myDifficultyBySongTitle[$songTitle->id] ?? '',
                    'tags' => $tagsBySongTitle[$songTitle->id] ?? [],
                    'newTag' => '',
                ];
            }

            // Denormalized across songs — pick the first non-null value.
            $ensembleDirector = $songs
                ->pluck('pivot.ensemble_director')
                ->filter()
                ->first() ?? '';

            $this->ensembles[] = [
                'id' => $ensemble?->id,
                'name' => $ensemble->ensemble_name ?? '',
                'director' => $ensembleDirector,
                'type' => $ensemble->type->value ?? EnsembleType::Unknown->value,
                'editable' => $ensembleEditable,
                'songs' => $songsArray,
            ];
        }
    }
}
