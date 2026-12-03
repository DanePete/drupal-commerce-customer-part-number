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
    return self::runsAsFormula($value) ? "'" . $value : $value;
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
    if (strlen($value) > 1 && $value[0] === "'" && self::runsAsFormula(substr($value, 1))) {
      return substr($value, 1);
    }
    return $value;
  }

  /**
   * Checks whether a value needs the protective apostrophe.
   *
   * A value that already starts with apostrophes before a trigger ("'-5")
   * needs one more, so that unescape() removes only the added one and the
   * value comes back as it was.
   *
   * @param string $value
   *   The value.
   *
   * @return bool
   *   TRUE when the value, after any leading apostrophes, starts with a
   *   trigger.
   */
  private static function runsAsFormula(string $value): bool {
    $rest = ltrim($value, "'");
    return $rest !== '' && in_array($rest[0], self::TRIGGERS, TRUE);
  }

}
