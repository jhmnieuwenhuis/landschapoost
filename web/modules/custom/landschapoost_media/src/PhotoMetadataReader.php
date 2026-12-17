<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

/**
 * Reads the photo details Lightroom wrote into a JPEG (IPTC + EXIF).
 *
 * One call reads the file once and returns every value; a value that isn't
 * in the file comes back as NULL. Used by the presave hook (document 18,
 * part 9, step 3). Pure PHP: no Drupal services needed.
 */
final class PhotoMetadataReader
{
    /**
     * Reads all photo details from the file at $path (a real path on disk).
     *
     * @return array{title: ?string, caption: ?string, sublocation: ?string,
     *   exposure: ?string, aperture: ?float, iso: ?int, focal_length: ?int}
     */
    public function read(string $path): array
    {
        $iptc = $this->readIptc($path);
        // exif_read_data(…, NULL, TRUE): all sections, as sub-arrays per section.
        // The @ hides warnings for files without EXIF; the result is then FALSE.
        $exif = @exif_read_data($path, NULL, TRUE) ?: [];
        $e = $exif['EXIF'] ?? [];

        return [
            // IPTC text fields — Lightroom's Title, Caption, Sublocation.
            'title'        => $this->text($iptc['2#005'][0] ?? NULL),
            'caption'      => $this->text($iptc['2#120'][0] ?? NULL),
            'sublocation'  => $this->text($iptc['2#092'][0] ?? NULL),
            // EXIF shooting data. Values are fractions as text: '1/500', '8/1', '200/1'.
            'exposure'     => $this->exposure($e['ExposureTime'] ?? NULL),
            'aperture'     => $this->fraction($e['FNumber'] ?? NULL),
            'iso'          => $this->iso($e),
            'focal_length' => ($f = $this->fraction($e['FocalLength'] ?? NULL)) === NULL ? NULL : (int) round($f),
        ];
    }

    /**
     * The IPTC block (APP13) as an array, or [] when the file has none.
     */
    private function readIptc(string $path): array
    {
        $info = [];
        @getimagesize($path, $info);
        if (!isset($info['APP13'])) {
            return [];
        }
        return iptcparse($info['APP13']) ?: [];
    }

    /**
     * Trimmed text in UTF-8, or NULL when empty.
     */
    private function text(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return NULL;
        }
        // Lightroom writes UTF-8; convert an older Latin-1 file so é and ë survive.
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
        }
        return $value;
    }

    /**
     * An EXIF fraction ('8/1', '200/1') or plain number as a float; NULL when absent.
     */
    private function fraction(mixed $value): ?float
    {
        if ($value === NULL || $value === '') {
            return NULL;
        }
        $parts = explode('/', (string) $value);
        if (count($parts) === 2) {
            // a/b — but never divide by zero.
            return (float) $parts[1] != 0.0 ? (float) $parts[0] / (float) $parts[1] : NULL;
        }
        return is_numeric($value) ? (float) $value : NULL;
    }

    /**
     * Shutter speed as photographers write it: '1/500' below a second, '2' or '2.5' above.
     */
    private function exposure(mixed $value): ?string
    {
        $seconds = $this->fraction($value);
        if ($seconds === NULL || $seconds <= 0) {
            return NULL;
        }
        if ($seconds < 1) {
            // 0.002 s → '1/500'; also normalises odd fractions such as '10/5000'.
            return '1/' . (int) round(1 / $seconds);
        }
        // 2.0 → '2', 2.5 → '2.5'
        return rtrim(rtrim(number_format($seconds, 1, '.', ''), '0'), '.');
    }

    /**
     * ISO: older cameras use ISOSpeedRatings, newer ones PhotographicSensitivity;
     * sometimes it's a list — then the first value counts.
     */
    private function iso(array $e): ?int
    {
        $value = $e['ISOSpeedRatings'] ?? $e['PhotographicSensitivity'] ?? NULL;
        if (is_array($value)) {
            $value = reset($value);
        }
        return is_numeric($value) ? (int) $value : NULL;
    }
}
