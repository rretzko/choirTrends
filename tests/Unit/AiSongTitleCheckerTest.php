<?php

declare(strict_types=1);

use App\Services\AiSongTitleChecker;

it('accepts single pieces, including the catalog\'s existing title styles', function (string $title) {
    expect((new AiSongTitleChecker)->isSinglePiece($title))->toBeTrue();
})->with([
    'plain' => 'Sure on This Shining Night',
    'apostrophe' => "Black Is the Color of My True Love's Hair",
    'translation in parentheses' => 'Bogoroditse Devo (Ave Maria)',
    'from a larger work' => 'Libera Me (from Requiem, Op. 48)',
    'movement with colon' => 'Chorus: Glory to God',
    'unspaced medley slash' => 'Let It Snow/Winter Wonderland',
    'hyphenated title' => 'Dirait-on',
    'opus with one comma' => 'A Ceremony of Carols, Op. 28 - 2. Wolcum Yole!',
    'song in the title' => 'Earth Song',
    'fanfare for orchestra' => 'Lightspeed: A Fanfare for Orchestra',
    'exclamation' => 'Hold On!',
    'set performed as a unit' => 'Five Hebrew Love Songs',
]);

it('rejects collections, alternatives and notes', function (string $title) {
    expect((new AiSongTitleChecker)->isSinglePiece($title))->toBeFalse();
})->with([
    'collection for an ensemble' => 'Simply SSA: Four Songs for Treble Chorus',
    'spaced slash alternatives' => 'The Last Words of Copernicus / Sacred Harp: Idumea',
    'settings note' => 'Simple Gifts / Appalachian Spring suite settings',
    'suite and tune notes' => 'Appalachian Suite / Simple Gifts (Shaker tune)',
    'list of movements' => "Old American Songs (Choral Suite) - Simple Gifts, Ching-A-Ring Chaw, The Boatmen's Dance",
    'for choir suffix' => 'Jasmine (Mo Li Hua) for Choir',
    'for mixed voices suffix' => 'Shenandoah for mixed voices',
    'various versions' => 'Shenandoah (various versions)',
    'arrangement note' => 'Wayfaring Stranger (SATB arrangement)',
    'example list' => 'Spirituals, e.g. Ride the Chariot',
    'empty' => '',
    'whitespace' => '   ',
]);
