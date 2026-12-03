<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\QuickOrder;

/**
 * Adds products to the current user's cart by their own part numbers.
 */
interface PartNumberCartInterface {

  /**
   * Resolves and checks lines without touching the cart.
   *
   * @param list<array{line: int, part_number: string, quantity: string, unsplit?: string}> $lines
   *   Lines from QuickOrderParser::parse(). A line with "unsplit" is refused
   *   when that whole text is also one of the customer's part numbers, as
   *   the line then names two different orders.
   *
   * @return array{items: list<array{line: int, part_number: string, order_item: \Drupal\commerce_order\Entity\OrderItemInterface, store: \Drupal\commerce_store\Entity\StoreInterface}>, errors: list<array{line: int, message: \Drupal\Core\StringTranslation\TranslatableMarkup|string}>}
   *   Ready-to-add order items, and per-line errors (without the line
   *   number in the text) that only ever describe the current customer's
   *   own part numbers.
   */
  public function prepare(array $lines): array;

  /**
   * Adds prepared items to the right carts.
   *
   * @param list<array{line: int, part_number: string, order_item: \Drupal\commerce_order\Entity\OrderItemInterface, store: \Drupal\commerce_store\Entity\StoreInterface}> $items
   *   Items from prepare().
   *
   * @return \Drupal\commerce_order\Entity\OrderItemInterface[]
   *   The saved order items.
   */
  public function add(array $items): array;

}
