<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Decides whether a title from the AI repertoire search names a single piece that may be added
 * to the catalog. The model sometimes writes a collection ("Simply SSA: Four Songs for Treble
 * Chorus"), alternatives ("The Last Words of Copernicus / Sacred Harp: Idumea") or notes
 * ("Simple Gifts / Appalachian Spring suite settings") instead.
 *
 * The catalog's own titles legitimately use parentheses (translations), colons (movements) and
 * unspaced slashes (medleys), so only patterns seen in AI output are rejected. Rejecting a real
 * piece only means it isn't added to the catalog; the director still sees the recommendation.
 */
class AiSongTitleChecker
{
    /**
     * Notes, placeholders or catalog words rather than part of a title.
     */
    private const NOTE_WORDS = '/\b(?:various|e\.g|etc|settings|versions|arrangements|or similar|collection|anthology|songbook)\b/i';

    /**
     * A parenthetical describing the source rather than translating the title:
     * "(Shaker tune)", "(Choral Suite)", "(SATB arrangement)".
     */
    private const DESCRIPTIVE_PARENTHETICAL = '/\([^)]*\b(?:tune|suite|setting|version|arrangement|arr\.?|excerpts?)\b[^)]*\)/i';

    /**
     * A set of songs written for an ensemble: "Four Songs for Treble Chorus", "Jasmine for Choir".
     */
    private const FOR_ENSEMBLE = '/\bfor (?:[\w\'’-]+ )?(?:choirs?|chorus|voices)\s*$/i';

    public function isSinglePiece(string $title): bool
    {
        $title = trim($title);

        if ($title === '') {
            return false;
        }

        return ! preg_match(self::NOTE_WORDS, $title)
            && ! preg_match(self::DESCRIPTIVE_PARENTHETICAL, $title)
            && ! preg_match(self::FOR_ENSEMBLE, $title)
            && ! str_contains($title, ' / ')
            && ! $this->listsSeveralTitles($title);
    }

    /**
     * "Old American Songs - Simple Gifts, Ching-A-Ring Chaw, The Boatmen's Dance".
     */
    private function listsSeveralTitles(string $title): bool
    {
        return (bool) preg_match('/(?: - |: )[^,]+,[^,]+,/', $title);
    }
}
