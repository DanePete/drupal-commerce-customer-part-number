<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Import;

/**
 * Imports part numbers from a CSV file, a chunk at a time.
 *
 * The state array is plain data, so the Batch API, Drush and an ERP sync
 * script can all drive the same import: call start(), then processChunk()
 * until $state['finished'] is TRUE.
 *
 * Columns (headings are case-insensitive; the order does not matter):
 * - part_number (required): the customer's part number.
 * - sku (required): the product variation's SKU.
 * - description (optional): the customer's description. An empty cell
 *   clears it; leaving the column out keeps existing descriptions.
 * - customer (required unless one customer is chosen for the whole file):
 *   the user ID, email address or username, as chosen by the options.
 * - customer_type (optional): the owner entity type, "user" by default.
 *
 * Any text encoding is accepted (see ImportOptions::$encoding): files that
 * are not UTF-8 are converted to a UTF-8 copy first, which is deleted when
 * the import finishes. The delimiter can be detected from the header row.
 */
interface PartNumberImporterInterface {

  /**
   * The most error rows kept for the report; the rest are only counted.
   */
  public const MAX_REPORTED_ERRORS = 1000;

  /**
   * Prepares the state for a file, refusing files that are too large.
   *
   * Converts the file to UTF-8 when needed and detects the delimiter.
   *
   * @param string $uri
   *   The file URI or path.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   *
   * @return array<string, mixed>
   *   The initial state. If "fatal" is set the import cannot run.
   */
  public function start(string $uri, ImportOptions $options): array;

  /**
   * Imports the next chunk of rows.
   *
   * @param string $uri
   *   The file URI or path.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   * @param array<string, mixed> $state
   *   The state from start() or the previous call.
   * @param int $limit
   *   The most rows to process in this call.
   *
   * @return array<string, mixed>
   *   The updated state. Keys: offset, row, total, columns, counts (created,
   *   updated, unchanged, skipped, failed), errors (list of row,
   *   part_number, sku, message), error_total, finished, fatal, encoding,
   *   delimiter, uri (the UTF-8 copy being read, if any).
   */
  public function processChunk(string $uri, ImportOptions $options, array $state, int $limit = 100): array;

  /**
   * Imports a whole file in one go, for Drush and tests.
   *
   * @param string $uri
   *   The file URI or path.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   *
   * @return array<string, mixed>
   *   The final state.
   */
  public function importFile(string $uri, ImportOptions $options): array;

}
