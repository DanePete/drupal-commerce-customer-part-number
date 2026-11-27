<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Csv;

/**
 * Appends rows to a CSV file, one batch step at a time.
 *
 * The file is opened in append mode on every call so a batch can write a
 * large export across many requests without holding it in memory.
 */
final class CsvWriter {

  /**
   * Starts a file: truncates it and writes the byte order mark and header.
   *
   * The UTF-8 byte order mark makes Excel read accented part numbers
   * correctly; the importer strips it.
   *
   * @param string $uri
   *   The file URI or path.
   * @param string[] $header
   *   The column names.
   * @param string $delimiter
   *   The delimiter.
   */
  public static function start(string $uri, array $header, string $delimiter = ','): void {
    $handle = self::open($uri, 'wb');
    fwrite($handle, "\xEF\xBB\xBF");
    self::write($handle, $header, $delimiter);
    fclose($handle);
  }

  /**
   * Appends rows.
   *
   * @param string $uri
   *   The file URI or path.
   * @param array<int, array<int, string>> $rows
   *   The rows; every cell is escaped against formula injection.
   * @param string $delimiter
   *   The delimiter.
   */
  public static function append(string $uri, array $rows, string $delimiter = ','): void {
    if (!$rows) {
      return;
    }
    $handle = self::open($uri, 'ab');
    foreach ($rows as $row) {
      self::write($handle, array_map(CsvCell::escape(...), array_map('strval', $row)), $delimiter);
    }
    fclose($handle);
  }

  /**
   * Opens a file.
   *
   * @param string $uri
   *   The file URI or path.
   * @param string $mode
   *   The fopen() mode.
   *
   * @return resource
   *   The handle.
   */
  private static function open(string $uri, string $mode) {
    // Checked first: an unwritable place is an exception, not a warning.
    // cspell:ignore unwritable
    $writable = file_exists($uri) ? is_writable($uri) : is_writable(dirname($uri));
    $handle = $writable ? fopen($uri, $mode) : FALSE;
    if ($handle === FALSE) {
      throw new \RuntimeException(sprintf('Cannot open %s for writing.', $uri));
    }
    return $handle;
  }

  /**
   * Writes one RFC 4180 record.
   *
   * @param resource $handle
   *   The handle.
   * @param array<int, string> $cells
   *   The cells.
   * @param string $delimiter
   *   The delimiter.
   */
  private static function write($handle, array $cells, string $delimiter): void {
    // An empty escape character gives RFC 4180 quoting, and passing it
    // explicitly avoids the PHP 8.4 deprecation of the default.
    if (fputcsv($handle, $cells, $delimiter, '"', '', "\r\n") === FALSE) {
      throw new \RuntimeException('Cannot write to the CSV file.');
    }
  }

}
