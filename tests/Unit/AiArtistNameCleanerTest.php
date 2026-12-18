<?php

declare(strict_types=1);

use App\Services\AiArtistNameCleaner;

it('keeps real names and the catalog\'s existing naming style', function (string $name) {
    expect((new AiArtistNameCleaner)->cleanName($name))->toBe($name);
})->with([
    'person' => 'Moses Hogan',
    'accented' => 'Gabriel Fauré',
    'particle' => 'Ludwig van Beethoven',
    'traditional with origin' => 'Traditional Appalachian folk hymn',
    'traditional' => 'Traditional',
    'slash collaboration' => 'Lennon/McCartney',
    'spaced slash' => 'Joseph Brackett / Aaron Copland',
    'ampersand pair' => 'Alice Parker & Robert Shaw',
    'anonymous' => 'Anonymous',
    'initials' => 'Larry G. Minton',
    'name starting with arr' => 'Arrigo Boito',
]);

it('drops placeholders and notes that are not a name', function (?string $name) {
    expect((new AiArtistNameCleaner)->cleanName($name))->toBeNull();
})->with([
    'various with examples' => 'Various (e.g., Robert DeCormier, Mack Wilberg, Mark Hayes)',
    'various with one example' => 'Various (e.g., James Erb)',
    'only a parenthetical note' => '(GIA SATB divisi setting)',
    'various' => 'Various',
    'various arrangers' => 'various arrangers',
    'unknown' => 'Unknown',
    'n/a' => 'N/A',
    'etc list' => 'Mark Hayes, etc.',
    'empty' => '',
    'whitespace' => '   ',
    'null' => null,
    'long description' => str_repeat('A very long description of a piece ', 4),
    'edition note' => 'Traditional, SATB divisi arrangement (publisher GIA)',
    'setting note' => 'GIA setting',
    'voicing only' => 'SSA',
    'example without various' => 'e.g. Henry Leck',
    'etc without comma' => 'Mark Hayes etc',
]);

it('tidies names that carry extra notes', function (string $name, string $expected) {
    expect((new AiArtistNameCleaner)->cleanName($name))->toBe($expected);
})->with([
    'parenthetical alias dropped' => ['Tabouret (Thoinot Arbeau)', 'Tabouret'],
    'publisher notes and alternatives' => ['Sandra Howard (Gentry); Brian D. Petersen (ArrangeMe) also available', 'Sandra Howard'],
    'unclosed parenthesis' => ['Kim André Arnesen (b. 1980', 'Kim André Arnesen'],
    'various segment dropped' => ['Jonathan Quilter / various', 'Jonathan Quilter'],
    'trad abbreviation' => ['Trad.', 'Traditional'],
    'trad with origin' => ['trad. Appalachian', 'Traditional Appalachian'],
    'bare trad' => ['trad', 'Traditional'],
    'trailing punctuation and spaces' => ['  Susan   LaBarr, ', 'Susan LaBarr'],
]);

it('moves an arranger out of the composer field', function (string $composer, ?string $arranger, ?string $expectedComposer, ?string $expectedArranger) {
    expect((new AiArtistNameCleaner)->clean($composer, $arranger))
        ->toBe(['composer' => $expectedComposer, 'arranger' => $expectedArranger]);
})->with([
    'comma arr with various' => ['trad., arr. Jonathan Quilter / various', null, 'Traditional', 'Jonathan Quilter'],
    'parenthetical arr' => ['Tabouret (arr. Larry G. Minton)', null, 'Tabouret', 'Larry G. Minton'],
    'keeps a real arranger already given' => ['Tabouret (arr. Larry G. Minton)', 'Larry G. Minton', 'Tabouret', 'Larry G. Minton'],
    'replaces a junk arranger' => ['Spiritual, arr. Moses Hogan', 'Various', 'Spiritual', 'Moses Hogan'],
    'arr only' => ['arr. Mark Brymer', null, null, 'Mark Brymer'],
]);

it('cleans the arranger field', function (?string $arranger, ?string $expected) {
    expect((new AiArtistNameCleaner)->clean('Irving Berlin', $arranger))
        ->toBe(['composer' => 'Irving Berlin', 'arranger' => $expected]);
})->with([
    'arr prefix' => ['arr. Philip Kern', 'Philip Kern'],
    'arranged by prefix' => ['Arranged by Philip Kern', 'Philip Kern'],
    'placeholder' => ['Various (e.g., Robert DeCormier)', null],
    'publisher note only' => ['(GIA SATB divisi setting)', null],
    'null' => [null, null],
    'real name' => ['Philip Kern', 'Philip Kern'],
]);
