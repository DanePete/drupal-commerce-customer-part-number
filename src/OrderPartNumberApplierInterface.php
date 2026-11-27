<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Copies the owner's part numbers onto an order's items.
 */
interface OrderPartNumberApplierInterface {

  /**
   * The order item base field that holds the part number text.
   */
  public const FIELD_NAME = 'customer_part_number';

  /**
   * Sets each item's part number from the order owner's current mappings.
   *
   * Items are changed in memory only; the caller decides when to save.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param bool $placing
   *   TRUE for the placement snapshot.
   *
   * @return \Drupal\commerce_order\Entity\OrderItemInterface[]
   *   The items whose value changed.
   */
  public function apply(OrderInterface $order, bool $placing = FALSE): array;

}
