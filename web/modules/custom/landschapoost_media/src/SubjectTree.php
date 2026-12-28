<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\media\MediaInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The subject sets under Onderwerpen, found by name — never by term ID.
 *
 * The import creates the Collecties terms on each machine itself, so IDs
 * differ between the Mac and production (document 18, 9.5). Everything here
 * starts from the top term named "Onderwerpen" and walks down by name.
 *
 *   Onderwerpen            root()
 *     Dieren               sets(), setBySlug('dieren')         — /fotos/dieren
 *       Alle               alle($set)       — the set's main gallery
 *       Koeien, Vogels …   collections($set) — the others, Alle left out
 *                          childBySlug($set, 'koeien')        — /fotos/dieren/koeien
 */
final class SubjectTree
{
    // #region constants and constructor
    private const VOCABULARY = 'collection';
    private const REGION = 'region';      // the vocabulary Regio (photoQuery())
    private const ROOT = 'Onderwerpen';   // the top term of the subject sets
    private const ALL = 'Alle';           // every set has one child with exactly this name

    // Looked up once per request: the root term (FALSE = searched, not found).
    private TermInterface|false|null $root = NULL;
    // Also once per request: the IDs of all Alle collections (alleIds()).
    private ?array $alleIds = NULL;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly TransliterationInterface $transliteration,
    ) {}
    // #endregion

    // #region root() — the term "Onderwerpen" at the top of Collecties
    public function root(): ?TermInterface
    {
        if ($this->root === NULL) {
            $found = $this->terms()->loadByProperties([
                'vid' => self::VOCABULARY,
                'name' => self::ROOT,
                'parent' => 0,                 // top level only
            ]);
            $this->root = reset($found) ?: FALSE;
        }
        return $this->root ?: NULL;
    }
    // #endregion

    // #region sets() — Dieren, Gebouwen, … in alphabetical order
    /**
     * @return \Drupal\taxonomy\TermInterface[]
     */
    public function sets(): array
    {
        $root = $this->root();
        return $root ? $this->children($root) : [];
    }
    // #endregion

    // #region setBySlug() — the set behind a URL name: 'dieren' → Dieren
    public function setBySlug(string $slug): ?TermInterface
    {
        foreach ($this->sets() as $set) {
            if ($this->slug($set) === $slug) {
                return $set;
            }
        }
        return NULL;
    }
    // #endregion

    // #region childBySlug() — a collection of a set by its URL name
    // childBySlug(Gebouwen, 'boerderijen') → Boerderijen; 'alle' → Alle.
    public function childBySlug(TermInterface $set, string $slug): ?TermInterface
    {
        foreach ($this->children($set) as $child) {
            if ($this->slug($child) === $slug) {
                return $child;
            }
        }
        return NULL;
    }
    // #endregion

    // #region alle() and collections() — a set's children, split in two
    // alle(): the child named exactly "Alle" — the set's main gallery.
    public function alle(TermInterface $set): ?TermInterface
    {
        foreach ($this->children($set) as $child) {
            if ($child->getName() === self::ALL) {
                return $child;
            }
        }
        return NULL;
    }

    // collections(): every other child (Koeien, Vogels, …).
    /**
     * @return \Drupal\taxonomy\TermInterface[]
     */
    public function collections(TermInterface $set): array
    {
        return array_values(array_filter(
            $this->children($set),
            static fn(TermInterface $child): bool => $child->getName() !== self::ALL,
        ));
    }
    // #endregion

    // #region alleIds() — the Alle collections of all sets: every photo under Onderwerpen
    /**
     * @return int[]
     */
    public function alleIds(): array
    {
        if ($this->alleIds === NULL) {
            $this->alleIds = [];
            foreach ($this->sets() as $set) {
                if ($alle = $this->alle($set)) {
                    $this->alleIds[] = (int) $alle->id();
                }
            }
        }
        return $this->alleIds;
    }
    // #endregion

    // #region setOf() — the set a collection belongs to: Koeien → Dieren
    // NULL when the term's parent isn't one of the sets under Onderwerpen
    // (a collection under Wandelingen or Info, or a set itself).
    public function setOf(TermInterface $collection): ?TermInterface
    {
        $parents = $this->terms()->loadParents((int) $collection->id());
        $parent = reset($parents);
        if (!$parent instanceof TermInterface) {
            return NULL;
        }
        foreach ($this->sets() as $set) {
            if ((int) $set->id() === (int) $parent->id()) {
                return $set;
            }
        }
        return NULL;
    }
    // #endregion

    // #region coverPhoto() and hasPhotos() — the tile of a collection
    // coverPhoto(): the newest published LANDSCAPE photo (wider than tall) in
    // this collection — only landscape covers (decided 23 December 2026).
    // NULL when it has none: the tile then shows the name without a photo.
    // "Newest" = the latest shot time (Authored on, set by the import).
    //
    // $skip: media IDs already used as a cover on the same page — the newest
    // landscape photo NOT in that list wins, so no photo shows twice on one
    // page (decided 23 December 2026). All its landscape photos already used?
    // Then the newest one after all: a repeat is better than an empty tile.
    /**
     * @param int[] $skip
     */
    public function coverPhoto(TermInterface $collection, array $skip = []): ?MediaInterface
    {
        $storage = $this->entityTypeManager->getStorage('media');
        $first = NULL;                         // the newest landscape photo, used or not
        // 25 at a time, newest first, until an unused landscape one turns up.
        for ($start = 0;; $start += 25) {
            $ids = $this->photoQuery($collection)
                ->sort('created', 'DESC')
                ->range($start, 25)
                ->execute();
            if (!$ids) {
                return $first;                 // looked at every photo: none unused (or no landscape: NULL)
            }
            foreach ($storage->loadMultiple($ids) as $media) {
                // Width and height are stored with the image field at import.
                $image = $media instanceof MediaInterface ? $media->get('field_media_image')->first() : NULL;
                if (!$image || (int) $image->width <= (int) $image->height) {
                    continue;                  // portrait or square: never a cover
                }
                if (!in_array((int) $media->id(), $skip, TRUE)) {
                    return $media;
                }
                $first ??= $media;
            }
        }
    }

    // hasPhotos(): does the collection have any published photo at all?
    // FALSE = the caller leaves the collection out.
    public function hasPhotos(TermInterface $collection): bool
    {
        return (bool) $this->photoQuery($collection)->count()->execute();
    }

    // photoCount(): how many — the number in a map marker's popup
    // (document 18, part 10). The same photos as the plaats page shows.
    public function photoCount(TermInterface $collection): int
    {
        return (int) $this->photoQuery($collection)->count()->execute();
    }

    // The published Image photos in a collection, as visitors may see them.
    // Also for a plaats from Regio (document 18, 9.7): then the photos taken
    // there, but only those under Onderwerpen — photos that are only in
    // Wandelingen, Info or WebSite stay out of the photo pages.
    private function photoQuery(TermInterface $collection): \Drupal\Core\Entity\Query\QueryInterface
    {
        $query = $this->entityTypeManager->getStorage('media')->getQuery()
            ->accessCheck(TRUE)                // visitors: only what they may see
            ->condition('bundle', 'image')
            ->condition('status', 1);          // and the same for me when logged in

        if ($collection->bundle() === self::REGION) {
            return $query
                ->condition('field_location', $collection->id())
                // [0] = no Alle collections at all: finds nothing, instead of an SQL error.
                ->condition('field_collections', $this->alleIds() ?: [0], 'IN');
        }
        return $query->condition('field_collections', $collection->id());
    }
    // #endregion

    // #region slug() — a term's name as it appears in a URL
    // 'Dieren' → 'dieren', 'Rust & uitkijk' → 'rust-uitkijk',
    // 'Beken-Kanalen-Rivieren' → 'beken-kanalen-rivieren'.
    // Transliteration first, so an é or ë becomes a plain e.
    public function slug(TermInterface $term): string
    {
        $text = strtolower($this->transliteration->transliterate($term->getName(), 'nl'));
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', $text), '-');
    }
    // #endregion

    // #region helpers
    // A term's direct children, sorted like the vocabulary's own list:
    // by weight, then by name.
    /**
     * @return \Drupal\taxonomy\TermInterface[]
     */
    private function children(TermInterface $parent): array
    {
        $children = array_values($this->terms()->loadChildren((int) $parent->id(), self::VOCABULARY));
        usort($children, static fn(TermInterface $a, TermInterface $b): int =>
        [$a->getWeight(), $a->getName()] <=> [$b->getWeight(), $b->getName()]);
        return $children;
    }

    /**
     * The term storage, with the methods of a taxonomy storage (loadChildren()).
     */
    private function terms(): \Drupal\taxonomy\TermStorageInterface
    {
        /** @var \Drupal\taxonomy\TermStorageInterface $storage */
        $storage = $this->entityTypeManager->getStorage('taxonomy_term');
        return $storage;
    }
    // #endregion
}
