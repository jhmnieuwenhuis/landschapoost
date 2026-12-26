<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\landschapoost_media\PlaceCentres;
use Drupal\landschapoost_media\RegionPlaces;
use Drupal\taxonomy\TermInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Fills the centre point (Middelpunt) of every plaats with photos, for the map
 * (document 18, part 10).
 *
 * New plaatsen get theirs from the presave hook; this command is for the
 * plaatsen that existed before, and for any the Kadaster couldn't answer at
 * the time. Run once after the deploy, on every machine.
 */
final class PlaceCentreCommands extends DrushCommands
{
    // #region constructor
    // AutowireTrait: Drush passes in the services by the constructor's types.
    use AutowireTrait;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly RegionPlaces $regionPlaces,   // the plaatsen with photos, as on /fotos/regio
        private readonly PlaceCentres $placeCentres,
    ) {
        parent::__construct();
    }
    // #endregion

    // #region landschapoost:centres
    /**
     * Fills the Middelpunt of every plaats with photos that has none yet.
     */
    #[CLI\Command(name: 'landschapoost:centres', aliases: ['lo-centres'])]
    #[CLI\Option(name: 'dry-run', description: 'Ask the Kadaster, but store nothing.')]
    #[CLI\Usage(name: 'drush landschapoost:centres --dry-run', description: 'Show which plaatsen would get a centre.')]
    public function centres(array $options = ['dry-run' => FALSE]): void
    {
        $dryRun = (bool) $options['dry-run'];
        $count = [];

        // Only the plaatsen that show on /fotos/regio: unused terms (an old
        // gemeente name, a former place) never get a marker, so no lookup.
        foreach ($this->regionPlaces->places() as $place) {
            try {
                $result = $this->placeCentres->fill($place, $this->municipalityOf($place), !$dryRun);
            } catch (\RuntimeException $e) {
                $result = 'error: ' . $e->getMessage();
            }
            $count[$result] = ($count[$result] ?? 0) + 1;
            $this->io()->writeln(mb_str_pad($this->regionPlaces->title($place), 40) . ($dryRun && $result === PlaceCentres::FILLED ? 'would be filled' : $result));
        }

        // Summary, e.g. "11 filled, 1 present".
        $summary = [];
        foreach ($count as $result => $n) {
            $summary[] = "$n $result";
        }
        $this->logger()->success(($dryRun ? 'Dry run — ' : '') . ($summary ? implode(', ', $summary) : 'no plaatsen with photos') . '.');
    }
    // #endregion

    // #region municipalityOf() — the gemeente, from one photo in this plaats
    // The gemeente is stored on the photos (field_municipality), not on the
    // plaats. NULL when no photo has one (place from Lightroom): then
    // centre() searches by province.
    private function municipalityOf(TermInterface $place): ?string
    {
        $media = $this->entityTypeManager->getStorage('media');
        $ids = $media->getQuery()
            ->accessCheck(FALSE)
            ->condition('bundle', 'image')
            ->condition('field_location', $place->id())
            ->exists('field_municipality')
            ->range(0, 1)
            ->execute();
        $photo = $ids ? $media->load(reset($ids)) : NULL;
        return $photo?->get('field_municipality')->entity?->label();
    }
    // #endregion
}
