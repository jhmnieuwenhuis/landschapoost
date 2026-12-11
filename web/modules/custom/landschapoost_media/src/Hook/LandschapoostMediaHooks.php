<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;

class LandschapoostMediaHooks
{
    //
    // You find MediaInterface by :
    // look at web/core/modules/media/src/MediaInterface.php
    // for file you would look in web/core/modules/file/src/FileInterface.php
    //

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly FileSystemInterface $fileSystem
    ) {}
    /**
     * Implements hook_media_presave().
     */
    #[Hook('media_presave')]
    public function fillLocation(MediaInterface $media): void
    {
        if ($media->bundle() !== 'image') {
            return;
        }

        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            return;
        }

        $uri = $file->getFileUri(); // public://afbeeldingen/…
        $path = $this->fileSystem->realpath($uri);
        if ($path === false) {
            return;
        }


        // to find info in image use :
        // ddev drush php:eval '$p = "/var/www/html/private/import/SynchedImages/20260822-R52_0779-jpg.jpg"; getimagesize($p, $info); print_r(iptcparse($info["APP13"]));'


        getimagesize($path, $info);
        if (!isset($info['APP13'])) {
            return;
        }

        $iptc = iptcparse($info['APP13']);
        if ($iptc === false) {                       // guard 2: iptcparse() failed
            return;
        }
        $province = trim($iptc['2#095'][0] ?? '');
        $town = trim($iptc['2#090'][0] ?? '');

        \Drupal::messenger()->addStatus($province . ' / ' . $town);


        // \Drupal::messenger()->addStatus('fillLocation ran for ' . $media->label() . $media->id());
        // \Drupal::messenger()->addStatus($path);
    }
}
