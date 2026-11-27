<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Export;

/**
 * Exports part numbers to CSV a chunk at a time.
 *
 * The columns match the importer's, so an export can be edited in a
 * spreadsheet and imported back. Every cell is escaped against formula
 * injection.
 */
interface PartNumberExporterInterface {

  /**
   * Starts an export: writes the header and returns the state.
   *
   * @param string $uri
   *   The destination file; truncated.
   * @param \Drupal\commerce_customer_part_number\Export\ExportOptions $options
   *   The options.
   *
   * @return array<string, mixed>
   *   The state: last_id, written, total, finished.
   */
  public function start(string $uri, ExportOptions $options): array;

  /**
   * Writes the next chunk.
   *
   * @param string $uri
   *   The destination file.
   * @param \Drupal\commerce_customer_part_number\Export\ExportOptions $options
   *   The options.
   * @param array<string, mixed> $state
   *   The state.
   * @param int $limit
   *   The most part numbers to write.
   *
   * @return array<string, mixed>
   *   The updated state.
   */
  public function processChunk(string $uri, ExportOptions $options, array $state, int $limit = 200): array;

  /**
   * Exports everything in one go, for Drush and tests.
   *
   * @param string $uri
   *   The destination file.
   * @param \Drupal\commerce_customer_part_number\Export\ExportOptions $options
   *   The options.
   *
   * @return array<string, mixed>
   *   The final state.
   */
  public function exportFile(string $uri, ExportOptions $options): array;

}
