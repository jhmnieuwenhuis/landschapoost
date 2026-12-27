<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\TermInterface;

/**
 * The lists below a page that lead to other pages (document 18, part 11,
 * piece 6a; decided 27 December 2026). Nothing to fill in: they follow from
 * the Onderwerp and the plaats.
 *
 *   information post:  "Meer over Kasteel Warmelo"   other posts on the subject
 *                      "Wandelingen vanuit Diepenheim"
 *   hike:              "Informatie over Diepenheim"  posts about its Startplaats
 */
final class RelatedContent
{
    // #region constants and constructor
    // More than this: a link to the overview, with its filter set.
    private const SHOWN = 5;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly ContentValues $values,
    ) {}
    // #endregion

    // #region lists() — the lists for one page; a list without items is left out
    /**
     * @return array<int, array{heading: string, items: array<int, array{label: string, url: string, extra: string|null}>, more: array{label: string, url: string}|null}>
     */
    public function lists(NodeInterface $node, CacheableMetadata $cache): array
    {
        $lists = [];
        if ($node->bundle() === 'information') {
            $subject = $node->get('field_info_subject')->entity;
            if ($subject instanceof TermInterface) {
                $lists[] = $this->list(
                    'Meer over ' . $subject->getName(),
                    $node, 'information', 'field_info_subject', $subject,
                    '/informatie', 'onderwerp', 'Alle %d berichten', $cache,
                );
            }
            $place = $node->get('field_place')->entity;
            if ($place instanceof TermInterface) {
                $lists[] = $this->list(
                    'Wandelingen vanuit ' . $place->getName(),
                    $node, 'hike', 'field_start_location', $place,
                    '/wandelingen', 'plaats', 'Alle %d wandelingen', $cache,
                );
            }
        } elseif ($node->bundle() === 'hike') {
            $place = $node->get('field_start_location')->entity;
            if ($place instanceof TermInterface) {
                $lists[] = $this->list(
                    'Informatie over ' . $place->getName(),
                    $node, 'information', 'field_place', $place,
                    '/informatie', 'plaats', 'Alle %d berichten', $cache,
                );
            }
        }
        return array_values(array_filter($lists));
    }
    // #endregion

    // #region list() — one list: the newest items of a type that point to a term
    private function list(
        string $heading,
        NodeInterface $self,
        string $type,
        string $field,
        TermInterface $term,
        string $overview,
        string $filter,
        string $all,
        CacheableMetadata $cache,
    ): ?array {
        $cache->addCacheableDependency($term);
        // Another hike or post is added, changed or removed: this list may change.
        $cache->addCacheTags(["node_list:$type"]);

        $storage = $this->entityTypeManager->getStorage('node');
        $ids = $storage->getQuery()
            ->accessCheck(TRUE)
            ->condition('type', $type)
            ->condition('status', 1)
            ->condition($field, $term->id())
            ->condition('nid', $self->id(), '<>')      // not the page itself
            ->sort('created', 'DESC')
            ->execute();
        if ($ids === []) {
            return NULL;
        }

        $items = [];
        foreach ($storage->loadMultiple(array_slice($ids, 0, self::SHOWN)) as $node) {
            // Within one subject, or from one plaats, the first part of the
            // title is the same for all: the Ondertitel says enough.
            $sameGroup = $field === (ContentKey::GROUP_FIELDS[$type] ?? NULL);
            $items[] = [
                'label' => $sameGroup ? ContentKey::subtitle($node) : (string) $node->getTitle(),
                'url' => $node->toUrl()->toString(),
                'extra' => $type === 'hike' ? $this->values->distance($node) : NULL,
            ];
        }

        // The number on the overview counts this page too, if it is in there.
        $total = count($ids) + ($self->bundle() === $type ? 1 : 0);
        return [
            'heading' => $heading,
            'items' => $items,
            'more' => count($ids) > self::SHOWN ? [
                'label' => sprintf($all, $total),
                'url' => Url::fromUserInput($overview, ['query' => [$filter => $term->id()]])->toString(),
            ] : NULL,
        ];
    }
    // #endregion
}
