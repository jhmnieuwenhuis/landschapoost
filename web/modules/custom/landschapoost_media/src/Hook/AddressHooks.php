<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\landschapoost_media\ContentAddress;
use Drupal\landschapoost_media\ContentKey;
use Drupal\node\NodeInterface;

/**
 * Keeps the readable address of hikes and information posts up to date
 * (document 18, part 11, piece 5e). The rule itself: ContentAddress.
 */
final class AddressHooks
{
    public function __construct(
        private readonly ContentAddress $address,
    ) {}

    // #region after every save: the address follows place, date and subtitle
    #[Hook('node_insert')]
    #[Hook('node_update')]
    public function nodeSaved(NodeInterface $node): void
    {
        $this->address->update($node);
    }
    // #endregion

    // #region the edit form: no box for the address, it is made automatically
    /**
     * Implements hook_form_BASE_FORM_ID_alter() for node_form.
     */
    #[Hook('form_node_form_alter')]
    public function nodeFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void
    {
        $node = $form_state->getFormObject()->getEntity();
        if ($node instanceof NodeInterface && ContentKey::applies($node) && isset($form['path'])) {
            $form['path']['#access'] = FALSE;
        }
    }
    // #endregion
}
