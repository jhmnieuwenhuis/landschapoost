<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Drush\Commands;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\taxonomy\TermInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Deletes terms that nothing uses any more (document 17, section 1.7, step 6;
 * built 26 December 2026).
 *
 * The import creates Regio, Gemeenten and Collecties terms by itself, but never
 * deletes them: an old gemeente name in Regio (from before 25 December 2026),
 * a plaats whose photos were all removed, a collection removed in Lightroom.
 * Visitors never see them (the pages only list terms with photos or hikes), but
 * they clutter the admin lists.
 *
 * Rules (decided 26 December 2026):
 * - deleted: a term that nothing in USES points to, and that has no children;
 * - a container (province, collection set) whose children all go, goes too;
 * - never: the top terms of Collecties in PROTECTED;
 * - --dry-run shows what would go; otherwise it lists them and asks first.
 */
final class TermCleanupCommands extends DrushCommands
{
    // #region what counts as "used", and what is never deleted
    // Vocabulary => entity type => the fields that point to its terms.
    // Unpublished photos, hikes and posts count too. A new field that points to
    // one of these vocabularies: add it here, or its terms can be deleted.
    // Landschap and Onderwerp are not here on purpose: I make those terms
    // myself, so an unused one stays.
    private const USES = [
        'region' => ['media' => ['field_location'], 'node' => ['field_start_location', 'field_place']],
        'municipality' => ['media' => ['field_municipality']],
        'collection' => ['media' => ['field_collections'], 'node' => ['field_photo_collection']],
    ];

    // Top terms (no parent) that stay even when empty: the site finds them by
    // name (SubjectTree), and Lightroom publishes into them.
    private const PROTECTED = [
        'collection' => ['Onderwerpen', 'Wandelingen', 'Info', 'WebSite'],
    ];
    // #endregion

    // #region constructor
    use AutowireTrait;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly EntityFieldManagerInterface $entityFieldManager,   // does a field exist on this machine?
    ) {
        parent::__construct();
    }
    // #endregion

    // #region landschapoost:cleanup-terms
    /**
     * Deletes Regio, Gemeenten and Collecties terms that nothing uses.
     */
    #[CLI\Command(name: 'landschapoost:cleanup-terms', aliases: ['lo-cleanup'])]
    #[CLI\Option(name: 'dry-run', description: 'Only show which terms would be deleted.')]
    #[CLI\Usage(name: 'drush landschapoost:cleanup-terms --dry-run', description: 'Show the unused terms.')]
    public function cleanup(array $options = ['dry-run' => FALSE]): void
    {
        /** @var \Drupal\taxonomy\TermStorageInterface $storage */
        $storage = $this->entityTypeManager->getStorage('taxonomy_term');

        // #region Find them — repeated, so an emptied container is found too
        /** @var array<int, \Drupal\taxonomy\TermInterface> $unused */
        $unused = [];
        foreach (self::USES as $vocabulary => $uses) {
            do {
                $found = 0;
                foreach ($storage->loadTree($vocabulary, 0, NULL, TRUE) as $term) {
                    $id = (int) $term->id();
                    if (isset($unused[$id]) || $this->isProtected($vocabulary, $term) || $this->isUsed($term, $uses)) {
                        continue;
                    }
                    // Children that stay? Then this term stays too.
                    $staying = array_filter(
                        array_keys($storage->loadChildren($id, $vocabulary)),
                        static fn($child): bool => !isset($unused[(int) $child]),
                    );
                    if ($staying) {
                        continue;
                    }
                    $unused[$id] = $term;
                    $found++;
                }
            } while ($found > 0);
        }
        // #endregion

        if ($unused === []) {
            $this->logger()->success('Nothing to clean up: every term is in use.');
            return;
        }

        // #region Show them: list, ID, "parent › name"
        foreach ($unused as $id => $term) {
            $parent = $term->get('parent')->entity;
            $path = ($parent instanceof TermInterface ? $parent->getName() . ' › ' : '') . $term->getName();
            $this->io()->writeln(mb_str_pad($term->bundle(), 14) . mb_str_pad((string) $id, 7) . $path);
        }
        // #endregion

        $count = count($unused);
        if ($options['dry-run']) {
            $this->logger()->success("Dry run — would delete $count term(s).");
            return;
        }
        // Default answer: no. -y on the command line answers yes.
        if (!$this->io()->confirm("Delete these $count term(s)?", FALSE)) {
            $this->logger()->warning('Nothing deleted.');
            return;
        }
        $storage->delete($unused);
        $this->logger()->success("Deleted $count term(s).");
    }
    // #endregion

    // #region isUsed() — does anything in USES point to this term?
    /**
     * @param array<string, string[]> $uses
     *   Entity type => field names.
     */
    private function isUsed(TermInterface $term, array $uses): bool
    {
        foreach ($uses as $entityType => $fields) {
            // Fields that exist on this machine (a field deployed later is skipped).
            $existing = $this->entityFieldManager->getFieldStorageDefinitions($entityType);
            foreach ($fields as $field) {
                if (!isset($existing[$field])) {
                    continue;
                }
                $count = (int) $this->entityTypeManager->getStorage($entityType)->getQuery()
                    ->accessCheck(FALSE)          // unpublished photos count too
                    ->condition($field, $term->id())
                    ->count()
                    ->execute();
                if ($count > 0) {
                    return TRUE;
                }
            }
        }
        return FALSE;
    }
    // #endregion

    // #region isProtected() — a top term that always stays
    private function isProtected(string $vocabulary, TermInterface $term): bool
    {
        $isTop = (int) $term->get('parent')->target_id === 0;
        return $isTop && in_array($term->getName(), self::PROTECTED[$vocabulary] ?? [], TRUE);
    }
    // #endregion
}
