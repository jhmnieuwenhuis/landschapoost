<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\file\FileInterface;
use Drupal\landschapoost_media\PlaceCentres;
use Drupal\landschapoost_media\RoutePoints;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The map on the edit form of a hike, to add points to the route
 * (document 18, part 11, piece 4e).
 */
final class RouteEditorHooks
{
    // #region nodeFormAlter() — a map above the text box that holds the points
    /**
     * Implements hook_form_BASE_FORM_ID_alter() for node_form.
     */
    // js/route-editor.js draws the map, hides the text box and keeps it filled.
    // Without JavaScript the box simply shows.
    #[Hook('form_node_form_alter')]
    public function nodeFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void
    {
        $node = $form_state->getFormObject()->getEntity();
        if (!$node instanceof NodeInterface || $node->bundle() !== 'hike' || !isset($form[RoutePoints::FIELD])) {
            return;
        }

        $gpx = $node->get('field_gpx')->entity;
        $form[RoutePoints::FIELD]['#attributes']['class'][] = 'lo-route-editor';
        $form[RoutePoints::FIELD]['map'] = [
            '#type' => 'container',
            '#weight' => -10,
            '#attributes' => [
                'class' => ['lo-route-editor__map'],
                'data-gpx' => $gpx instanceof FileInterface ? $gpx->createFileUrl() : '',
                'data-centre' => json_encode($this->centre($node)),
                'data-types' => json_encode(RoutePoints::TYPES),
            ],
            '#attached' => ['library' => ['landschapoost_media/route_editor']],
        ];
    }
    // #endregion

    // #region centre() — where the map opens without a GPX file: the Startplaats
    /**
     * @return array{0: float, 1: float}|null
     */
    private function centre(NodeInterface $node): ?array
    {
        $place = $node->get('field_start_location')->entity;
        if (!$place instanceof TermInterface || !$place->hasField(PlaceCentres::FIELD)) {
            return NULL;
        }
        $centre = $place->get(PlaceCentres::FIELD)->first();
        return $centre ? [(float) $centre->get('lat')->getValue(), (float) $centre->get('lon')->getValue()] : NULL;
    }
    // #endregion

    // #region nodePresave() — store only proper points
    /**
     * Implements hook_ENTITY_TYPE_presave() for node.
     */
    #[Hook('node_presave')]
    public function nodePresave(NodeInterface $node): void
    {
        if (!$node->hasField(RoutePoints::FIELD) || $node->get(RoutePoints::FIELD)->isEmpty()) {
            return;
        }
        try {
            $points = RoutePoints::parse((string) $node->get(RoutePoints::FIELD)->value);
        }
        catch (\JsonException) {
            return;       // typed by hand and wrong: keep it, the page shows no points
        }
        $node->set(RoutePoints::FIELD, $points === [] ? NULL : json_encode($points, JSON_UNESCAPED_UNICODE));
    }
    // #endregion
}
