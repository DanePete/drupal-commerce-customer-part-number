<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Component\Utility\Unicode;
use Drupal\commerce_customer_part_number\Event\CustomerPartNumberEvents;
use Drupal\commerce_customer_part_number\Event\OrderItemPartNumberEvent;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Default order part number applier.
 *
 * The owner comes from the order (its organization or customer), not the
 * current user, so an administrator editing someone's cart stores the
 * customer's part numbers, never their own.
 */
class OrderPartNumberApplier implements OrderPartNumberApplierInterface {

  /**
   * Constructs an OrderPartNumberApplier.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   */
  public function __construct(
    protected ChainOwnerResolverInterface $ownerResolver,
    protected PartNumberLookupInterface $lookup,
    protected EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function apply(OrderInterface $order, bool $placing = FALSE): array {
    $items = array_filter($order->getItems(), static fn (OrderItemInterface $item): bool => $item->hasField(self::FIELD_NAME));
    if (!$items) {
      return [];
    }
    $owner = $this->ownerResolver->resolveForOrder($order);

    $variation_ids = [];
    foreach ($items as $item) {
      if ($this->isVariationItem($item)) {
        $variation_ids[] = (int) $item->getPurchasedEntityId();
      }
    }
    $mappings = $owner && $variation_ids ? $this->lookup->findByVariations($owner, $variation_ids) : [];

    $changed = [];
    foreach ($items as $item) {
      $mapping = $this->isVariationItem($item) ? ($mappings[(int) $item->getPurchasedEntityId()] ?? NULL) : NULL;
      $event = new OrderItemPartNumberEvent($item, $mapping, $mapping ? $mapping->getPartNumber() : '', $placing);
      $this->eventDispatcher->dispatch($event, CustomerPartNumberEvents::ORDER_ITEM_PART_NUMBER);
      $value = Unicode::truncate($event->getValue(), 255);
      $current = (string) $item->get(self::FIELD_NAME)->value;
      if ($value !== $current) {
        $item->set(self::FIELD_NAME, $value === '' ? NULL : $value);
        $changed[] = $item;
      }
    }
    return $changed;
  }

  /**
   * Checks whether an order item was bought as a product variation.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $item
   *   The order item.
   *
   * @return bool
   *   TRUE when the purchased entity is a product variation.
   */
  protected function isVariationItem(OrderItemInterface $item): bool {
    if (!$item->hasPurchasedEntity()) {
      return FALSE;
    }
    $definition = $item->getFieldDefinition('purchased_entity');
    return $definition !== NULL && $definition->getSetting('target_type') === 'commerce_product_variation';
  }

}
