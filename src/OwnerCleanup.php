<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;

/**
 * Default cleanup: small deletions inline, large ones queued for cron.
 *
 * A customer with fifty thousand part numbers must not make deleting their
 * account time out, so anything past the inline limit is finished by the
 * queue worker in chunks.
 */
class OwnerCleanup implements OwnerCleanupInterface {

  /**
   * Constructs an OwnerCleanup.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ChainOwnerResolverInterface $ownerResolver,
    protected QueueFactory $queueFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function onEntityDelete(EntityInterface $entity): void {
    $entity_type_id = $entity->getEntityTypeId();
    if ($entity_type_id === 'commerce_customer_part_number') {
      return;
    }
    $id = $entity->id();
    if (!is_numeric($id)) {
      return;
    }
    if ($entity_type_id === 'commerce_product_variation') {
      $field = 'variation';
      $target = ['id' => (int) $id];
    }
    elseif (in_array($entity_type_id, $this->ownerResolver->getOwnerEntityTypeIds(), TRUE)) {
      $field = 'owner';
      $target = ['type' => $entity_type_id, 'id' => (int) $id];
    }
    else {
      return;
    }
    $deleted = $this->deleteChunk($field, $target, static::INLINE_LIMIT);
    if ($deleted === static::INLINE_LIMIT) {
      $this->queueFactory->get(static::QUEUE)->createItem(['field' => $field, 'target' => $target]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function deleteChunk(string $field, array $target, int $limit): int {
    $storage = $this->entityTypeManager->getStorage('commerce_customer_part_number');
    $query = $storage->getQuery()->accessCheck(FALSE)->sort('id')->range(0, $limit);
    if ($field === 'variation') {
      $query->condition('variation', $target['id']);
    }
    elseif ($field === 'owner' && isset($target['type'])) {
      $query->condition('owner_type', $target['type'])->condition('owner_id', $target['id']);
    }
    else {
      throw new \InvalidArgumentException(sprintf('Unknown cleanup field "%s".', $field));
    }
    $ids = $query->execute();
    if (!$ids) {
      return 0;
    }
    $storage->delete($storage->loadMultiple($ids));
    return count($ids);
  }

}
