<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\media\MediaInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;
use Drush\Drush;

/**
 * Imports Lightroom photos from private/import as Image media items.
 */
final class LandschapoostMediaCommands extends DrushCommands
{

    use AutowireTrait;

    /**
     * File names the Lightroom export makes: 20260611-R52_0399-jpg.jpg.
     *
     * Only media items whose file matches this are ever deleted by the import.
     */
    private const LIGHTROOM_NAME = '/^\d{8}-.+-[a-z0-9]+\.jpe?g$/i';

    public function __construct(
        private readonly FileSystemInterface $fileSystem,
        private readonly FileRepositoryInterface $fileRepository,
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {
        parent::__construct();
    }

    /**
     * Imports new and changed photos from private/import.
     */
    #[CLI\Command(name: 'landschapoost:import', aliases: ['lo-import'])]
    #[CLI\Option(name: 'dry-run', description: 'Only report what would happen; change nothing.')]
    #[CLI\Usage(name: 'drush landschapoost:import --dry-run', description: 'Show what an import would do.')]
    public function import(array $options = ['dry-run' => FALSE]): void
    {
        $dryRun = (bool) $options['dry-run'];
        $source = Drush::bootstrapManager()->getComposerRoot() . '/private/import';

        if (!is_dir($source)) {
            $this->logger()->error("Source folder $source does not exist.");
            return;
        }

        $files = $this->fileSystem->scanDirectory($source, '/\.jpe?g$/i');
        ksort($files);

        if (!$files) {
            $this->logger()->error("No photos found in $source — nothing imported, nothing deleted.");
            return;
        }

        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'deleted' => 0];
        $seen = [];

        foreach ($files as $path => $info) {
            $seen[$info->filename] = TRUE;
            $media = $this->findMedia($info->filename);

            if ($media === NULL) {
                $this->io()->writeln("new      {$info->filename}");
                if (!$dryRun) {
                    $this->createMedia($path, $info->filename, $info->name);
                }
                $counts['created']++;
            } elseif ($this->isNewer($path, $media)) {
                $this->io()->writeln("changed  {$info->filename}");
                if (!$dryRun) {
                    $this->updateMedia($path, $media);
                }
                $counts['updated']++;
            } else {
                $counts['skipped']++;
            }
        }

        $prefix = $dryRun ? 'Dry run — would have: ' : '';
        $counts['deleted'] = $this->prune($seen, $dryRun);
        $this->logger()->success(sprintf(
            '%s%d created, %d updated, %d skipped, %d deleted.',
            $prefix,
            $counts['created'],
            $counts['updated'],
            $counts['skipped'],
            $counts['deleted'],
        ));
    }

    /**
     * Finds the Image media item whose image file has this file name.
     */
    private function findMedia(string $filename): ?MediaInterface
    {
        $ids = $this->entityTypeManager->getStorage('media')->getQuery()
            ->accessCheck(FALSE)
            ->condition('bundle', 'image')
            ->condition('field_media_image.entity.filename', $filename)
            ->range(0, 1)
            ->execute();

        if (!$ids) {
            return NULL;
        }
        return $this->entityTypeManager->getStorage('media')->load(reset($ids));
    }

    /**
     * TRUE when the file in private/import changed after the last import.
     */
    private function isNewer(string $path, MediaInterface $media): bool
    {
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            return TRUE;
        }
        return filemtime($path) > $file->getChangedTime();
    }

    /**
     * The moment the photo was shot (EXIF DateTimeOriginal), as a timestamp.
     *
     * NULL when the file has no shot time; the caller then keeps "now".
     */
    private function shotAt(string $path): ?int
    {
        $exif = @exif_read_data($path, 'EXIF');
        $value = $exif['DateTimeOriginal'] ?? NULL;
        if (!is_string($value)) {
            return NULL;
        }

        // The camera clock is on CET all year; read the time as Amsterdam local time, like Lightroom shows it.
        $date = \DateTimeImmutable::createFromFormat('Y:m:d H:i:s', $value, new \DateTimeZone(date_default_timezone_get()));

        return $date ? $date->getTimestamp() : NULL;
    }

    /**
     * Copies the file into public files and creates an Image media item for it.
     */
    private function createMedia(string $path, string $filename, string $name): void
    {
        $directory = 'public://afbeeldingen/' . date('Y-m');
        $this->fileSystem->prepareDirectory(
            $directory,
            FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
        );

        $file = $this->fileRepository->writeData(
            (string) file_get_contents($path),
            "$directory/$filename",
            FileExists::Replace,
        );

        $media = $this->entityTypeManager->getStorage('media')->create([
            'bundle' => 'image',
            'name' => $name,
            'uid' => 1,
            'status' => 1,
            'created' => $this->shotAt($path) ?? time(),
            'field_media_image' => [
                'target_id' => $file->id(),
                'alt' => $name,
            ],
        ]);
        $media->save();
    }

    /**
     * Overwrites the media item's file with the newer version and saves it.
     */
    private function updateMedia(string $path, MediaInterface $media): void
    {
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            $this->logger()->warning("Media item {$media->id()} has no file; skipped.");
            return;
        }

        $uri = $file->getFileUri();
        $this->fileSystem->copy($path, $uri, FileExists::Replace);

        foreach ($this->entityTypeManager->getStorage('image_style')->loadMultiple() as $style) {
            $style->flush($uri);
        }

        $file->setSize((int) filesize($path));
        // Remember the source's own time: the next run sees "not newer" (equal),
        // whether or not Drupal would have bumped the changed time itself.
        $file->setChangedTime((int) filemtime($path));
        $file->save();

        $shot = $this->shotAt($path);
        if ($shot !== NULL) {
            $media->setCreatedTime($shot);
        }
        $media->save();
    }
    /**
     * Deletes Image media items whose Lightroom file is no longer in private/import.
     *
     * @param array<string, bool> $seen
     *   File names found in private/import during this run.
     */
    private function prune(array $seen, bool $dryRun): int
    {
        $storage = $this->entityTypeManager->getStorage('media');
        $ids = $storage->getQuery()
            ->accessCheck(FALSE)
            ->condition('bundle', 'image')
            ->execute();

        $gone = [];
        foreach ($storage->loadMultiple($ids) as $media) {
            $file = $media->get('field_media_image')->entity;
            if (!$file instanceof FileInterface) {
                continue;
            }
            $filename = $file->getFilename();
            if (isset($seen[$filename]) || !preg_match(self::LIGHTROOM_NAME, $filename)) {
                continue;
            }
            $gone[] = [$media, $file];
        }

        if (
            !$dryRun && count($gone) > 10
            && !$this->io()->confirm(sprintf('Delete %d media items whose photo is gone from private/import?', count($gone)), FALSE)
        ) {
            $this->logger()->warning('Nothing deleted.');
            return 0;
        }

        foreach ($gone as [$media, $file]) {
            $this->io()->writeln("removed  {$file->getFilename()}");
            if (!$dryRun) {
                $media->delete();
                $file->delete();
            }
        }
        return count($gone);
    }
}
