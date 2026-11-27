<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Csv;

/**
 * Reads a CSV file in byte-offset chunks.
 *
 * Each call reopens the file, seeks to where the last chunk stopped and
 * reads at most a given number of records, so a batch can work through a
 * file of any size with constant memory. Offsets come from ftell() after a
 * complete record, so quoted fields with line breaks are never split.
 */
final class CsvReader {

  /**
   * Counts the records in a file, stopping early past a ceiling.
   *
   * Streams the file once; memory use does not grow with its size.
   *
   * @param string $uri
   *   The file URI or path.
   * @param int $ceiling
   *   Stop counting once this many records have been seen.
   * @param string $delimiter
   *   The delimiter.
   *
   * @return int
   *   The number of non-blank records, at most $ceiling.
   */
  public static function count(string $uri, int $ceiling, string $delimiter = ','): int {
    $handle = self::open($uri);
    try {
      $count = 0;
      while ($count < $ceiling && ($record = fgetcsv($handle, NULL, $delimiter, '"', '')) !== FALSE) {
        if ($record !== [NULL]) {
          $count++;
        }
      }
      return $count;
    }
    finally {
      fclose($handle);
    }
  }

  /**
   * Reads up to $limit records starting at a byte offset.
   *
   * @param string $uri
   *   The file URI or path.
   * @param int $offset
   *   The byte offset to start at; 0 is the beginning (a UTF-8 byte order
   *   mark there is skipped).
   * @param int $limit
   *   The most records to read.
   * @param string $delimiter
   *   The delimiter.
   *
   * @return array{records: list<list<string>>, offset: int, eof: bool}
   *   The records, the offset after the last one, and whether the file
   *   ended.
   */
  public static function read(string $uri, int $offset, int $limit, string $delimiter = ','): array {
    $handle = self::open($uri);
    try {
      if ($offset === 0) {
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
          rewind($handle);
        }
      }
      elseif (fseek($handle, $offset) !== 0) {
        throw new \RuntimeException('Cannot resume reading the CSV file.');
      }
      $records = [];
      while (count($records) < $limit) {
        $record = fgetcsv($handle, NULL, $delimiter, '"', '');
        if ($record === FALSE) {
          break;
        }
        // fgetcsv() returns [NULL] for a blank line.
        if ($record === [NULL]) {
          continue;
        }
        $records[] = array_map(static fn ($cell): string => (string) $cell, $record);
      }
      $position = ftell($handle);
      $eof = feof($handle);
      if (!$eof) {
        // feof() only turns TRUE after a read past the end; peek once.
        $eof = fgetc($handle) === FALSE;
      }
      return [
        'records' => $records,
        'offset' => $position === FALSE ? $offset : $position,
        'eof' => $eof,
      ];
    }
    finally {
      fclose($handle);
    }
  }

  /**
   * Opens a file for reading.
   *
   * Checked first so a missing file is an exception, not a PHP warning.
   *
   * @param string $uri
   *   The file URI or path.
   *
   * @return resource
   *   The handle.
   */
  private static function open(string $uri) {
    $handle = is_file($uri) && is_readable($uri) ? fopen($uri, 'rb') : FALSE;
    if ($handle === FALSE) {
      throw new \RuntimeException(sprintf('Cannot open %s for reading.', $uri));
    }
    return $handle;
  }

}
