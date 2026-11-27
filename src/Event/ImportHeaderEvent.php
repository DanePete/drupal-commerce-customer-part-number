<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Event;

use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Lets modules map a CSV file's own headings onto the importer's columns.
 *
 * Fired once per file, after the header row is read and before the required
 * columns are checked, so an ERP export with headings such as "buyer_item"
 * can be imported unchanged.
 *
 * @see \Drupal\commerce_customer_part_number\Event\CustomerPartNumberEvents::IMPORT_HEADER
 */
class ImportHeaderEvent extends Event {

  /**
   * Constructs an ImportHeaderEvent.
   *
   * @param array<string, int> $columns
   *   Column indexes keyed by name: the recognized names (part_number, sku,
   *   description, customer, customer_type) and, for other headings, the
   *   heading lower-cased with runs of other characters turned into "_".
   * @param list<string> $header
   *   The header row as read.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The import options.
   */
  public function __construct(
    protected array $columns,
    protected array $header,
    protected ImportOptions $options,
  ) {}

  /**
   * Gets the column map.
   *
   * @return array<string, int>
   *   Column indexes keyed by name.
   */
  public function getColumns(): array {
    return $this->columns;
  }

  /**
   * Replaces the column map.
   *
   * @param array<string, int> $columns
   *   Column indexes keyed by name.
   *
   * @return $this
   */
  public function setColumns(array $columns): static {
    $this->columns = $columns;
    return $this;
  }

  /**
   * Gets the header row as read.
   *
   * @return list<string>
   *   The headings.
   */
  public function getHeader(): array {
    return $this->header;
  }

  /**
   * Gets the import options.
   *
   * @return \Drupal\commerce_customer_part_number\Import\ImportOptions
   *   The options.
   */
  public function getOptions(): ImportOptions {
    return $this->options;
  }

}
