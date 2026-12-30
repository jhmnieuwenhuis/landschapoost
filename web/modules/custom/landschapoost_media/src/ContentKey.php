<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The key of a hike or information post (document 17, section 1.2.2,
 * decided 26 December 2026):
 *
 *   group (can repeat) + creation day + subtitle = unique
 *   Hike:         Startplaats + day + Ondertitel   → title "Diepenheim: Langs de Regge"
 *   Information:  Onderwerp   + day + Ondertitel   → title "Kasteel Warmelo: De bouwgeschiedenis"
 *
 * One place for the rule; used by the title (ContentKeyHooks) and by the
 * uniqueness check (UniqueContentKeyValidator).
 */
final class ContentKey
{
    // #region the rule
    // Content type => the field that holds its group.
    public const GROUP_FIELDS = [
        'hike' => 'field_start_location',
        'information' => 'field_info_subject',
    ];
    public const SUBTITLE_FIELD = 'field_subtitle';

    // The fixed code of each item (decided 30 December 2026): a letter per
    // content type + four digits, W0001 / I0001. Given once, at the first save;
    // never changes, never shown to visitors (document 17, section 1.2.3).
    public const CODE_FIELD = 'field_code';
    public const CODE_PREFIXES = [
        'hike' => 'W',
        'information' => 'I',
    ];
    // #endregion

    // #region applies() — is this a content type with a key?
    public static function applies(NodeInterface $node): bool
    {
        return isset(self::GROUP_FIELDS[$node->bundle()])
            && $node->hasField(self::GROUP_FIELDS[$node->bundle()])
            && $node->hasField(self::SUBTITLE_FIELD);
    }
    // #endregion

    // #region group() and subtitle() — the two typed parts
    public static function group(NodeInterface $node): ?TermInterface
    {
        $term = $node->get(self::GROUP_FIELDS[$node->bundle()])->entity;
        return $term instanceof TermInterface ? $term : NULL;
    }

    public static function subtitle(NodeInterface $node): string
    {
        return trim((string) $node->get(self::SUBTITLE_FIELD)->value);
    }
    // #endregion

    // #region title() — "Group: Subtitle"; NULL while a part is missing
    public static function title(NodeInterface $node): ?string
    {
        $group = self::group($node);
        $subtitle = self::subtitle($node);
        return ($group && $subtitle !== '') ? $group->getName() . ': ' . $subtitle : NULL;
    }
    // #endregion

    // #region day() — the creation day as [start, end) timestamps
    // In the site's time zone, so "the same day" is the day as shown on the site.
    /**
     * @return array{0: int, 1: int}
     */
    public static function day(NodeInterface $node): array
    {
        $date = (new \DateTimeImmutable('@' . $node->getCreatedTime()))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
            ->setTime(0, 0);
        return [$date->getTimestamp(), $date->modify('+1 day')->getTimestamp()];
    }
    // #endregion
}
