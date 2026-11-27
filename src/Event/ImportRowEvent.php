<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Event;

use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Lets modules rewrite or reject a CSV row before it is imported.
 *
 * The row is keyed by column name: part_number, sku, description, customer
 * and customer_type, plus any other column under its normalized heading.
 * Headings are mapped once per file by ImportHeaderEvent; this event is for
 * per-row values.
 *
 * @see \Drupal\commerce_customer_part_number\Event\CustomerPartNumberEvents::IMPORT_ROW
 */
class ImportRowEvent extends Event {

  /**
   * The error, if a subscriber rejected the row.
   */
  protected ?string $error = NULL;

  /**
   * Constructs an ImportRowEvent.
   *
   * @param array<string, string> $row
   *   The row.
   * @param int $rowNumber
   *   The 1-based record number in the file (the header is row 1).
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The import options.
   */
  public function __construct(
    protected array $row,
    protected int $rowNumber,
    protected ImportOptions $options,
  ) {}

  /**
   * Gets the row.
   *
   * @return array<string, string>
   *   The row.
   */
  public function getRow(): array {
    return $this->row;
  }

  /**
   * Replaces the row.
   *
   * @param array<string, string> $row
   *   The row.
   *
   * @return $this
   */
  public function setRow(array $row): static {
    $this->row = $row;
    return $this;
  }

  /**
   * Gets the row number.
   *
   * @return int
   *   The row number.
   */
  public function getRowNumber(): int {
    return $this->rowNumber;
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

  /**
   * Rejects the row; it is reported and not imported.
   *
   * @param string $message
   *   The message shown in the import report.
   *
   * @return $this
   */
  public function setError(string $message): static {
    $this->error = $message;
    return $this;
  }

  /**
   * Gets the rejection message.
   *
   * @return string|null
   *   The message, or NULL when the row was not rejected.
   */
  public function getError(): ?string {
    return $this->error;
  }

}
