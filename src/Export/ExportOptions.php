<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Export;

use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;

/**
 * What one CSV export contains.
 */
final class ExportOptions {

  /**
   * Constructs ExportOptions.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null $owner
   *   Export only this owner's part numbers; NULL for every owner
   *   (administrators only).
   * @param bool $includeCustomer
   *   TRUE to add the customer_type and customer columns, so the file can be
   *   re-imported for many customers at once.
   * @param string $customerIdentifier
   *   How users are written in the customer column: "id", "mail" or "name".
   * @param string $delimiter
   *   The delimiter.
   */
  public function __construct(
    public readonly ?PartNumberOwner $owner = NULL,
    public readonly bool $includeCustomer = TRUE,
    public readonly string $customerIdentifier = 'id',
    public readonly string $delimiter = ',',
  ) {
    if (!in_array($customerIdentifier, ImportOptions::IDENTIFIERS, TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown customer identifier "%s".', $customerIdentifier));
    }
    if (!in_array($delimiter, [',', ';', "\t", '|'], TRUE)) {
      throw new \InvalidArgumentException('The delimiter must be a comma, a semicolon, a tab or a vertical bar.');
    }
  }

  /**
   * Converts to an array for batch storage.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function toArray(): array {
    return [
      'owner_type' => $this->owner?->entityTypeId,
      'owner_id' => $this->owner?->id,
      'include_customer' => $this->includeCustomer,
      'customer_identifier' => $this->customerIdentifier,
      'delimiter' => $this->delimiter,
    ];
  }

  /**
   * Restores from toArray().
   *
   * @param array<string, mixed> $values
   *   The values.
   *
   * @return self
   *   The options.
   */
  public static function fromArray(array $values): self {
    $owner = isset($values['owner_type'], $values['owner_id']) ? new PartNumberOwner((string) $values['owner_type'], (int) $values['owner_id']) : NULL;
    return new self(
      $owner,
      (bool) ($values['include_customer'] ?? TRUE),
      (string) ($values['customer_identifier'] ?? 'id'),
      (string) ($values['delimiter'] ?? ','),
    );
  }

}
