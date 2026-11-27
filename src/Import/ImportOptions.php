<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Import;

use Drupal\commerce_customer_part_number\Csv\CsvEncoding;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;

/**
 * How one CSV import behaves.
 *
 * Kept as plain values so batch operations can carry it between requests.
 */
final class ImportOptions {

  /**
   * Creates new part numbers and updates existing ones.
   */
  public const MODE_UPSERT = 'upsert';

  /**
   * Creates new part numbers and leaves existing ones untouched.
   */
  public const MODE_CREATE = 'create';

  /**
   * Delimiters a file can use; '' detects it from the header row.
   */
  public const DELIMITERS = ['', ',', ';', "\t", '|'];

  /**
   * Customer identifiers accepted in the "customer" column for users.
   */
  public const IDENTIFIERS = ['id', 'mail', 'name'];

  /**
   * Constructs ImportOptions.
   *
   * @param string $mode
   *   One of the MODE_* constants.
   * @param bool $dryRun
   *   TRUE to validate every row and save nothing.
   * @param string $delimiter
   *   The CSV delimiter: ",", ";", a tab or "|"; '' to detect it from the
   *   header row.
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null $owner
   *   The owner of every row; NULL to read it from the "customer" column.
   *   Always set for a customer's own import.
   * @param string $customerIdentifier
   *   How the "customer" column names a user: "id", "mail" or "name".
   * @param int|null $accountId
   *   For a customer's own import, the importing user: products they cannot
   *   view are reported as unknown SKUs.
   * @param string $encoding
   *   The file's text encoding, as mbstring or iconv name it, or "auto":
   *   UTF-8, or whatever a byte order mark announces (UTF-16 from Excel's
   *   "Unicode text"). A byte order mark always wins.
   */
  public function __construct(
    public readonly string $mode = self::MODE_UPSERT,
    public readonly bool $dryRun = FALSE,
    public readonly string $delimiter = '',
    public readonly ?PartNumberOwner $owner = NULL,
    public readonly string $customerIdentifier = 'id',
    public readonly ?int $accountId = NULL,
    public readonly string $encoding = 'auto',
  ) {
    if (!in_array($mode, [self::MODE_UPSERT, self::MODE_CREATE], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown import mode "%s".', $mode));
    }
    if (!in_array($delimiter, self::DELIMITERS, TRUE)) {
      throw new \InvalidArgumentException('The delimiter must be a comma, a semicolon, a tab, a vertical bar, or empty to detect it.');
    }
    if ($encoding !== 'auto' && !CsvEncoding::isSupported($encoding)) {
      throw new \InvalidArgumentException(sprintf('This server cannot read the encoding "%s".', $encoding));
    }
    if (!in_array($customerIdentifier, self::IDENTIFIERS, TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unknown customer identifier "%s".', $customerIdentifier));
    }
    if ($accountId !== NULL && $owner === NULL) {
      throw new \InvalidArgumentException("A customer's own import must name its owner.");
    }
  }

  /**
   * Checks whether this is a customer importing their own part numbers.
   *
   * @return bool
   *   TRUE for a self-service import.
   */
  public function isSelfService(): bool {
    return $this->accountId !== NULL;
  }

  /**
   * Converts to an array for batch storage.
   *
   * @return array<string, mixed>
   *   The values.
   */
  public function toArray(): array {
    return [
      'mode' => $this->mode,
      'dry_run' => $this->dryRun,
      'delimiter' => $this->delimiter,
      'owner_type' => $this->owner?->entityTypeId,
      'owner_id' => $this->owner?->id,
      'customer_identifier' => $this->customerIdentifier,
      'account_id' => $this->accountId,
      'encoding' => $this->encoding,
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
      (string) ($values['mode'] ?? self::MODE_UPSERT),
      (bool) ($values['dry_run'] ?? FALSE),
      (string) ($values['delimiter'] ?? ''),
      $owner,
      (string) ($values['customer_identifier'] ?? 'id'),
      isset($values['account_id']) ? (int) $values['account_id'] : NULL,
      (string) ($values['encoding'] ?? 'auto'),
    );
  }

}
