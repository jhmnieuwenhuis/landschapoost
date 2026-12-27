<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\landschapoost_media\RelatedContent;
use Drupal\node\NodeInterface;

/**
 * The automatic links on the edit form of a hike or information post, with a
 * checkbox each: unticked = not on this page (document 18, part 11, piece 6).
 *
 * The rules and the lists on the page: RelatedContent.
 */
final class RelatedContentHooks
{
    public function __construct(
        private readonly RelatedContent $related,
    ) {}

    // #region nodeFormAlter() — the checkboxes, below the field for my own links
    /**
     * Implements hook_form_BASE_FORM_ID_alter() for node_form.
     */
    #[Hook('form_node_form_alter')]
    public function nodeFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void
    {
        $node = $form_state->getFormObject()->getEntity();
        $chosen = $node instanceof NodeInterface ? (RelatedContent::CHOSEN_FIELDS[$node->bundle()] ?? NULL) : NULL;
        if ($chosen === NULL || !$node->hasField(RelatedContent::HIDDEN_FIELD) || !isset($form[$chosen])) {
            return;
        }

        $links = $this->related->automatic($node);
        // Only I see this form, so English.
        $form['lo_automatic_links'] = [
            '#type' => 'details',
            '#title' => 'Automatic links (' . count($links) . ')',
            '#open' => TRUE,
            '#weight' => ($form[$chosen]['#weight'] ?? 0) + 0.5,
        ];
        if ($links === []) {
            $form['lo_automatic_links']['none'] = [
                '#markup' => $node->isNew()
                    ? 'They appear here once the page is saved.'
                    : 'No page with the same place or subject.',
            ];
            return;
        }
        $form['lo_automatic_links']['lo_shown_links'] = [
            '#type' => 'checkboxes',
            '#title' => 'Show on this page',
            '#description' => 'Untick a link to remove it here. The other page does not change.',
            '#options' => $links,
            '#default_value' => array_values(array_diff(array_keys($links), $this->related->hidden($node))),
        ];
        $form['#entity_builders'][] = [self::class, 'storeHidden'];
    }
    // #endregion

    // #region storeHidden() — remember what is unticked
    // Not what is ticked: a new hike from this place then shows by itself.
    /**
     * Entity builder.
     */
    public static function storeHidden(string $entity_type_id, EntityInterface $node, array &$form, FormStateInterface $form_state): void
    {
        $answers = $form_state->getValue('lo_shown_links');
        if (!$node instanceof NodeInterface || !is_array($answers)) {
            return;
        }
        // Unticked before, but not in the list now (its place was changed for a
        // while, or it is unpublished): stays unticked for when it comes back.
        $before = array_column($node->get(RelatedContent::HIDDEN_FIELD)->getValue(), 'target_id');
        $hidden = array_diff(array_map('intval', $before), array_keys($answers));
        foreach ($answers as $id => $ticked) {
            if (!$ticked) {
                $hidden[] = (int) $id;
            }
        }
        $node->set(RelatedContent::HIDDEN_FIELD, array_values($hidden));
    }
    // #endregion
}
