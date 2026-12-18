<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Cleans composer/arranger names written by the AI repertoire search before they are shown to
 * directors or saved as catalog artists. Sometimes the model writes notes instead of a name —
 * "Various (e.g., Robert DeCormier, Mack Wilberg)", "(GIA SATB divisi setting)", or an arranger
 * tucked into the composer field ("trad., arr. Jonathan Quilter / various").
 *
 * Names in the catalog's existing style are kept: "Traditional Appalachian folk hymn",
 * "Lennon/McCartney", "Alice Parker & Robert Shaw".
 */
class AiArtistNameCleaner
{
    private const MAX_NAME_LENGTH = 80;

    /**
     * Words that mean "no single name" — a placeholder, a list of options, or a note about the
     * edition (voicing, publisher, "arrangement") — not an artist.
     */
    private const PLACEHOLDER_PATTERN = '/\b(?:various|e\.g|etc|also available|several|multiple|unknown|n\/a|tbd|or similar|arrangements?|settings?|editions?|publisher|divisi|SATB|SSAA?|TTBB|SAB)\b/i';

    /**
     * @return array{composer: ?string, arranger: ?string}
     */
    public function clean(?string $composer, ?string $arranger): array
    {
        $arranger = $arranger !== null ? $this->stripArrangerPrefix($arranger) : null;

        if ($composer !== null && preg_match('/^(.*?)[\s,(]*\barr\.?\s+([^)]+)\)?(.*)$/i', $composer, $matches)) {
            $composer = $matches[1].$matches[3];

            if ($this->cleanName($arranger) === null) {
                $arranger = $matches[2];
            }
        }

        return [
            'composer' => $this->cleanName($composer),
            'arranger' => $this->cleanName($arranger),
        ];
    }

    public function cleanName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $name = $this->withoutParentheticals($name);
        $name = explode(';', $name)[0];

        $segments = array_map('trim', explode('/', $name));
        $keptSegments = array_values(array_filter(
            $segments,
            fn (string $segment): bool => $segment !== '' && ! preg_match(self::PLACEHOLDER_PATTERN, $segment),
        ));

        if ($keptSegments === []) {
            return null;
        }

        if (count($keptSegments) !== count($segments)) {
            $name = implode('/', $keptSegments);
        }

        $name = $this->expandTraditional($this->tidy($name));

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH || preg_match(self::PLACEHOLDER_PATTERN, $name)) {
            return null;
        }

        return $name;
    }

    private function stripArrangerPrefix(string $arranger): string
    {
        return (string) preg_replace('/^\s*arr(?:anged by|\.)?\s+/i', '', $arranger);
    }

    private function withoutParentheticals(string $name): string
    {
        $name = (string) preg_replace('/\s*[(\[][^)\]]*[)\]]/', '', $name);

        return explode('(', $name)[0];
    }

    private function expandTraditional(string $name): string
    {
        if (preg_match('/^trad(?:\.|\b)\s*(.*)$/i', $name, $matches)) {
            return $this->tidy('Traditional '.$matches[1]);
        }

        return $name;
    }

    private function tidy(string $name): string
    {
        $name = (string) preg_replace('/\s+/u', ' ', $name);

        return trim($name, " \t\n\r\0\x0B,;:-");
    }
}
