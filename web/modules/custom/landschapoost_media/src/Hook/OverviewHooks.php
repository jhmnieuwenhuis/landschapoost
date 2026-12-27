<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Url;
use Drupal\landschapoost_media\PlaceCentres;
use Drupal\views\ViewExecutable;

/**
 * The map, the filters and the number of results on /wandelingen and
 * /informatie (document 18, part 11, pieces 5b, 5c and 6b; design: document 17).
 *
 * The filters themselves are set in the Views "Wandelingen" and "Informatie";
 * this class only decides what the lists show.
 */
final class OverviewHooks
{
    // #region constants and constructor
    // View => what it shows. The field holds the plaats for the list and the map.
    private const OVERVIEWS = [
        'hikes' => [
            'type' => 'hike',
            'field' => 'field_start_location',
            'path' => '/wandelingen',
            'one' => 'wandeling',
            'many' => 'wandelingen',
            'map' => 'Kaart met de startplaatsen van de wandelingen',
        ],
        'information' => [
            'type' => 'information',
            'field' => 'field_place',
            'path' => '/informatie',
            'one' => 'bericht',
            'many' => 'berichten',
            'map' => 'Kaart met de plaatsen waar de berichten over gaan',
        ],
    ];

    // The first choice of each list, instead of Drupal's "- Any -".
    private const ALL = [
        'plaats' => 'Alle plaatsen',
        'afstand' => 'Alle afstanden',
        'moeilijkheid' => 'Alles',
        'landschap' => 'Alles',
        'onderwerp' => 'Alle onderwerpen',
    ];

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {}
    // #endregion

    // #region formAlter() — the lists above the cards
    /**
     * Implements hook_form_FORM_ID_alter() for views_exposed_form.
     */
    #[Hook('form_views_exposed_form_alter')]
    public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void
    {
        $view = $form_state->get('view');
        $overview = $view instanceof ViewExecutable ? (self::OVERVIEWS[$view->id()] ?? NULL) : NULL;
        if ($overview === NULL) {
            return;
        }

        if (isset($form['plaats'])) {
            $form['plaats']['#options'] = ['All' => ''] + $this->places($overview);
        }
        if (isset($form['onderwerp'])) {
            // Only subjects with a published post, as with the places.
            $used = $this->used('information', 'field_info_subject');
            $form['onderwerp']['#options'] = array_filter(
                $form['onderwerp']['#options'],
                static fn(int|string $id): bool => $id === 'All' || in_array((int) $id, $used, TRUE),
                ARRAY_FILTER_USE_KEY,
            );
        }
        foreach (self::ALL as $name => $label) {
            if (isset($form[$name]['#options']['All'])) {
                $form[$name]['#options']['All'] = $label;
            }
        }
        $form['#attributes']['class'][] = 'lo-filters';
        $form['#attributes']['class'][] = 'lo-filters--' . $overview['type'];
        $form['#attached']['library'][] = 'landschapoost_media/filters';
    }
    // #endregion

    // #region places() — only places with results, under their province
    /**
     * ['Overijssel' => [1 => 'Heel Overijssel', 7 => 'Diepenheim', …], …]
     *
     * A province with one plaats has no "Heel …": it would give the same.
     *
     * @param array<string, string> $overview  one of OVERVIEWS
     *
     * @return array<string, array<int, string>>
     */
    private function places(array $overview): array
    {
        $used = $this->used($overview['type'], $overview['field']);

        /** @var \Drupal\taxonomy\TermStorageInterface $terms */
        $terms = $this->entityTypeManager->getStorage('taxonomy_term');
        $groups = [];
        $provinces = [];
        $province = NULL;
        // Two levels: provinces (depth 0) and their plaatsen (depth 1).
        foreach ($terms->loadTree('region', 0, 2) as $term) {
            if ((int) $term->depth === 0) {
                $province = $term;
            } elseif ($province !== NULL && in_array((int) $term->tid, $used, TRUE)) {
                $groups[$province->name][(int) $term->tid] = $term->name;
                $provinces[$province->name] = (int) $province->tid;
            }
        }

        ksort($groups, SORT_LOCALE_STRING);
        foreach ($groups as $name => $places) {
            asort($places, SORT_LOCALE_STRING);
            $groups[$name] = count($places) > 1 ? [$provinces[$name] => 'Heel ' . $name] + $places : $places;
        }
        return $groups;
    }
    // #endregion

    // #region used() — the terms that published content points to
    // Looked up by the database, so 200 hikes need not be loaded.
    /**
     * @return int[]
     */
    private function used(string $type, string $field): array
    {
        $rows = $this->entityTypeManager->getStorage('node')->getAggregateQuery()
            ->accessCheck(TRUE)
            ->condition('type', $type)
            ->condition('status', 1)
            ->groupBy($field)
            ->execute();
        return array_filter(array_map('intval', array_column($rows, $field . '_target_id')));
    }
    // #endregion

    // #region preprocessView() — the map above the filters, "7 wandelingen" above the cards
    /**
     * Implements hook_preprocess_HOOK() for views_view.
     */
    #[Hook('preprocess_views_view')]
    public function preprocessView(array &$variables): void
    {
        $view = $variables['view'] ?? NULL;
        $overview = $view instanceof ViewExecutable ? (self::OVERVIEWS[$view->id()] ?? NULL) : NULL;
        if ($overview === NULL || !$view->total_rows) {
            return;                              // none: "Geen wandelingen gevonden." stands there
        }
        $variables['header']['lo_map'] = $this->map($view, $overview);

        $count = (int) $view->total_rows;        // all pages together
        $variables['attachment_before'] = [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#attributes' => ['class' => ['lo-count']],
            '#value' => $this->label($count, $overview),
        ];
    }

    private function label(int $count, array $overview): string
    {
        return $count . ' ' . $overview[$count === 1 ? 'one' : 'many'];
    }
    // #endregion

    // #region map() — one marker per plaats, for what the filters leave
    // The same map as /fotos/regio (js/region-map.js). It follows the filters
    // (decided 27 December 2026) and shows all pages together, not only the 24
    // hikes of this page. A click leads to the hikes of that plaats, with the
    // other filters still on.
    private function map(ViewExecutable $view, array $overview): array
    {
        $perPlace = $this->countPerPlace($view, $overview['field']);
        $chosen = array_filter(
            array_intersect_key($view->getExposedInput(), self::ALL),
            static fn(mixed $value): bool => is_string($value) && $value !== '' && $value !== 'All',
        );

        $markers = [];
        $places = $this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple(array_keys($perPlace));
        foreach ($places as $id => $place) {
            $centre = $place->hasField(PlaceCentres::FIELD) ? $place->get(PlaceCentres::FIELD)->first() : NULL;
            if ($centre === NULL || $centre->lat === NULL || $centre->lon === NULL) {
                continue;                        // drush landschapoost:centres fills it
            }
            $markers[] = [
                'name' => $place->label(),
                'url' => Url::fromUserInput($overview['path'], ['query' => ['plaats' => $id] + $chosen])->toString(),
                'label' => $this->label($perPlace[$id], $overview),
                'lat' => (float) $centre->lat,
                'lon' => (float) $centre->lon,
            ];
        }
        if ($markers === []) {
            return [];
        }

        return [
            '#type' => 'html_tag',
            '#tag' => 'div',
            '#attributes' => [
                'class' => ['lo-region-map', 'lo-region-map--overview'],
                'role' => 'region',
                'aria-label' => $overview['map'],
            ],
            '#attached' => [
                'library' => ['landschapoost_media/region_map'],
                'drupalSettings' => ['landschapoostRegionMap' => ['markers' => $markers]],
            ],
            // A plaats that gets its centre or another name: the map changes too.
            '#cache' => ['tags' => ['taxonomy_term_list:region']],
        ];
    }
    // #endregion

    // #region countPerPlace() — plaats term ID => number of results
    /**
     * @return array<int, int>
     */
    private function countPerPlace(ViewExecutable $view, string $field): array
    {
        // The View's own query, with every filter in it, but without its pages.
        $query = $view->build_info['query'] ?? NULL;
        if (!$query instanceof SelectInterface) {
            return [];
        }
        $all = clone $query;
        $all->range();
        $ids = array_unique(array_column($all->execute()->fetchAll(\PDO::FETCH_ASSOC), 'nid'));
        if ($ids === []) {
            return [];
        }

        $rows = $this->entityTypeManager->getStorage('node')->getAggregateQuery()
            ->accessCheck(TRUE)
            ->condition('nid', $ids, 'IN')
            ->groupBy($field)
            ->aggregate('nid', 'COUNT')
            ->execute();
        $counts = [];
        foreach ($rows as $row) {
            if ($row[$field . '_target_id']) {       // Plaats is optional on a post
                $counts[(int) $row[$field . '_target_id']] = (int) $row['nid_count'];
            }
        }
        return $counts;
    }
    // #endregion
}
