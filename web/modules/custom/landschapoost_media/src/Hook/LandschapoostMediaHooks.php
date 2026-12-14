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

    private const VOCABULARY = 'region';
    private const FIELD_NAME = 'field_location';

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly FileSystemInterface $fileSystem,
        private readonly MessengerInterface $messenger,
    ) {}
    /**
     * Implements hook_media_presave().
     * 
     * //this hook will only be called when a media entity is saved, not when a file is saved.
     */
    #[Hook('media_presave')]

    public function fillLocation(MediaInterface $media): void
    {
        //is media of type image? if not, return
        if ($media->bundle() !== 'image') {
            return;
        }

        // Get the file entity from the media entity.
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            $this->messenger->addWarning('Not a file: ' . $media->label());
            return;
        }

        // Get the real path of the file.
        $uri = $file->getFileUri(); // public://afbeeldingen/…
        $path = $this->fileSystem->realpath($uri);
        if ($path === false) {
            $this->messenger->addWarning('Could not resolve file path for ' . $media->label());
            return;
        }

        // Get the IPTC data from the image file.
        getimagesize($path, $info);
        if (!isset($info['APP13'])) {
            $this->messenger->addWarning('No IPTC data found for ' . $media->label());
            return;
        }

        // Parse the IPTC data.
        $iptc = iptcparse($info['APP13']);
        if ($iptc === false) {
            $this->messenger->addWarning('Failed to parse IPTC data for ' . $media->label());
            return;
        }

        // Get the province and town from the IPTC data.
        $province = trim($iptc['2#095'][0] ?? '');
        $town = trim($iptc['2#090'][0] ?? '');

        //self means "this class". You need it because a constant belongs to the class, not to one object made from it.
        $current = $media->get(self::FIELD_NAME)->entity;        // the town term, or null when empty
        $currentTown = $current?->getName();
        $currentProvince = $current?->get('parent')->entity?->getName();
        //$this->messenger->addWarning('Processing media: ' . $currentProvince . ' ' . $currentTown);

        if ($province === $currentProvince && $town === $currentTown) {
            return;
        }

        // Check if the province or town are empty. If they are, we can't proceed.
        if ($province === '' || $town === '') {
            $this->messenger->addWarning('Location information could not be determined for ' . $media->label());
            return;
        }

        $this->messenger->addStatus('Location set from: ' . $currentProvince . ':' . $currentTown . ' to: ' . $province . ':' . $town);

        // 1. Find or create the root province term (parent = 0).
        $provinceTid = $this->findOrCreateTerm($province, 0);

        // 2. Find or create the town term under the province.
        $townTid = $this->findOrCreateTerm($town, $provinceTid);

        // 3. Assign the town term to the media entity's field_location.
        $media->set(self::FIELD_NAME, ['target_id' => $townTid]);
    }

    private function findOrCreateTerm(string $name, int $parentId): int
    {
        //$this->entityTypeManager is the service you injected in the constructor. 
        //It knows every entity type on the site, the list you put in section 1 of your 16n note: media, file, taxonomy_term, node and so on.

        //getStorage('taxonomy_term') asks it for the storage handler of one entity type, by its machine name. 
        // can be any entity type, not just taxonomy_term like node or media.
        //For terms you get a TermStorage object. For 'media' you'd get the media storage, for 'file' the file storage.

        //$storage keeps it in a variable, because the method uses it twice: once to search, once to create.
        $storage = $this->entityTypeManager->getStorage('taxonomy_term');

        // Check if a term with this exact name and parent already exists in the vocabulary.
        // searches for terms with these values, returns an array keyed by ID
        $existing = $storage->loadByProperties([
            'vid' => self::VOCABULARY,
            'name' => $name,
            'parent' => $parentId,
        ]);
        //$this->messenger->addWarning('existing terms: ' . implode(', ', array_keys($existing)));

        // If it exists, return its ID.
        if (!empty($existing)) {
            $term = reset($existing);
            return (int) $term->id();
        }
        //$this->messenger->addWarning('Creating new term: ' . $name . ' under parent ID: ' . $parentId);

        // Create and save the new term if it does not exist.
        $term = $storage->create([
            'vid' => self::VOCABULARY,
            'name' => $name,
            'parent' => [$parentId],
        ]);
        $term->save();
        $this->messenger->addStatus('New term created: ' . $term->label() . ' with ID: ' . $term->id());

        return (int) $term->id();
    }
}
