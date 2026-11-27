<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Event;

use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Lets modules change the part number text stored on an order item.
 *
 * @see \Drupal\commerce_customer_part_number\Event\CustomerPartNumberEvents::ORDER_ITEM_PART_NUMBER
 */
class OrderItemPartNumberEvent extends Event {

  /**
   * Constructs an OrderItemPartNumberEvent.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $orderItem
   *   The order item.
   * @param \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface|null $mapping
   *   The owner's mapping for the purchased variation, if any.
   * @param string $value
   *   The text about to be stored; empty to store nothing.
   * @param bool $placing
   *   TRUE while the order is being placed (the final snapshot).
   */
  public function __construct(
    protected OrderItemInterface $orderItem,
    protected ?CustomerPartNumberInterface $mapping,
    protected string $value,
    protected bool $placing,
  ) {}

  /**
   * Gets the order item.
   *
   * @return \Drupal\commerce_order\Entity\OrderItemInterface
   *   The order item.
   */
  public function getOrderItem(): OrderItemInterface {
    return $this->orderItem;
  }

  /**
   * Gets the mapping the value came from.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface|null
   *   The mapping, or NULL when the variation has no part number.
   */
  public function getMapping(): ?CustomerPartNumberInterface {
    return $this->mapping;
  }

  /**
   * Gets the value.
   *
   * @return string
   *   The value.
   */
  public function getValue(): string {
    return $this->value;
  }

  /**
   * Sets the value.
   *
   * @param string $value
   *   The text to store; at most 255 characters are kept.
   *
   * @return $this
   */
  public function setValue(string $value): static {
    $this->value = $value;
    return $this;
  }

  /**
   * Checks whether this is the placement snapshot.
   *
   * @return bool
   *   TRUE while the order is being placed.
   */
  public function isPlacing(): bool {
    return $this->placing;
  }

}
