<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Import;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;

/**
 * Remembers which part numbers and products one import run has already seen.
 *
 * A file that names the same part number, or the same product, twice for one
 * customer is refused on the second row. Keeping every row's hash in the
 * batch state would make each of the thousand requests of a big import
 * read and write megabytes (the batch table row grows with the file), so
 * the hashes live in a table of this module's own instead: a row is looked
 * up and added by primary key, and the cost of a step no longer depends on
 * how far into the file it is.
 *
 * The hashes are 128-bit (xxh128), so two different rows are never taken for
 * duplicates in any file the row limit allows.
 */
class SeenRows {

  /**
   * The table.
   */
  public const TABLE = 'commerce_customer_part_number_import_seen';

  /**
   * Rows left by an import that never finished are removed after this long.
   */
  public const MAX_AGE = 86400;

  /**
   * Constructs SeenRows.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
  ) {}

  /**
   * Starts a run.
   *
   * @return string
   *   An unguessable run ID to pass to every other method.
   */
  public function newRun(): string {
    return bin2hex(random_bytes(16));
  }

  /**
   * Hashes a value for this table.
   *
   * @param string $value
   *   Anything that identifies what must be unique in the file.
   *
   * @return string
   *   32 hexadecimal characters.
   */
  public function hash(string $value): string {
    return hash('xxh128', $value);
  }

  /**
   * Finds the rows that already used some hashes.
   *
   * @param string $run
   *   The run ID.
   * @param string[] $hashes
   *   The hashes to look for.
   *
   * @return array<string, int>
   *   The first row number that used each hash found, keyed by hash.
   */
  public function find(string $run, array $hashes): array {
    if (!$hashes) {
      return [];
    }
    $result = $this->database->select(self::TABLE, 's')
      ->fields('s', ['seen_hash', 'row_number'])
      ->condition('run_id', $run)
      ->condition('seen_hash', $hashes, 'IN')
      ->execute();
    $found = [];
    foreach ($result as $record) {
      $found[(string) $record->seen_hash] = (int) $record->row_number;
    }
    return $found;
  }

  /**
   * Records hashes as used by a row.
   *
   * @param string $run
   *   The run ID.
   * @param string[] $hashes
   *   The hashes.
   * @param int $row
   *   The row number in the file.
   */
  public function add(string $run, array $hashes, int $row): void {
    $insert = $this->database->insert(self::TABLE)->fields(['run_id', 'seen_hash', 'row_number', 'created']);
    foreach ($hashes as $hash) {
      $insert->values([$run, $hash, $row, $this->time->getRequestTime()]);
    }
    $insert->execute();
  }

  /**
   * Forgets a run.
   *
   * @param string $run
   *   The run ID.
   */
  public function purge(string $run): void {
    $this->database->delete(self::TABLE)->condition('run_id', $run)->execute();
  }

  /**
   * Forgets runs that never finished (a closed browser tab, a killed batch).
   *
   * @param int $max_age
   *   The age in seconds.
   *
   * @return int
   *   How many rows were removed.
   */
  public function purgeStale(int $max_age = self::MAX_AGE): int {
    return (int) $this->database->delete(self::TABLE)
      ->condition('created', $this->time->getRequestTime() - $max_age, '<')
      ->execute();
  }

}
