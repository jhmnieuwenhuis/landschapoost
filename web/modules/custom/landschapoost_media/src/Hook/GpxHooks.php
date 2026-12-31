<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\file\FileInterface;
use Drupal\landschapoost_media\ContentKey;
use Drupal\landschapoost_media\GpxCleaner;
use Drupal\landschapoost_media\RoutePoints;
use Drupal\landschapoost_media\Slugger;
use Drupal\node\NodeInterface;

/**
 * Cleans the GPX file of a hike when the hike is saved, and writes my points on
 * the map into it (document 18, part 11, pieces 4d2 and 4g). Without a GPX file
 * the points go too (31 December 2026).
 */
final class GpxHooks
{
    // #region constructor
    public function __construct(
        private readonly FileSystemInterface $fileSystem,
        private readonly Slugger $slugger,
        private readonly MessengerInterface $messenger,
    ) {}
    // #endregion

    // #region nodePresave() — clean the file, then put my points in it
    /**
     * Implements hook_ENTITY_TYPE_presave() for node.
     */
    // On every save, so a file from before this piece is cleaned too. A cleaned
    // file is recognised and left alone.
    #[Hook('node_presave')]
    public function nodePresave(NodeInterface $node): void
    {
        if ($node->bundle() !== 'hike' || !$node->hasField('field_gpx')) {
            return;
        }
        $file = $node->get('field_gpx')->entity;
        if (!$file instanceof FileInterface) {
            $this->forgetPoints($node);
            return;
        }

        $this->clean($file, ContentKey::title($node) ?? (string) $node->getTitle());
        $this->addPoints($file, $node);
    }
    // #endregion

    // #region clean() — replace the uploaded file by the cleaned one
    private function clean(FileInterface $file, string $title): void
    {
        $old = $file->getFileUri();
        try {
            $clean = GpxCleaner::clean($this->read($file), $title);
            if ($clean === NULL) {
                return;
            }
            // A new name too: the app's file name holds the date and time.
            // 'Hellendoorn: Langs de Regge' → hellendoorn-langs-de-regge.gpx
            $new = $this->fileSystem->saveData(
                $clean,
                dirname($old) . '/' . ($this->slugger->slug($title) ?: 'wandeling') . '.gpx',
                FileExists::Rename,                     // taken: …_0.gpx
            );
            // The same File item keeps pointing to it, now under its new name.
            $file->setFileUri($new);
            $file->setFilename(basename($new));
            $file->save();
            $this->fileSystem->delete($old);
            $this->messenger->addStatus('GPX file cleaned: times and speed removed, saved as ' . basename($new) . '.');
        }
        catch (\RuntimeException $e) {
            // The hike itself is saved; the file stays as it was uploaded.
            $this->messenger->addWarning('GPX file NOT cleaned, it may still hold times: ' . $e->getMessage() . '.');
        }
    }
    // #endregion

    // #region forgetPoints() — no GPX file, no points
    // Decided 31 December 2026: the points belong to the route. A GPX file
    // removed and saved = a new route to come, so the old points mustn't
    // reappear on it. A file replaced in one go (remove + upload before saving)
    // keeps them: usually a corrected version of the same route.
    private function forgetPoints(NodeInterface $node): void
    {
        if (!$node->hasField(RoutePoints::FIELD) || $node->get(RoutePoints::FIELD)->isEmpty()) {
            return;
        }
        $node->set(RoutePoints::FIELD, NULL);
        $this->messenger->addStatus('No GPX file: the points on the map are removed too.');
    }
    // #endregion

    // #region addPoints() — my points on the map also in the download
    private function addPoints(FileInterface $file, NodeInterface $node): void
    {
        if (!$node->hasField(RoutePoints::FIELD)) {
            return;
        }
        try {
            $points = RoutePoints::parse((string) $node->get(RoutePoints::FIELD)->value);
            $gpx = GpxCleaner::withPoints($this->read($file), $points);
            if ($gpx === NULL) {
                return;                                 // the same points as before
            }
            $this->fileSystem->saveData($gpx, $file->getFileUri(), FileExists::Replace);
            $file->save();                              // the new size and date
            $this->messenger->addStatus('GPX file updated: ' . count($points) . ' point(s) of the map in it.');
        }
        catch (\JsonException | \RuntimeException $e) {
            $this->messenger->addWarning('Points NOT written to the GPX file: ' . $e->getMessage() . '.');
        }
    }

    private function read(FileInterface $file): string
    {
        return is_file($file->getFileUri()) ? (string) file_get_contents($file->getFileUri()) : '';
    }
    // #endregion
}
