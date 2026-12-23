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
 *     Dieren               sets(), setBySlug('dieren')
 *       Alle               alle($set)       — the set's main gallery
 *       Koeien, Vogels …   collections($set) — the others, Alle left out
 */
final class SubjectTree
{
    // #region constants and constructor
    private const VOCABULARY = 'collection';
    private const ROOT = 'Onderwerpen';   // the top term of the subject sets
    private const ALL = 'Alle';           // every set has one child with exactly this name

    // Looked up once per request: the root term (FALSE = searched, not found).
    private TermInterface|false|null $root = NULL;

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

    // #region newestPhoto() — the cover photo of a collection
    // The published Image in this collection with the latest shot time
    // (Authored on = the shot time, set by the import). NULL = no photos:
    // the caller then leaves the collection out (decided 23 December 2026).
    public function newestPhoto(TermInterface $collection): ?MediaInterface
    {
        $storage = $this->entityTypeManager->getStorage('media');
        $ids = $storage->getQuery()
            ->accessCheck(TRUE)                // visitors: only what they may see
            ->condition('bundle', 'image')
            ->condition('status', 1)           // and the same for me when logged in
            ->condition('field_collections', $collection->id())
            ->sort('created', 'DESC')
            ->range(0, 1)
            ->execute();

        $media = $ids ? $storage->load(reset($ids)) : NULL;
        return $media instanceof MediaInterface ? $media : NULL;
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
