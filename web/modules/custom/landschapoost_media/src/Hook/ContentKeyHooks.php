<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\landschapoost_media\ContentKey;
use Drupal\node\NodeInterface;

/**
 * The automatic title and the uniqueness check for hikes and information
 * posts (document 17, section 1.2.2; document 18, part 11, piece 3).
 *
 * - The title is never typed: "Group: Subtitle", set from the fields.
 * - A second item with the same group, creation day and subtitle is refused
 *   (the constraint LandschapoostUniqueContentKey, added to every node here).
 * - Every item gets a fixed code at its first save, W0001 / I0001 (piece 3c).
 */
final class ContentKeyHooks
{
    // #region constructor
    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly StateInterface $state,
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

        // Code: read-only, and only once there is one (it is given at the first save).
        if (isset($form[ContentKey::CODE_FIELD])) {
            $form[ContentKey::CODE_FIELD]['#access'] = !$node->isNew();
            $form[ContentKey::CODE_FIELD]['#disabled'] = TRUE;
        }

        // Startplaats (hike) and Plaats (information): a dropdown grouped by province.
        $this->groupByProvince($form, 'field_start_location');
        $this->groupByProvince($form, 'field_place');
        // Fotocollectie: only the collections made for hikes and information posts.
        $this->ownCollections($form, $node);
    }

    // #region ownCollections() — Fotocollectie without the subject collections
    // Decided 27 December 2026: nothing from Onderwerpen in this list (hundreds
    // of photos of cows or mills say nothing about one hike), and not WebSite
    // either (the pictures for the texts). The sets are found by name, never by
    // ID: IDs differ per machine (document 17, Lightroom → Drupal image flow).
    private const COLLECTION_SETS = [
        'hike' => ['Wandelingen', 'Info'],           // the type's own set first
        'information' => ['Info', 'Wandelingen'],
    ];

    private function ownCollections(array &$form, NodeInterface $node): void
    {
        $element = &$form['field_photo_collection']['widget'];
        if (($element['#type'] ?? '') !== 'select') {
            return;                       // another widget chosen in Manage form display: leave it
        }

        /** @var \Drupal\taxonomy\TermStorageInterface $terms */
        $terms = $this->entityTypeManager->getStorage('taxonomy_term');
        $groups = [];
        foreach (self::COLLECTION_SETS[$node->bundle()] ?? [] as $set) {
            $top = $terms->loadByProperties(['vid' => 'collection', 'name' => $set, 'parent' => 0]);
            if ($top === []) {
                continue;                 // nothing published under it yet
            }
            $below = $terms->loadTree('collection', (int) reset($top)->id());
            // A set within the set has no photos of its own: only its collections.
            $parents = array_merge([], ...array_map(static fn(object $term): array => $term->parents, $below));
            foreach ($below as $term) {
                if (!in_array($term->tid, $parents)) {
                    $groups[$set][$term->tid] = $term->name;
                }
            }
            if (isset($groups[$set])) {
                asort($groups[$set], SORT_NATURAL | SORT_FLAG_CASE);
            }
        }

        // A collection chosen before that isn't in the list: keep it, or saving
        // the form for another reason would silently remove it.
        $current = $node->get('field_photo_collection')->entity;
        if ($current && !array_filter($groups, static fn(array $group): bool => isset($group[$current->id()]))) {
            $groups['Current choice'] = [$current->id() => $current->label()];
        }

        $empty = isset($element['#options']['_none']) ? ['_none' => $element['#options']['_none']] : [];
        $element['#options'] = $empty + $groups;
    }
    // #endregion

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
        if (!ContentKey::applies($node)) {
            return;
        }
        if (($title = ContentKey::title($node)) !== NULL) {
            $node->setTitle($title);
        }
        if ($node->hasField(ContentKey::CODE_FIELD) && $node->get(ContentKey::CODE_FIELD)->isEmpty()) {
            $this->assignCode($node);
        }
    }
    // #endregion

    // #region assignCode() — the next free code of this content type
    // The last number given is kept in State (it travels with the database), so
    // a deleted item's code is never given out again: a Lightroom gallery or a
    // note may still carry it. The highest code in the database counts too, in
    // case State was lost. A save that fails afterwards leaves a gap: harmless.
    private function assignCode(NodeInterface $node): void
    {
        $bundle = $node->bundle();
        $key = 'landschapoost_media.last_code.' . $bundle;

        $next = max((int) $this->state->get($key, 0), $this->highestCode($bundle)) + 1;
        $node->set(ContentKey::CODE_FIELD, sprintf('%s%04d', ContentKey::CODE_PREFIXES[$bundle], $next));
        $this->state->set($key, $next);
    }

    // The highest number in use for this content type; 0 when there is none.
    // Four digits with leading zeros, so sorting the text sorts the numbers.
    private function highestCode(string $bundle): int
    {
        $storage = $this->entityTypeManager->getStorage('node');
        $ids = $storage->getQuery()
            ->accessCheck(FALSE)
            ->condition('type', $bundle)
            ->exists(ContentKey::CODE_FIELD)
            ->sort(ContentKey::CODE_FIELD, 'DESC')
            ->range(0, 1)
            ->execute();
        if ($ids === []) {
            return 0;
        }
        /** @var \Drupal\node\NodeInterface $last */
        $last = $storage->load(reset($ids));
        return (int) substr((string) $last->get(ContentKey::CODE_FIELD)->value, 1);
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
