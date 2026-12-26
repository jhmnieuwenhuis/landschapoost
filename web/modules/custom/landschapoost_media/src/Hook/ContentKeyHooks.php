<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\landschapoost_media\ContentKey;
use Drupal\node\NodeInterface;

/**
 * The automatic title and the uniqueness check for hikes and information
 * posts (document 17, section 1.2.2; document 18, part 11, piece 3).
 *
 * - The title is never typed: "Group: Subtitle", set from the fields.
 * - A second item with the same group, creation day and subtitle is refused
 *   (the constraint LandschapoostUniqueContentKey, added to every node here).
 */
final class ContentKeyHooks
{
    // #region constructor
    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {}
    // #endregion

    // #region the edit form: no title box, the title built from the fields
    /**
     * Implements hook_form_BASE_FORM_ID_alter() for node_form.
     */
    #[Hook('form_node_form_alter')]
    public function nodeFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void
    {
        $node = $form_state->getFormObject()->getEntity();
        if (!$node instanceof NodeInterface || !ContentKey::applies($node)) {
            return;
        }
        // Hidden, not removed: Drupal still fills the title, from the builder below.
        $form['title']['#access'] = FALSE;
        // Entity builders run after the form values are copied onto the node and
        // before it is validated — so the title exists when "required" is checked.
        $form['#entity_builders'][] = [self::class, 'buildTitle'];

        // Startplaats (hike) and Plaats (information): a dropdown grouped by province.
        $this->groupByProvince($form, 'field_start_location');
        $this->groupByProvince($form, 'field_place');
    }

    // #region groupByProvince() — the plaatsen under their province, provinces not selectable
    // Decided 26 December 2026 (option a): a dropdown instead of the autocomplete
    // box. Drupal's own select list shows the province as a choice too, with
    // dashes before its plaatsen; here the provinces become group headings
    // (<optgroup>) and only a plaats can be chosen. A new plaats: add it under
    // its province in Regio first (document 21, section 1.4).
    private function groupByProvince(array &$form, string $field): void
    {
        $element = &$form[$field]['widget'];
        if (($element['#type'] ?? '') !== 'select') {
            return;                       // another widget chosen in Manage form display: leave it
        }

        $groups = [];
        $province = NULL;
        // Two levels: provinces (depth 0) and their plaatsen (depth 1).
        foreach ($this->entityTypeManager->getStorage('taxonomy_term')->loadTree('region', 0, 2) as $term) {
            if ((int) $term->depth === 0) {
                $province = $term->name;
                continue;
            }
            if ($province !== NULL) {
                $groups[$province][$term->tid] = $term->name;
            }
        }
        ksort($groups, SORT_LOCALE_STRING);
        foreach ($groups as &$places) {
            asort($places, SORT_LOCALE_STRING);
        }
        unset($places);

        // Keep Drupal's empty choice ("- Selecteer -" / "- Geen -") at the top.
        $empty = isset($element['#options']['_none']) ? ['_none' => $element['#options']['_none']] : [];
        $element['#options'] = $empty + $groups;
    }
    // #endregion

    /**
     * Entity builder: the title from group + subtitle.
     */
    public static function buildTitle(string $entity_type_id, EntityInterface $node, array &$form, FormStateInterface $form_state): void
    {
        if ($node instanceof NodeInterface && ($title = ContentKey::title($node)) !== NULL) {
            $node->setTitle($title);
        }
    }
    // #endregion

    // #region every save, also outside the form (a script, Drush)
    #[Hook('node_presave')]
    public function nodePresave(NodeInterface $node): void
    {
        if (ContentKey::applies($node) && ($title = ContentKey::title($node)) !== NULL) {
            $node->setTitle($title);
        }
    }
    // #endregion

    // #region the uniqueness check on every node
    /**
     * Implements hook_entity_type_alter().
     *
     * The constraint only acts on hikes and information posts (ContentKey::applies()).
     *
     * @param \Drupal\Core\Entity\EntityTypeInterface[] $entity_types
     */
    #[Hook('entity_type_alter')]
    public function entityTypeAlter(array &$entity_types): void
    {
        if (isset($entity_types['node'])) {
            $entity_types['node']->addConstraint('LandschapoostUniqueContentKey');
        }
    }
    // #endregion
}
