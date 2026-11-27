<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Csv;

/**
 * Guards CSV cells against formula injection, in both directions.
 *
 * Spreadsheet programs run a cell that starts with "=", "+", "-", "@", a tab
 * or a carriage return as a formula. Part numbers and descriptions are typed
 * by customers, so an export could otherwise carry a formula from one
 * customer into a staff member's spreadsheet. Following the OWASP advice,
 * such cells are exported with a leading apostrophe, which spreadsheets show
 * as text. The importer removes exactly that apostrophe again, so exporting
 * and re-importing a file changes nothing.
 *
 * @see https://owasp.org/www-community/attacks/CSV_Injection
 */
final class CsvCell {

  /**
   * Characters that make a spreadsheet treat a cell as a formula.
   */
  public const TRIGGERS = ['=', '+', '-', '@', "\t", "\r"];

  /**
   * Makes a value safe to write into a CSV cell.
   *
   * @param string $value
   *   The value.
   *
   * @return string
   *   The value, prefixed with an apostrophe if it could run as a formula.
   */
  public static function escape(string $value): string {
    if ($value !== '' && in_array($value[0], self::TRIGGERS, TRUE)) {
      return "'" . $value;
    }
    return $value;
  }

  /**
   * Reverses escape() on an imported cell.
   *
   * @param string $value
   *   The cell as read.
   *
   * @return string
   *   The value without the protective apostrophe. A genuine leading
   *   apostrophe is kept unless it precedes a formula trigger.
   */
  public static function unescape(string $value): string {
    if (strlen($value) > 1 && $value[0] === "'" && in_array($value[1], self::TRIGGERS, TRUE)) {
      return substr($value, 1);
    }
    return $value;
  }

}
