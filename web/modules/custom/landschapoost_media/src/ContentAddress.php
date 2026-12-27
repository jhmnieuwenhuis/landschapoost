<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\node\NodeInterface;

/**
 * The readable address of a hike or information post (document 17, *The unique
 * key*; document 18, part 11, piece 5e; decided 27 December 2026):
 *
 *   /wandelingen/hellendoorn/2026-12-26-langs-de-regge
 *   /informatie/kasteel-warmelo/2026-12-26-de-bouwgeschiedenis
 *
 * Made of the same three parts as the title and the uniqueness check
 * (ContentKey): group, creation day, subtitle.
 */
final class ContentAddress
{
    // #region constants and constructor
    // Content type => the overview the address starts with.
    private const START = [
        'hike' => '/wandelingen',
        'information' => '/informatie',
    ];

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly Slugger $slugger,
    ) {}
    // #endregion

    // #region update() — give the content its address; TRUE when it is a new one
    // An address that was used before is kept: visitors may have shared it.
    // OldAddressSubscriber sends them on from there to the newest one.
    public function update(NodeInterface $node): bool
    {
        $wanted = $this->address($node);
        if ($wanted === NULL || $node->isNew()) {
            return FALSE;
        }

        $storage = $this->entityTypeManager->getStorage('path_alias');
        $path = '/node/' . $node->id();
        $own = $this->aliases($node);

        $address = $this->free($wanted, $path);
        $current = end($own);
        if ($current && $current->getAlias() === $address) {
            return FALSE;
        }

        // Back to an earlier address: remove that one, so it can be the newest again.
        foreach ($own as $alias) {
            if ($alias->getAlias() === $address) {
                $alias->delete();
            }
        }
        $storage->create([
            'path' => $path,
            'alias' => $address,
            // For every language: I am logged in with English, visitors get Dutch.
            'langcode' => LanguageInterface::LANGCODE_NOT_SPECIFIED,
        ])->save();
        return TRUE;
    }
    // #endregion

    // #region all() — every address the content has had, the newest last
    /**
     * Empty for other content types: their address isn't made here.
     *
     * @return string[]
     */
    public function all(NodeInterface $node): array
    {
        if (!isset(self::START[$node->bundle()])) {
            return [];
        }
        return array_values(array_map(static fn(object $alias): string => $alias->getAlias(), $this->aliases($node)));
    }

    /**
     * @return array<int, \Drupal\path_alias\PathAliasInterface>
     */
    private function aliases(NodeInterface $node): array
    {
        $aliases = $this->entityTypeManager->getStorage('path_alias')->loadByProperties(['path' => '/node/' . $node->id()]);
        ksort($aliases);                             // by ID: the newest last, the one in use
        return $aliases;
    }
    // #endregion

    // #region address() — the address by the rule; NULL while a part is missing
    private function address(NodeInterface $node): ?string
    {
        if (!isset(self::START[$node->bundle()]) || !ContentKey::applies($node)) {
            return NULL;
        }
        $group = $this->slugger->slug((string) ContentKey::group($node)?->getName());
        $subtitle = $this->slugger->slug(ContentKey::subtitle($node));
        if ($group === '' || $subtitle === '') {
            return NULL;
        }
        $day = date('Y-m-d', ContentKey::day($node)[0]);
        return self::START[$node->bundle()] . "/$group/$day-$subtitle";
    }
    // #endregion

    // #region free() — the same address with -2 when other content has it
    // Rare: 'De Eik' and 'De eik!' on one day give the same address, although
    // the uniqueness check sees two different subtitles. Also for Laren in
    // Gelderland and Laren in Noord-Holland.
    private function free(string $wanted, string $path): string
    {
        $storage = $this->entityTypeManager->getStorage('path_alias');
        $address = $wanted;
        for ($number = 2; ; $number++) {
            $others = $storage->getQuery()->accessCheck(FALSE)
                ->condition('alias', $address)
                ->condition('path', $path, '<>')
                ->count()
                ->execute();
            if ((int) $others === 0) {
                return $address;
            }
            $address = "$wanted-$number";
        }
    }
    // #endregion
}
