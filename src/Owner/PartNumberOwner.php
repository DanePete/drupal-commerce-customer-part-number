<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Owner;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;

/**
 * Identifies whose part numbers are meant: a user or an organization.
 *
 * Part numbers belong to the party that buys, which is a user on Commerce 3
 * and, with Commerce 4's organization API, the organization a user buys for.
 * Keeping the owner as an entity type and ID (rather than a user reference)
 * lets one storage model serve both, and lets sites plug in their own
 * customer entity through an owner resolver.
 *
 * Integer IDs only: the owner is stored in an integer column so that it can
 * be joined against user and organization tables on every database driver.
 */
final class PartNumberOwner {

  /**
   * Constructs a PartNumberOwner.
   *
   * @param string $entityTypeId
   *   The owner's entity type ID, for example "user".
   * @param int $id
   *   The owner's entity ID.
   */
  public function __construct(
    public readonly string $entityTypeId,
    public readonly int $id,
  ) {
    if ($entityTypeId === '' || strlen($entityTypeId) > EntityTypeInterface::ID_MAX_LENGTH) {
      throw new \InvalidArgumentException('The owner entity type ID must be between 1 and 32 characters.');
    }
    if ($id < 1) {
      throw new \InvalidArgumentException('The owner ID must be a positive integer.');
    }
  }

  /**
   * Creates an owner from an entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   A saved entity with a positive integer ID.
   *
   * @return self
   *   The owner.
   *
   * @throws \InvalidArgumentException
   *   When the entity has no integer ID.
   */
  public static function fromEntity(EntityInterface $entity): self {
    $id = $entity->id();
    if (!is_numeric($id) || (string) (int) $id !== (string) $id) {
      throw new \InvalidArgumentException(sprintf('Only entities with integer IDs can own part numbers, "%s" has "%s".', $entity->getEntityTypeId(), (string) $id));
    }
    return new self($entity->getEntityTypeId(), (int) $id);
  }

  /**
   * Gets a stable string key, used in cache contexts and tags.
   *
   * @return string
   *   For example "user:42".
   */
  public function key(): string {
    return $this->entityTypeId . ':' . $this->id;
  }

  /**
   * Checks whether two owners are the same party.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null $other
   *   The other owner.
   *
   * @return bool
   *   TRUE when both name the same entity.
   */
  public function equals(?PartNumberOwner $other): bool {
    return $other !== NULL && $other->entityTypeId === $this->entityTypeId && $other->id === $this->id;
  }

}
