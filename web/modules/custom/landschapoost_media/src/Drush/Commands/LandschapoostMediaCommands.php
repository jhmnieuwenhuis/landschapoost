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

    // AutowireTrait: Drush reads the constructor's parameter types and passes
    // in the matching Drupal services itself — no create() method needed.
    use AutowireTrait;

    /**
     * File names the Lightroom export makes: 20260611-R52_0399-jpg.jpg.
     *
     * Only media items whose file matches this are ever deleted by the import.
     */
    // Every .jpg/.jpeg counts as a Lightroom export: since 16 December 2026 all
    // images come from Lightroom (two catalogues, different naming), so any
    // Image whose file is gone from private/import may be deleted.
    private const LIGHTROOM_NAME = '/\.jpe?g$/i';

    // Collections: the vocabulary and the field on Image that the import fills
    // from the folder a photo is in (document 8, part 7b).
    private const COLLECTION_VOCABULARY = 'collection';
    private const COLLECTION_FIELD = 'field_collections';

    // Term IDs already looked up in this run, keyed by folder path
    // ('Gebouwen/Molens' => 12), so each folder is looked up only once.
    private array $collectionTerms = [];

    // The three services this command uses, filled in by AutowireTrait:
    // fileSystem (folders, copying, paths), fileRepository (writing a file and
    // creating its File entity) and entityTypeManager (loading/creating media).
    public function __construct(
        private readonly FileSystemInterface $fileSystem,
        private readonly FileRepositoryInterface $fileRepository,
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {
        // DrushCommands has its own constructor; it must still run.
        parent::__construct();
    }

    /**
     * Imports new and changed photos from private/import.
     */
    // The attributes register the command with Drush: its name, a short alias,
    // the --dry-run option and an example for `drush help landschapoost:import`.
    #[CLI\Command(name: 'landschapoost:import', aliases: ['lo-import'])]
    #[CLI\Option(name: 'dry-run', description: 'Only report what would happen; change nothing.')]
    #[CLI\Usage(name: 'drush landschapoost:import --dry-run', description: 'Show what an import would do.')]
    public function import(array $options = ['dry-run' => FALSE]): void
    {
        // Where the photos are: <project>/private/import, filled by rsync from
        // the Lightroom publish folder. getComposerRoot() = the project root,
        // the folder that holds composer.json (one level above web/).
        $dryRun = (bool) $options['dry-run'];
        $source = Drush::bootstrapManager()->getComposerRoot() . '/private/import';

        if (!is_dir($source)) {
            $this->logger()->error("Source folder $source does not exist.");
            return;
        }

        // All .jpg/.jpeg files in the folder and its subfolders, as an array
        // keyed by full path; each value has ->filename (with extension) and
        // ->name (without). ksort() = alphabetical, so dates come in order.
        $files = $this->fileSystem->scanDirectory($source, '/\.jpe?g$/i');
        ksort($files);

        // Safeguard: an empty folder (e.g. the NAS not mounted) must never be
        // read as "every photo was removed" — stop before prune() runs.
        if (!$files) {
            $this->logger()->error("No photos found in $source — nothing imported, nothing deleted.");
            return;
        }

        $counts = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'deleted' => 0, 'collections' => 0];
        // Every file name found in this run; prune() uses it afterwards to find
        // media items whose photo is gone.
        $seen = [];
        // Per file name, every folder it was found in: one photo can be in
        // several collections, so it arrives once per folder.
        $collections = [];

        // Per photo: no media item yet → create; file newer than the last
        // import → update; otherwise skip. With --dry-run only the report runs.
        foreach ($files as $path => $info) {
            $seen[$info->filename] = TRUE;

            // The folder below private/import, e.g.
            // 'Lightroom-20260908/Onderwerpen/Dieren/Alle'. The first level is the
            // Lightroom catalogue (each catalogue publishes into its own root),
            // not a collection: drop it → 'Onderwerpen/Dieren/Alle'.
            // A photo directly in a catalogue root has no collection.
            $relativeDir = trim(substr(dirname($path), strlen($source)), '/');
            $parts = explode('/', $relativeDir, 2);
            $relativeDir = $parts[1] ?? '';
            $collections[$info->filename] ??= [];
            if ($relativeDir !== '') {
                $collections[$info->filename][$relativeDir] = TRUE;
            }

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

        // Collections: after create/update, so every photo has its media item.
        $counts['collections'] = $this->syncCollections($collections, $dryRun);

        // Delete what's gone from Lightroom, then one summary line.
        $prefix = $dryRun ? 'Dry run — would have: ' : '';
        $counts['deleted'] = $this->prune($seen, $dryRun);
        $this->logger()->success(sprintf(
            '%s%d created, %d updated, %d skipped, %d deleted, %d collections changed.',
            $prefix,
            $counts['created'],
            $counts['updated'],
            $counts['skipped'],
            $counts['deleted'],
            $counts['collections'],
        ));
    }

    /**
     * The Collecties term for a folder path below private/import.
     *
     * 'Gebouwen/Molens' → the term Molens under the term Gebouwen. Each level is
     * found by name + parent, so Infra under Water and Infra under
     * Landschapselementen stay two terms. Missing terms are created, unless
     * $create is FALSE (dry run): then NULL means "would be created".
     */
    private function termIdForPath(string $relativeDir, bool $create): ?int
    {
        if (isset($this->collectionTerms[$relativeDir])) {
            return $this->collectionTerms[$relativeDir];
        }

        $storage = $this->entityTypeManager->getStorage('taxonomy_term');
        $parentId = 0;   // 0 = top level

        // Walk the path one folder at a time: Gebouwen, then Molens under it.
        foreach (explode('/', $relativeDir) as $name) {
            $existing = $storage->loadByProperties([
                'vid' => self::COLLECTION_VOCABULARY,
                'name' => $name,
                'parent' => $parentId,
            ]);

            if ($existing) {
                $parentId = (int) reset($existing)->id();
                continue;
            }

            // Not there yet. In a dry run, stop: nothing may be created.
            if (!$create) {
                return NULL;
            }

            $term = $storage->create([
                'vid' => self::COLLECTION_VOCABULARY,
                'name' => $name,
                'parent' => [$parentId],
            ]);
            $term->save();
            $this->io()->writeln("term     {$relativeDir}: new collection term '{$name}'");
            $parentId = (int) $term->id();
        }

        return $this->collectionTerms[$relativeDir] = $parentId;
    }

    /**
     * Gives each photo exactly the collections it was found in during this run.
     *
     * @param array<string, array<string, bool>> $collections
     *   File name => [folder path => TRUE, …], e.g.
     *   '20260611-R52_0399-jpg.jpg' => ['Landschapselementen/Rust & uitkijk' => TRUE, …].
     */
    private function syncCollections(array $collections, bool $dryRun): int
    {
        $changed = 0;

        foreach ($collections as $filename => $dirs) {
            $media = $this->findMedia($filename);
            // No media item: a new photo in a dry run (nothing was created).
            if ($media === NULL || !$media->hasField(self::COLLECTION_FIELD)) {
                continue;
            }

            // The term IDs this photo should have. In a dry run a missing term
            // gives NULL; that alone means the photo would change.
            $wanted = [];
            $missing = FALSE;
            foreach (array_keys($dirs) as $dir) {
                $tid = $this->termIdForPath($dir, !$dryRun);
                if ($tid === NULL) {
                    $missing = TRUE;
                } else {
                    $wanted[] = $tid;
                }
            }
            $wanted = array_values(array_unique($wanted));
            sort($wanted);

            // The term IDs it has now.
            $current = array_map('intval', array_column($media->get(self::COLLECTION_FIELD)->getValue(), 'target_id'));
            sort($current);

            // Same set (order doesn't matter, hence the sort): nothing to do.
            if (!$missing && $wanted === $current) {
                continue;
            }

            $dirList = array_keys($dirs);
            sort($dirList);
            $this->io()->writeln("collect  {$filename}: " . implode(', ', $dirList));
            $changed++;

            if (!$dryRun) {
                // Replace the whole list; Drupal stores the new set on save.
                $media->set(self::COLLECTION_FIELD, array_map(static fn(int $tid): array => ['target_id' => $tid], $wanted));
                $media->save();
            }
        }

        return $changed;
    }

    /**
     * Finds the Image media item whose image file has this file name.
     */
    // An entity query: "media of bundle image whose field_media_image points to
    // a File entity with this filename". The file name is the key that links a
    // Lightroom export to its media item. accessCheck(FALSE): Drush runs as no
    // particular user, so don't filter by permissions. Returns the media item,
    // or NULL when there is none.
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
    // Compares the export's modification time with the File entity's changed
    // time, which updateMedia() sets to that same modification time. Equal =
    // already imported; larger = Lightroom re-published it. No file at all →
    // treat as newer, so it gets repaired.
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
    // EXIF writes the time as text without a time zone: "2026:06:11 14:32:05".
    // createFromFormat() reads exactly that pattern; the time zone decides
    // which moment it means. The @ hides warnings for files without EXIF.
    private function shotAt(string $path): ?int
    {
        $exif = @exif_read_data($path, 'EXIF');
        $value = $exif['DateTimeOriginal'] ?? NULL;
        if (!is_string($value)) {
            return NULL;
        }

        // I set the camera to summer and winter time, so its clock shows Dutch time:
        // read it as Amsterdam local time. The time zone in the file
        // (OffsetTimeOriginal) is ignored: the camera leaves it at +01:00.
        $date = \DateTimeImmutable::createFromFormat('Y:m:d H:i:s', $value, new \DateTimeZone(date_default_timezone_get()));

        return $date ? $date->getTimestamp() : NULL;
    }

    /**
     * Copies the file into public files and creates an Image media item for it.
     */
    // Three steps: make sure the month folder exists (public://afbeeldingen/
    // 2026-12), write the photo there and get a File entity back, then create
    // the media item pointing to that file. Saving the media item also runs
    // the presave hooks, so Location and GPS are filled in straight away.
    private function createMedia(string $path, string $filename, string $name): void
    {
        $directory = 'public://afbeeldingen/' . date('Y-m');
        // CREATE_DIRECTORY | MODIFY_PERMISSIONS: two flags combined with | —
        // create the folder if missing, and make it writable if it isn't.
        $this->fileSystem->prepareDirectory(
            $directory,
            FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
        );

        // writeData() saves the bytes as a file AND creates its File entity.
        // FileExists::Replace: same name already there → overwrite it.
        $file = $this->fileRepository->writeData(
            (string) file_get_contents($path),
            "$directory/$filename",
            FileExists::Replace,
        );

        // The media item: name = file name without extension, owned by user 1,
        // published, "Authored on" = the shot time (or now), alt text = name
        // for now: on save the hook fillAlt() replaces it with Lightroom's title.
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
    // A re-published photo keeps its media item and its file name; only the
    // bytes on disk are replaced. An alt text written by hand stays
    // (fillAlt() in LandschapoostMediaHooks).
    private function updateMedia(string $path, MediaInterface $media): void
    {
        $file = $media->get('field_media_image')->entity;
        if (!$file instanceof FileInterface) {
            $this->logger()->warning("Media item {$media->id()} has no file; skipped.");
            return;
        }

        // Copy the new version over the old file, at the same URI.
        $uri = $file->getFileUri();
        $this->fileSystem->copy($path, $uri, FileExists::Replace);

        // Throw away the resized versions (thumbnails etc.) of the old photo;
        // Drupal makes new ones from the new file on the next page view.
        foreach ($this->entityTypeManager->getStorage('image_style')->loadMultiple() as $style) {
            /** @var \Drupal\image\ImageStyleInterface $style */
            $style->flush($uri);
        }

        $file->setSize((int) filesize($path));
        // Remember the source's own time: the next run sees "not newer" (equal),
        // whether or not Drupal would have bumped the changed time itself.
        $file->setChangedTime((int) filemtime($path));
        $file->save();

        // The shot time may have changed in Lightroom too; saving the media item
        // also runs the presave hooks, so Location and GPS follow the new file.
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
        // Load every Image media item and collect the ones to delete.
        $storage = $this->entityTypeManager->getStorage('media');
        $ids = $storage->getQuery()
            ->accessCheck(FALSE)
            ->condition('bundle', 'image')
            ->execute();

        // A media item goes only when its file name was NOT seen in this run
        // AND looks like a Lightroom export. Photos uploaded by hand (other
        // names) are never touched.
        $gone = [];
        foreach ($storage->loadMultiple($ids) as $media) {
            /** @var \Drupal\media\MediaInterface $media */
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

        // Safeguard: more than 10 to delete → ask first (default answer: no).
        if (
            !$dryRun && count($gone) > 10
            && !$this->io()->confirm(sprintf('Delete %d media items whose photo is gone from private/import?', count($gone)), FALSE)
        ) {
            $this->logger()->warning('Nothing deleted.');
            return 0;
        }

        // Delete the media item and its file. [$media, $file] unpacks each pair.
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
