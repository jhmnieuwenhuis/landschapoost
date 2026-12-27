<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\landschapoost_media\ContentAddress;
use Drupal\landschapoost_media\ContentKey;
use Drupal\node\NodeInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Gives existing hikes and information posts their readable address
 * (document 18, part 11, piece 5e). New ones get it when they are saved, so
 * this is only needed once, or after a plaats or Onderwerp got another name.
 */
final class AddressCommands extends DrushCommands
{
    use AutowireTrait;

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly ContentAddress $address,
    ) {
        parent::__construct();
    }

    #[CLI\Command(name: 'landschapoost:addresses', aliases: ['lo-addresses'])]
    #[CLI\Usage(name: 'drush landschapoost:addresses', description: 'Make the missing or changed addresses.')]
    public function addresses(): void
    {
        $storage = $this->entityTypeManager->getStorage('node');
        $ids = $storage->getQuery()->accessCheck(FALSE)
            ->condition('type', array_keys(ContentKey::GROUP_FIELDS), 'IN')
            ->execute();

        $made = 0;
        foreach ($storage->loadMultiple($ids) as $node) {
            if ($node instanceof NodeInterface && $this->address->update($node)) {
                $made++;
            }
        }
        $this->logger()->success(count($ids) . " hikes and posts checked, $made new address(es).");
    }
}
