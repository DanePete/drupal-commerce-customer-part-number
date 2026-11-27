<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number_test\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Drupal\commerce_customer_part_number\Event\CustomerPartNumberEvents;
use Drupal\commerce_customer_part_number\Event\ImportHeaderEvent;
use Drupal\commerce_customer_part_number\Event\ImportRowEvent;
use Drupal\commerce_customer_part_number\Event\OrderItemPartNumberEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Exercises the module's events from tests, switched on through state.
 */
class TestSubscriber implements EventSubscriberInterface {

  public const STATE = 'commerce_customer_part_number_test.events';

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      CustomerPartNumberEvents::ORDER_ITEM_PART_NUMBER => 'onOrderItem',
      CustomerPartNumberEvents::IMPORT_HEADER => 'onImportHeader',
      CustomerPartNumberEvents::IMPORT_ROW => 'onImportRow',
    ];
  }

  /**
   * Appends the description to the stored part number.
   */
  public function onOrderItem(OrderItemPartNumberEvent $event): void {
    if (!$this->state->get(self::STATE) || !$event->getMapping()) {
      return;
    }
    $description = $event->getMapping()->getDescription();
    if ($description !== '') {
      $event->setValue($event->getValue() . ' (' . $description . ')' . ($event->isPlacing() ? ' [placed]' : ''));
    }
  }

  /**
   * Maps an ERP-style heading onto the part number column.
   *
   * @param \Drupal\commerce_customer_part_number\Event\ImportHeaderEvent $event
   *   The event.
   */
  public function onImportHeader(ImportHeaderEvent $event): void {
    if (!$this->state->get(self::STATE)) {
      return;
    }
    $columns = $event->getColumns();
    if (isset($columns['buyer_item']) && !isset($columns['part_number'])) {
      $columns['part_number'] = $columns['buyer_item'];
      $event->setColumns($columns);
    }
  }

  /**
   * Strips an ERP prefix and rejects a marker SKU.
   *
   * @param \Drupal\commerce_customer_part_number\Event\ImportRowEvent $event
   *   The event.
   */
  public function onImportRow(ImportRowEvent $event): void {
    if (!$this->state->get(self::STATE)) {
      return;
    }
    $row = $event->getRow();
    if (str_starts_with($row['part_number'] ?? '', 'ERP:')) {
      $row['part_number'] = substr($row['part_number'], 4);
      $event->setRow($row);
    }
    if (($row['sku'] ?? '') === 'REJECT-ME') {
      $event->setError('Rejected by the test subscriber.');
    }
  }

}
