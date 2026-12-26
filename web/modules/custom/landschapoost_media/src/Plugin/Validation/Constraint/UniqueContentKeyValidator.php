<?php

declare(strict_types=1);

namespace Drupal\landschapoost_media\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\landschapoost_media\ContentKey;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Refuses a hike or information post whose group, creation day and subtitle
 * are already used by another one (document 17, section 1.2.2).
 */
final class UniqueContentKeyValidator extends ConstraintValidator implements ContainerInjectionInterface
{
    // #region constructor
    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
    ) {}

    public static function create(ContainerInterface $container): static
    {
        return new static($container->get('entity_type.manager'));
    }
    // #endregion

    // #region validate()
    /**
     * @param mixed $node
     * @param \Drupal\landschapoost_media\Plugin\Validation\Constraint\UniqueContentKey $constraint
     */
    public function validate(mixed $node, Constraint $constraint): void
    {
        if (!$node instanceof NodeInterface || !ContentKey::applies($node)) {
            return;
        }
        $group = ContentKey::group($node);
        $subtitle = ContentKey::subtitle($node);
        if ($group === NULL || $subtitle === '') {
            return;                                 // "required" reports a missing part itself
        }

        // Another item of the same type, same group, same subtitle, created the same day.
        // The subtitle compare ignores capitals (the database's collation).
        [$start, $end] = ContentKey::day($node);
        $query = $this->entityTypeManager->getStorage('node')->getQuery()
            ->accessCheck(FALSE)                    // unpublished ones count too
            ->condition('type', $node->bundle())
            ->condition(ContentKey::GROUP_FIELDS[$node->bundle()], $group->id())
            ->condition(ContentKey::SUBTITLE_FIELD, $subtitle)
            ->condition('created', [$start, $end - 1], 'BETWEEN')
            ->range(0, 1);
        if (!$node->isNew()) {
            $query->condition('nid', $node->id(), '<>');   // editing: not itself
        }
        $ids = $query->execute();
        if (!$ids) {
            return;
        }

        /** @var \Drupal\node\NodeInterface $other */
        $other = $this->entityTypeManager->getStorage('node')->load(reset($ids));
        $this->context->buildViolation($constraint->message)
            ->setParameter('%title', $other->label())
            ->setParameter('%date', date('d-m-Y', (int) $other->getCreatedTime()))
            ->setParameter('%link', $other->toUrl()->toString())
            ->atPath(ContentKey::SUBTITLE_FIELD)    // shown at Ondertitel
            ->addViolation();
    }
    // #endregion
}
