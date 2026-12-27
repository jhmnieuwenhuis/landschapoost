<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * The lists below a page that lead to other pages (document 18, part 11,
 * piece 6; decided 27 December 2026).
 *
 *   hike:              Informatie onderweg   posts about its Startplaats
 *   information post:  Wandelingen           hikes from its Plaats
 *                      Meer over …           other posts about its Onderwerp
 *
 * These follow by themselves. On the edit form I add pages of my own (they
 * come first), and untick automatic ones I don't want. All of it counts for
 * that page only: nothing changes on the other side.
 */
final class RelatedContent
{
    // #region constants and constructor
    // The automatic links I unticked, on hikes and posts alike.
    public const HIDDEN_FIELD = 'field_hidden_links';

    // Content type => the field with the pages I added myself.
    public const CHOSEN_FIELDS = [
        'hike' => 'field_related_information',
        'information' => 'field_related_hikes',
    ];

    // Where the automatic links come from: the pages of "type" whose "theirs"
    // points to the same term as "mine" on this page.
    private const AUTOMATIC = [
        'hike' => [
            ['type' => 'information', 'mine' => 'field_start_location', 'theirs' => 'field_place', 'overview' => '/informatie', 'filter' => 'plaats'],
        ],
        'information' => [
            ['type' => 'hike', 'mine' => 'field_place', 'theirs' => 'field_start_location', 'overview' => '/wandelingen', 'filter' => 'plaats'],
            ['type' => 'information', 'mine' => 'field_info_subject', 'theirs' => 'field_info_subject', 'overview' => '/informatie', 'filter' => 'onderwerp'],
        ],
    ];

    // More automatic links than this: the newest ones, and a link to the
    // filtered overview. My own always show.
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
        $hidden = $this->hidden($node);
        $lists = [];
        foreach (self::AUTOMATIC[$node->bundle()] ?? [] as $rule) {
            // The list of the other type also holds the pages I added.
            $crosslinks = $rule['type'] !== $node->bundle();
            $chosen = $crosslinks ? $this->chosen($node, $cache) : [];

            $all = $this->automaticIds($node, $rule);
            $cache->addCacheTags(['node_list:' . $rule['type']]);   // a page is added, changed or removed
            $term = $node->get($rule['mine'])->entity;
            if ($term) {
                $cache->addCacheableDependency($term);
            }

            $automatic = array_diff($all, $hidden, array_keys($chosen));
            $storage = $this->entityTypeManager->getStorage('node');
            $pages = $chosen + $storage->loadMultiple(array_slice($automatic, 0, self::SHOWN));
            if ($pages === []) {
                continue;
            }

            $lists[] = [
                'heading' => $crosslinks ? $this->heading($node) : 'Meer over ' . $term->label(),
                'items' => array_values(array_map(fn(NodeInterface $page): array => [
                    // Below "Meer over Kasteel Warmelo" the Ondertitel says enough.
                    'label' => $crosslinks ? (string) $page->getTitle() : ContentKey::subtitle($page),
                    'url' => $page->toUrl()->toString(),
                    'extra' => $page->bundle() === 'hike' ? $this->values->distance($page) : NULL,
                ], $pages)),
                'more' => count($automatic) > self::SHOWN ? [
                    // The number the overview will show: hidden ones, and this
                    // page itself when it is of that type, are in there too.
                    'label' => sprintf(
                        'Alle %d %s',
                        count($all) + ($crosslinks ? 0 : 1),
                        $rule['type'] === 'hike' ? 'wandelingen vanuit ' . $term->label() : 'berichten over ' . $term->label(),
                    ),
                    'url' => Url::fromUserInput($rule['overview'], ['query' => [$rule['filter'] => $term->id()]])->toString(),
                ] : NULL,
            ];
        }
        return $lists;
    }

    // The label comes from Manage fields: change it there, not here.
    private function heading(NodeInterface $node): string
    {
        $field = self::CHOSEN_FIELDS[$node->bundle()];
        if ($node->hasField($field)) {
            return (string) $node->getFieldDefinition($field)->getLabel();
        }
        return $node->bundle() === 'hike' ? 'Informatie onderweg' : 'Wandelingen';
    }
    // #endregion

    // #region chosen() — the pages I added, in my order
    /**
     * @return array<int, \Drupal\node\NodeInterface>
     */
    private function chosen(NodeInterface $node, CacheableMetadata $cache): array
    {
        $field = self::CHOSEN_FIELDS[$node->bundle()] ?? NULL;
        if ($field === NULL || !$node->hasField($field)) {
            return [];                           // code before config, during a deploy
        }
        $pages = [];
        foreach ($node->get($field)->referencedEntities() as $page) {
            // Another title, or unpublished: this list changes. A deleted page
            // is not among the referenced entities any more.
            $cache->addCacheableDependency($page);
            $access = $page->access('view', NULL, TRUE);
            $cache->addCacheableDependency($access);
            if ($page instanceof NodeInterface && $access->isAllowed()) {
                $pages[(int) $page->id()] = $page;
            }
        }
        return $pages;
    }
    // #endregion

    // #region automatic() — every automatic link of a page, for the edit form
    /**
     * @return array<int, string>
     *   Node ID => title, the unticked ones included.
     */
    public function automatic(NodeInterface $node): array
    {
        $titles = [];
        foreach (self::AUTOMATIC[$node->bundle()] ?? [] as $rule) {
            foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($this->automaticIds($node, $rule)) as $id => $page) {
                $titles[(int) $id] = (string) $page->label();
            }
        }
        return $titles;
    }

    /**
     * @param array<string, string> $rule  one of AUTOMATIC
     *
     * @return int[]  the newest first
     */
    private function automaticIds(NodeInterface $node, array $rule): array
    {
        $term = $node->get($rule['mine'])->target_id;
        if (!$term || $node->isNew()) {
            return [];
        }
        $ids = $this->entityTypeManager->getStorage('node')->getQuery()
            ->accessCheck(TRUE)
            ->condition('type', $rule['type'])
            ->condition('status', 1)
            ->condition($rule['theirs'], $term)
            ->condition('nid', $node->id(), '<>')      // not the page itself
            ->sort('created', 'DESC')
            ->execute();
        return array_values(array_map('intval', $ids));
    }
    // #endregion

    // #region hidden() — the automatic links I unticked on this page
    /**
     * @return int[]
     */
    public function hidden(NodeInterface $node): array
    {
        if (!$node->hasField(self::HIDDEN_FIELD)) {
            return [];                           // code before config, during a deploy
        }
        return array_map('intval', array_column($node->get(self::HIDDEN_FIELD)->getValue(), 'target_id'));
    }
    // #endregion
}
