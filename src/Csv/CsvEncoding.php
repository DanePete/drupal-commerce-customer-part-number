<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Csv;

/**
 * Recognizes and converts the text encoding of CSV files.
 *
 * Spreadsheets save CSV in many encodings: UTF-8 with or without a byte
 * order mark, UTF-16 ("Unicode text" in Excel), and the legacy code page of
 * the computer's language (Windows-1252 in Western Europe and the Americas,
 * Shift_JIS in Japan, and so on). Files are converted to UTF-8 by streaming,
 * so memory use does not grow with the file.
 */
final class CsvEncoding {

  /**
   * Byte order marks, longest first, and the encoding each one announces.
   */
  private const BYTE_ORDER_MARKS = [
    "\x00\x00\xFE\xFF" => 'UTF-32BE',
    "\xFF\xFE\x00\x00" => 'UTF-32LE',
    "\xEF\xBB\xBF" => 'UTF-8',
    "\xFE\xFF" => 'UTF-16BE',
    "\xFF\xFE" => 'UTF-16LE',
  ];

  /**
   * Names mbstring lists that are transfer encodings, not text encodings.
   */
  private const NOT_TEXT = [
    'base64',
    'uuencode',
    'html-entities',
    'html',
    'quoted-printable',
    '7bit',
    '8bit',
    'utf7-imap',
  ];

  /**
   * Bytes converted per read.
   */
  private const CHUNK = 262144;

  /**
   * Reads the byte order mark at the start of a file.
   *
   * @param string $uri
   *   The file.
   *
   * @return array{encoding: string, length: int}|null
   *   The encoding it announces and its length in bytes, or NULL.
   */
  public static function detectBom(string $uri): ?array {
    $head = (string) file_get_contents($uri, FALSE, NULL, 0, 4);
    foreach (self::BYTE_ORDER_MARKS as $bom => $encoding) {
      if (str_starts_with($head, $bom)) {
        return ['encoding' => $encoding, 'length' => strlen($bom)];
      }
    }
    return NULL;
  }

  /**
   * Checks whether an encoding can be converted on this server.
   *
   * Uses mbstring, which Drupal requires, and iconv for the code pages
   * mbstring lacks (Windows-1250 and Windows-1253 to 1258, among others).
   *
   * @param string $encoding
   *   The encoding name.
   *
   * @return bool
   *   TRUE when files in it can be imported.
   */
  public static function isSupported(string $encoding): bool {
    if ($encoding === '' || preg_match('/^[A-Za-z0-9_.:\-#]+$/', $encoding) !== 1 || in_array(strtolower($encoding), self::NOT_TEXT, TRUE)) {
      return FALSE;
    }
    if (self::mbstringName($encoding) !== NULL) {
      return TRUE;
    }
    return function_exists('iconv') && @iconv($encoding, 'UTF-8', 'a') === 'a';
  }

  /**
   * Checks whether a file is valid UTF-8 throughout.
   *
   * @param string $uri
   *   The file.
   * @param int $skip
   *   Bytes to skip at the start (a byte order mark).
   *
   * @return bool
   *   TRUE for valid UTF-8 (pure ASCII included).
   */
  public static function isUtf8(string $uri, int $skip = 0): bool {
    $valid = TRUE;
    self::stream($uri, $skip, 'UTF-8', static function (string $chunk) use (&$valid): bool {
      $valid = mb_check_encoding($chunk, 'UTF-8');
      return $valid;
    });
    return $valid;
  }

  /**
   * Converts a file to UTF-8.
   *
   * @param string $source
   *   The file to convert.
   * @param string $destination
   *   The UTF-8 file to write.
   * @param string $encoding
   *   The source encoding.
   * @param int $skip
   *   Bytes to skip at the start (a byte order mark).
   *
   * @throws \UnexpectedValueException
   *   When the file is not valid text in that encoding.
   * @throws \RuntimeException
   *   When a file cannot be opened.
   */
  public static function convert(string $source, string $destination, string $encoding, int $skip = 0): void {
    $out = is_dir(dirname($destination)) ? @fopen($destination, 'wb') : FALSE;
    if ($out === FALSE) {
      throw new \RuntimeException(sprintf('Cannot open %s for writing.', $destination));
    }
    $mb = self::mbstringName($encoding);
    try {
      self::stream($source, $skip, $encoding, static function (string $chunk) use ($out, $mb, $encoding): bool {
        if ($mb !== NULL) {
          if (!mb_check_encoding($chunk, $mb)) {
            throw new \UnexpectedValueException(sprintf('The file is not valid %s text.', $encoding));
          }
          $converted = mb_convert_encoding($chunk, 'UTF-8', $mb);
        }
        else {
          $converted = @iconv($encoding, 'UTF-8', $chunk);
          if ($converted === FALSE) {
            throw new \UnexpectedValueException(sprintf('The file is not valid %s text.', $encoding));
          }
        }
        fwrite($out, $converted);
        return TRUE;
      });
    }
    finally {
      fclose($out);
    }
  }

  /**
   * Feeds a file to a callback in chunks that never split a character.
   *
   * UTF-16 and UTF-32 are cut at code unit boundaries, keeping surrogate
   * pairs together. Every other encoding is cut after a line feed: no
   * encoding a CSV file is realistically saved in uses byte 0x0A inside a
   * multibyte character.
   *
   * @param string $uri
   *   The file.
   * @param int $skip
   *   Bytes to skip at the start.
   * @param string $encoding
   *   The file's encoding.
   * @param callable(string): bool $callback
   *   Receives each chunk; returns FALSE to stop.
   */
  private static function stream(string $uri, int $skip, string $encoding, callable $callback): void {
    $in = is_file($uri) && is_readable($uri) ? fopen($uri, 'rb') : FALSE;
    if ($in === FALSE) {
      throw new \RuntimeException(sprintf('Cannot open %s for reading.', $uri));
    }
    try {
      if ($skip > 0) {
        fseek($in, $skip);
      }
      $upper = strtoupper($encoding);
      $unit = str_starts_with($upper, 'UTF-32') || str_starts_with($upper, 'UCS-4') ? 4 : (str_starts_with($upper, 'UTF-16') || str_starts_with($upper, 'UCS-2') ? 2 : 1);
      $big_endian = !str_ends_with($upper, 'LE');
      $buffer = '';
      while (!feof($in)) {
        $buffer .= (string) fread($in, self::CHUNK);
        if (feof($in)) {
          break;
        }
        $cut = self::cutPoint($buffer, $unit, $big_endian);
        if ($cut > 0) {
          if (!$callback(substr($buffer, 0, $cut))) {
            return;
          }
          $buffer = substr($buffer, $cut);
        }
      }
      if ($buffer !== '') {
        $callback($buffer);
      }
    }
    finally {
      fclose($in);
    }
  }

  /**
   * Finds where a buffer can be cut without splitting a character.
   *
   * @param string $buffer
   *   The bytes read so far.
   * @param int $unit
   *   The code unit size: 1, 2 or 4.
   * @param bool $big_endian
   *   Byte order of UTF-16.
   *
   * @return int
   *   The number of bytes that can be passed on; 0 to read more first.
   */
  private static function cutPoint(string $buffer, int $unit, bool $big_endian): int {
    $length = strlen($buffer);
    if ($unit === 1) {
      $position = strrpos($buffer, "\n");
      return $position === FALSE ? 0 : $position + 1;
    }
    $cut = $length - $length % $unit;
    if ($unit === 2 && $cut >= 2) {
      $last = substr($buffer, $cut - 2, 2);
      $value = $big_endian ? (ord($last[0]) << 8) | ord($last[1]) : (ord($last[1]) << 8) | ord($last[0]);
      if ($value >= 0xD800 && $value <= 0xDBFF) {
        // A high surrogate waits for its low half.
        $cut -= 2;
      }
    }
    return $cut;
  }

  /**
   * Returns mbstring's name for an encoding, if mbstring knows it.
   *
   * @param string $encoding
   *   The encoding name.
   *
   * @return string|null
   *   The name to pass to mbstring, or NULL.
   */
  private static function mbstringName(string $encoding): ?string {
    $wanted = strtolower($encoding);
    foreach (mb_list_encodings() as $name) {
      if (in_array(strtolower($name), self::NOT_TEXT, TRUE)) {
        continue;
      }
      if (strtolower($name) === $wanted) {
        return $name;
      }
      foreach (mb_encoding_aliases($name) as $alias) {
        if (strtolower($alias) === $wanted) {
          return $name;
        }
      }
    }
    return NULL;
  }

}
