<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\file\FileInterface;
use Drupal\landschapoost_media\ContentKey;
use Drupal\landschapoost_media\GpxCleaner;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Cleans the GPX file of a hike when the hike is saved
 * (document 18, part 11, piece 4d2).
 */
final class GpxHooks
{
    // #region constructor
    public function __construct(
        private readonly FileSystemInterface $fileSystem,
        // Core has no alias for this one by type, so by its name.
        #[Autowire(service: 'transliteration')]
        private readonly TransliterationInterface $transliteration,
        private readonly MessengerInterface $messenger,
    ) {}
    // #endregion

    // #region nodePresave() — replace the uploaded file by the cleaned one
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
            return;
        }

        $title = ContentKey::title($node) ?? (string) $node->getTitle();
        $old = $file->getFileUri();
        try {
            $gpx = is_file($old) ? (string) file_get_contents($old) : '';
            $clean = GpxCleaner::clean($gpx, $title);
            if ($clean === NULL) {
                return;
            }
            // A new name too: the app's file name holds the date and time.
            // 'Hellendoorn: Langs de Regge' → hellendoorn-langs-de-regge.gpx
            $new = $this->fileSystem->saveData(
                $clean,
                dirname($old) . '/' . $this->slug($title) . '.gpx',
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

    // #region slug() — a title as a file name
    private function slug(string $title): string
    {
        $ascii = strtolower($this->transliteration->transliterate($title, 'nl', '-'));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $ascii), '-');
        return $slug === '' ? 'wandeling' : substr($slug, 0, 100);
    }
    // #endregion
}
