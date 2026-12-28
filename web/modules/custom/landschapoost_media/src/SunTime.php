<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

/**
 * How long before or after sunrise or sunset a photo was taken
 * (document 18, part 9; decided 28 December 2026).
 *
 * Pure calculation with PHP's own date_sun_info(): nothing is looked up on the
 * internet and nothing is stored. Used by the caption in the lightbox.
 */
final class SunTime
{
    // Closer than this many minutes is "bij zonsopkomst".
    private const AT = 3;

    // #region describe() — '20 min na zonsopkomst', '1 uur 5 min voor zonsondergang'
    /**
     * The nearest sunrise or sunset, in words; NULL when there is none.
     *
     * @param int $time
     *   The moment of the photo.
     */
    public static function describe(int $time, float $lat, float $lon): ?string
    {
        // The day before and after too: a photo just after midnight in June is
        // closest to the sunset of the evening before.
        $nearest = NULL;
        foreach ([-86400, 0, 86400] as $day) {
            $sun = date_sun_info($time + $day, $lat, $lon);
            foreach (['sunrise' => 'zonsopkomst', 'sunset' => 'zonsondergang'] as $key => $name) {
                // TRUE or FALSE instead of a time: the sun doesn't rise or set
                // that day (far north).
                if (!is_int($sun[$key])) {
                    continue;
                }
                $difference = $time - $sun[$key];          // seconds; negative = before
                if ($nearest === NULL || abs($difference) < abs($nearest[0])) {
                    $nearest = [$difference, $name];
                }
            }
        }
        if ($nearest === NULL) {
            return NULL;
        }

        [$difference, $name] = $nearest;
        $minutes = (int) round(abs($difference) / 60);
        if ($minutes < self::AT) {
            return 'bij ' . $name;
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours . ' uur';
        }
        if ($rest > 0) {
            $parts[] = $rest . ' min';
        }
        return implode(' ', $parts) . ($difference < 0 ? ' voor ' : ' na ') . $name;
    }
    // #endregion
}
