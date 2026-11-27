<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Entity\EntityInterface;

/**
 * Removes part numbers whose variation or owner has been deleted.
 */
interface OwnerCleanupInterface {

  /**
   * The queue that finishes large deletions on cron.
   */
  public const QUEUE = 'commerce_customer_part_number_cleanup';

  /**
   * How many part numbers are deleted inline before the queue takes over.
   */
  public const INLINE_LIMIT = 100;

  /**
   * Reacts to any entity deletion.
   *
   * Does nothing (and runs no query) unless the entity is a product
   * variation or an entity type that can own part numbers.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The deleted entity.
   */
  public function onEntityDelete(EntityInterface $entity): void;

  /**
   * Deletes up to a limit of part numbers matching a condition.
   *
   * @param string $field
   *   What to match on: "variation" or "owner".
   * @param array{type?: string, id: int} $target
   *   The variation ID, or the owner's type and ID.
   * @param int $limit
   *   The most to delete.
   *
   * @return int
   *   How many were deleted.
   */
  public function deleteChunk(string $field, array $target, int $limit): int;

}
