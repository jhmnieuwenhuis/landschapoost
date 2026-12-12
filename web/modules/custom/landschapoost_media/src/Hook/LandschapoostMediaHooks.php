<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;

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
        private readonly FileSystemInterface $fileSystem,
        private readonly MessengerInterface $messenger,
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

        if (!$media->get('field_location')->isEmpty()) {
            return;
        }

        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            $this->messenger->addWarning('Not a file: ' . $media->label());
            return;
        }

        $uri = $file->getFileUri(); // public://afbeeldingen/…
        $path = $this->fileSystem->realpath($uri);
        if ($path === false) {
            $this->messenger->addWarning('Could not resolve file path for ' . $media->label());
            return;
        }

        getimagesize($path, $info);
        if (!isset($info['APP13'])) {
            $this->messenger->addWarning('No IPTC data found for ' . $media->label());
            return;
        }

        $iptc = iptcparse($info['APP13']);
        if ($iptc === false) {
            $this->messenger->addWarning('Failed to parse IPTC data for ' . $media->label());
            return;
        }
        $province = trim($iptc['2#095'][0] ?? '');
        $town = trim($iptc['2#090'][0] ?? '');

        if ($province === '' || $town === '') {
            $this->messenger->addWarning('Location information could not be determined for ' . $media->label());
            return;
        }
    }
    private function findOrCreateTerm(string $name, int $parentId): int {}
}
