<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\EventSubscriber;

use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Freezes the part numbers on an order as it is placed.
 *
 * Placed orders are never refreshed, so what is written here is what the
 * order page, the receipt and any later export show, even if the customer
 * renames or deletes the mapping afterwards. It runs before the transition
 * is saved so the receipt (sent on post_transition) already sees it.
 */
class OrderPlacementSubscriber implements EventSubscriberInterface {

  /**
   * Constructs an OrderPlacementSubscriber.
   *
   * @param \Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface $applier
   *   The applier.
   */
  public function __construct(
    protected OrderPartNumberApplierInterface $applier,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return ['commerce_order.place.pre_transition' => ['onPlace', -50]];
  }

  /**
   * Writes the final part numbers onto the order items.
   *
   * @param \Drupal\state_machine\Event\WorkflowTransitionEvent $event
   *   The transition event.
   */
  public function onPlace(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();
    if (!$order instanceof OrderInterface) {
      return;
    }
    foreach ($this->applier->apply($order, TRUE) as $item) {
      // Order items are their own entities; saving the order does not save
      // them, and saving an item does not re-save the order.
      $item->save();
    }
  }

}
