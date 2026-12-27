<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\views\ViewExecutable;

/**
 * The filters and the number of hikes on /wandelingen
 * (document 18, part 11, piece 5b; design: document 17).
 *
 * The filters themselves are set in the View "Wandelingen"; this class only
 * decides what the lists show.
 */
final class OverviewHooks
{
    // #region constants and constructor
    private const VIEW = 'hikes';

    // The first choice of each list, instead of Drupal's "- Any -".
    private const ALL = [
        'plaats' => 'Alle plaatsen',
        'afstand' => 'Alle afstanden',
        'moeilijkheid' => 'Alles',
        'landschap' => 'Alles',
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
        if (!$view instanceof ViewExecutable || $view->id() !== self::VIEW) {
            return;
        }

        if (isset($form['plaats'])) {
            $form['plaats']['#options'] = ['All' => ''] + $this->places();
        }
        foreach (self::ALL as $name => $label) {
            if (isset($form[$name]['#options']['All'])) {
                $form[$name]['#options']['All'] = $label;
            }
        }
        $form['#attributes']['class'][] = 'lo-filters';
        $form['#attached']['library'][] = 'landschapoost_media/filters';
    }
    // #endregion

    // #region places() — only places with hikes, under their province
    /**
     * ['Overijssel' => [1 => 'Heel Overijssel', 7 => 'Diepenheim', …], …]
     *
     * A province with one plaats has no "Heel …": it would give the same hikes.
     *
     * @return array<string, array<int, string>>
     */
    private function places(): array
    {
        // Which places do published hikes start from? Counted by the database,
        // so 200 hikes need not be loaded.
        $rows = $this->entityTypeManager->getStorage('node')->getAggregateQuery()
            ->accessCheck(TRUE)
            ->condition('type', 'hike')
            ->condition('status', 1)
            ->groupBy('field_start_location')
            ->execute();
        $used = array_filter(array_map('intval', array_column($rows, 'field_start_location_target_id')));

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

    // #region preprocessView() — "7 wandelingen" above the cards
    /**
     * Implements hook_preprocess_HOOK() for views_view.
     */
    #[Hook('preprocess_views_view')]
    public function preprocessView(array &$variables): void
    {
        $view = $variables['view'] ?? NULL;
        if (!$view instanceof ViewExecutable || $view->id() !== self::VIEW || !$view->total_rows) {
            return;                              // none: "Geen wandelingen gevonden." stands there
        }
        $count = (int) $view->total_rows;        // all pages together
        $variables['attachment_before'] = [
            '#type' => 'html_tag',
            '#tag' => 'p',
            '#attributes' => ['class' => ['lo-count']],
            '#value' => $count . ($count === 1 ? ' wandeling' : ' wandelingen'),
        ];
    }
    // #endregion
}
