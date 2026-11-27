<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Event;

/**
 * Events dispatched by Commerce Customer Part Number.
 */
final class CustomerPartNumberEvents {

  /**
   * Fired before a part number is written onto an order item.
   *
   * Runs while a cart is refreshed and once more when the order is placed,
   * which is the snapshot that order pages and receipts keep showing.
   * Subscribers may change the stored text, for example to append the
   * customer's description.
   *
   * @see \Drupal\commerce_customer_part_number\Event\OrderItemPartNumberEvent
   */
  public const ORDER_ITEM_PART_NUMBER = 'commerce_customer_part_number.order_item_part_number';

  /**
   * Fired once per CSV file, after its header row is read.
   *
   * Subscribers may map the file's own headings onto the importer's
   * columns before the required columns are checked.
   *
   * @see \Drupal\commerce_customer_part_number\Event\ImportHeaderEvent
   */
  public const IMPORT_HEADER = 'commerce_customer_part_number.import_header';

  /**
   * Fired for every CSV row before it is validated and saved.
   *
   * Subscribers may rewrite values (trim an ERP prefix, look up a
   * customer) or reject the row with their own error.
   *
   * @see \Drupal\commerce_customer_part_number\Event\ImportRowEvent
   */
  public const IMPORT_ROW = 'commerce_customer_part_number.import_row';

}
