<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * No second hike or information post with the same group, creation day and
 * subtitle (document 17, section 1.2.2). The check: UniqueContentKeyValidator.
 */
#[Constraint(
    id: 'LandschapoostUniqueContentKey',
    label: new TranslatableMarkup('Unique group + day + subtitle'),
    type: 'entity:node',
)]
final class UniqueContentKey extends SymfonyConstraint
{
    // Shown on the form, under Ondertitel. Dutch: I'm the only one who sees
    // it, but it sits between the Dutch field labels.
    public string $message = 'Er bestaat al "%title" van %date (%link). Kies een andere ondertitel.';
}
