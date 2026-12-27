<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\landschapoost_media\ContentKey;
use Drupal\landschapoost_media\ContentValues;
use Drupal\node\NodeInterface;

/**
 * The card of a hike in the overview /wandelingen (document 18, part 11,
 * piece 5a; design: document 17, The overview /wandelingen).
 *
 * The View "Wandelingen" shows each hike in the view mode "card"; this class
 * prepares what templates/landschapoost-card.html.twig prints.
 */
final class CardHooks
{
    // #region constants and constructor
    // Two copies, the browser picks: 480 and 800 px. They only scale, never
    // crop: the watermark stays (document 18, 9.4).
    private const PHOTO_STYLES = ['large', 'card'];

    public function __construct(
        private readonly ContentValues $values,
    ) {}
    // #endregion

    // #region theme() — the template for the view mode "card"
    /**
     * Implements hook_theme().
     */
    #[Hook('theme')]
    public function theme(): array
    {
        return [
            'node__hike__card' => ['base hook' => 'node', 'template' => 'landschapoost-card'],
        ];
    }
    // #endregion

    // #region preprocessNode() — the values for the template
    /**
     * Implements hook_preprocess_node().
     */
    // Adds one variable, card:
    //   title   = 'Langs de Regge' (the Ondertitel: the plaats stands above it)
    //   place   = 'Diepenheim, Overijssel'
    //   line    = '8,5 km · Rondwandeling · Makkelijk'
    //   summary = the first lines, or NULL
    //   photo   = ['src', 'srcset', 'width', 'height', 'alt'], or NULL
    #[Hook('preprocess_node')]
    public function preprocessNode(array &$variables): void
    {
        $node = $variables['node'] ?? NULL;
        if (!$node instanceof NodeInterface || $node->bundle() !== 'hike' || ($variables['view_mode'] ?? '') !== 'card') {
            return;
        }

        $cache = CacheableMetadata::createFromRenderArray($variables);
        $subtitle = ContentKey::subtitle($node);

        $variables['card'] = [
            'title' => $subtitle !== '' ? $subtitle : (string) $node->getTitle(),
            'url' => $node->toUrl()->toString(),
            'place' => $this->values->place($node, $cache),
            'line' => implode(' · ', array_filter([
                $this->values->distance($node),
                $this->values->listLabel($node, 'field_route_type'),
                $this->values->listLabel($node, 'field_difficulty'),
            ])),
            'summary' => $this->values->summary($node),
            'photo' => $this->values->photo($node, $cache, self::PHOTO_STYLES),
        ];

        $cache->applyTo($variables);
    }
    // #endregion
}
