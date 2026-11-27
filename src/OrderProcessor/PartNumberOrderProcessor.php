<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\OrderProcessor;

use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\OrderProcessorInterface;

/**
 * Keeps cart items showing the owner's current part numbers.
 *
 * Commerce runs order processors on every refresh of a draft order and then
 * saves the items that changed, so the cart and checkout summary follow
 * edits to the mappings without this module saving anything itself.
 */
class PartNumberOrderProcessor implements OrderProcessorInterface {

  /**
   * Constructs a PartNumberOrderProcessor.
   *
   * @param \Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface $applier
   *   The applier.
   */
  public function __construct(
    protected OrderPartNumberApplierInterface $applier,
  ) {}

  /**
   * Updates the items' part numbers.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The draft order.
   */
  public function process(OrderInterface $order): void {
    $this->applier->apply($order);
  }

}
