<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Component\Transliteration\TransliterationInterface;

/**
 * Turns a title into the form for an address or a file name
 * (document 18, part 11, pieces 4d2 and 5e).
 *
 *   'Een wandeling bij café "De Eik"' → 'een-wandeling-bij-cafe-de-eik'
 */
final class Slugger
{
    // Long enough to recognise, short enough for an address to share.
    private const MAX_LENGTH = 100;

    public function __construct(
        private readonly TransliterationInterface $transliteration,
    ) {}

    public function slug(string $text): string
    {
        // First é → e and ë → e; then everything else becomes one dash.
        $ascii = strtolower($this->transliteration->transliterate($text, 'nl', '-'));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');
        return rtrim(substr($slug, 0, self::MAX_LENGTH), '-');
    }
}
