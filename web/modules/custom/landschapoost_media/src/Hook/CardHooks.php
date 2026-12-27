<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\landschapoost_media\ContentKey;
use Drupal\landschapoost_media\ContentValues;
use Drupal\node\NodeInterface;

/**
 * The cards in the overviews /wandelingen and /informatie (document 18,
 * part 11, pieces 5a and 5d; design: document 17).
 *
 * The Views "Wandelingen" and "Informatie" show each item in the view mode
 * "card"; this class prepares what templates/landschapoost-card.html.twig prints.
 */
final class CardHooks
{
    // #region constants and constructor
    // Two copies, the browser picks: 480 and 800 px. They only scale, never
    // crop: the watermark stays (document 18, 9.4).
    private const PHOTO_STYLES = ['large', 'card'];

    public function __construct(
        private readonly ContentValues $values,
        private readonly DateFormatterInterface $dateFormatter,
    ) {}
    // #endregion

    // #region theme() — the template for the view mode "card"
    /**
     * Implements hook_theme().
     */
    #[Hook('theme')]
    public function theme(): array
    {
        $card = ['base hook' => 'node', 'template' => 'landschapoost-card'];
        return [
            'node__hike__card' => $card,
            'node__information__card' => $card,
        ];
    }
    // #endregion

    // #region preprocessNode() — the values for the template
    /**
     * Implements hook_preprocess_node().
     */
    // Adds one variable, card. For a hike / an information post:
    //   title   = the Ondertitel: 'Langs de Regge' / 'De bouwgeschiedenis'
    //   above   = 'Diepenheim, Overijssel' / 'Kasteel Warmelo' (the Onderwerp)
    //   line    = '8,5 km · Rondwandeling · Makkelijk' / '12 maart 2027 · Diepenheim, Overijssel'
    //   summary = the first lines, or NULL
    //   photo   = ['src', 'srcset', 'width', 'height', 'alt'], or NULL
    #[Hook('preprocess_node')]
    public function preprocessNode(array &$variables): void
    {
        $node = $variables['node'] ?? NULL;
        if (
            !$node instanceof NodeInterface
            || !in_array($node->bundle(), ['hike', 'information'], TRUE)
            || ($variables['view_mode'] ?? '') !== 'card'
        ) {
            return;
        }

        $cache = CacheableMetadata::createFromRenderArray($variables);
        $subtitle = ContentKey::subtitle($node);
        $place = $this->values->place($node, $cache);

        if ($node->bundle() === 'hike') {
            $above = $place;
            $line = [
                $this->values->distance($node),
                $this->values->listLabel($node, 'field_route_type'),
                $this->values->listLabel($node, 'field_difficulty'),
            ];
        } else {
            $above = $this->values->termNames($node, 'field_info_subject', $cache);
            $line = [
                $this->dateFormatter->format((int) $node->getCreatedTime(), 'custom', 'j F Y'),
                $place,
            ];
        }

        $variables['card'] = [
            'title' => $subtitle !== '' ? $subtitle : (string) $node->getTitle(),
            'url' => $node->toUrl()->toString(),
            'above' => $above,
            'line' => implode(' · ', array_filter($line)),
            'summary' => $this->values->summary($node),
            'photo' => $this->values->photo($node, $cache, self::PHOTO_STYLES),
        ];

        $cache->applyTo($variables);
    }
    // #endregion
}
