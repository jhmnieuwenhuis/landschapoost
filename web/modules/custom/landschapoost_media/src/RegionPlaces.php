<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The places under Regio that have photos (document 18, 9.7).
 *
 * The import fills the vocabulary Regio: a province at the top, its plaatsen
 * under it. Only plaatsen with at least one photo under Onderwerpen count, so
 * unused terms (a former place, an old gemeente name) never show.
 *
 *   Overijssel             a group in byProvince()
 *     Diepenheim           /fotos/regio/diepenheim
 */
final class RegionPlaces
{
    // #region constants and constructor
    private const VOCABULARY = 'region';

    // Looked up once per request: URL name => plaats term.
    /** @var array<string, \Drupal\taxonomy\TermInterface>|null */
    private ?array $places = NULL;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly SubjectTree $tree,      // hasPhotos() and slug() work for plaatsen too
    ) {}
    // #endregion

    // #region places() — every plaats with photos, by its URL name
    // The same name can exist in two provinces (Laren: Gelderland and
    // Noord-Holland). The oldest term keeps the plain address, the other one
    // gets its province added: 'laren' and 'laren-noord-holland'.
    /**
     * @return array<string, \Drupal\taxonomy\TermInterface>
     */
    public function places(): array
    {
        if ($this->places !== NULL) {
            return $this->places;
        }

        $terms = $this->entityTypeManager->getStorage('taxonomy_term')
            ->loadByProperties(['vid' => self::VOCABULARY]);
        ksort($terms);                           // by term ID: the oldest first

        $this->places = [];
        foreach ($terms as $term) {
            // A province has no photos of its own, so it drops out here too.
            if (!$term instanceof TermInterface || !$this->tree->hasPhotos($term)) {
                continue;
            }
            $slug = $this->tree->slug($term);
            $province = $this->province($term);
            if (isset($this->places[$slug]) && $province) {
                $slug .= '-' . $this->tree->slug($province);
            }
            $this->places[$slug] ??= $term;
        }
        ksort($this->places, SORT_STRING);       // alphabetical
        return $this->places;
    }
    // #endregion

    // #region byProvince() — the same places, grouped: Gelderland, Overijssel, …
    /**
     * @return array<string, array<string, \Drupal\taxonomy\TermInterface>>
     *   Province name => (URL name => plaats term). '' = no province.
     */
    public function byProvince(): array
    {
        $groups = [];
        foreach ($this->places() as $slug => $place) {
            $groups[$this->province($place)?->getName() ?? ''][$slug] = $place;
        }
        ksort($groups, SORT_STRING);
        return $groups;
    }
    // #endregion

    // #region title() — 'Diepenheim, Overijssel', as in the lightbox caption
    public function title(TermInterface $place): string
    {
        $province = $this->province($place);
        return $place->getName() . ($province ? ', ' . $province->getName() : '');
    }
    // #endregion

    // #region province() — the term above a plaats; NULL when there is none
    private function province(TermInterface $place): ?TermInterface
    {
        $parent = $place->get('parent')->entity;
        return $parent instanceof TermInterface ? $parent : NULL;
    }
    // #endregion
}
