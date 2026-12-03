<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\QuickOrder;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Parses pasted "part number, quantity" lines.
 *
 * Separators are a tab (what a spreadsheet pastes), a comma or a semicolon;
 * the last one on the line splits off the quantity. On a line with a tab,
 * only the tab separates, so part numbers containing commas can be pasted.
 * Spaces are never a separator, because part numbers contain spaces
 * ("AB 100") and guessing would order the wrong quantity of the wrong part.
 */
class QuickOrderParser {

  /**
   * The largest quantity one line may order.
   */
  public const MAX_QUANTITY = '999999';

  /**
   * Parses the text.
   *
   * @param string $text
   *   The pasted text.
   * @param int $max_lines
   *   The most non-empty lines accepted.
   *
   * @return array{lines: list<array{line: int, part_number: string, quantity: string, unsplit?: string}>, errors: list<array{line: int, message: \Drupal\Core\StringTranslation\TranslatableMarkup}>}
   *   Parsed lines and errors, both with 1-based line numbers (0 for an
   *   error about the whole text). Messages do not repeat the line number.
   *   A line split at a comma or semicolon also has "unsplit", the whole
   *   line, since part numbers can contain those characters: "R1,5" is part
   *   number "R1" with quantity 5, unless "R1,5" is itself a part number.
   */
  public function parse(string $text, int $max_lines): array {
    $lines = [];
    $errors = [];
    if (!mb_check_encoding($text, 'UTF-8')) {
      return [
        'lines' => [],
        'errors' => [['line' => 0, 'message' => new TranslatableMarkup('The text is not valid UTF-8.')]],
      ];
    }
    $physical = preg_split('/\r\n|\r|\n/', $text) ?: [];
    $count = 0;
    foreach ($physical as $index => $raw) {
      $line_number = $index + 1;
      $raw = trim($raw);
      if ($raw === '') {
        continue;
      }
      $count++;
      if ($count > $max_lines) {
        $errors[] = [
          'line' => $line_number,
          'message' => new TranslatableMarkup('Only @max lines can be ordered at once.', ['@max' => $max_lines]),
        ];
        break;
      }

      $part_number = $raw;
      $quantity = '1';
      $split = FALSE;
      // A tab wins over semicolons, and a semicolon over commas: a
      // spreadsheet paste can then carry part numbers that contain commas
      // ("AB,12<tab>3"), and "AB-1; 2,5" orders two and a half where the
      // comma is the decimal separator.
      $separator = match (TRUE) {
        str_contains($raw, "\t") => '\t',
        str_contains($raw, ';') => ';',
        default => ',',
      };
      if (preg_match('/^(.*)' . $separator . '\s*([^' . $separator . ']*)$/u', $raw, $matches)) {
        $part_number = trim($matches[1]);
        $quantity = trim($matches[2]);
        if ($quantity === '') {
          $quantity = '1';
        }
        // A tab never occurs inside a part number; a comma or semicolon may.
        $split = $separator !== '\t';
      }
      if ($part_number === '') {
        $errors[] = [
          'line' => $line_number,
          'message' => new TranslatableMarkup('There is no part number.'),
        ];
        continue;
      }
      $normalized_quantity = $this->normalizeQuantity($quantity);
      if ($normalized_quantity === NULL) {
        $errors[] = [
          'line' => $line_number,
          'message' => new TranslatableMarkup('"@quantity" is not a valid quantity.', ['@quantity' => $quantity]),
        ];
        continue;
      }
      $line = [
        'line' => $line_number,
        'part_number' => $part_number,
        'quantity' => $normalized_quantity,
      ];
      if ($split) {
        $line['unsplit'] = $raw;
      }
      $lines[] = $line;
    }
    return ['lines' => $lines, 'errors' => $errors];
  }

  /**
   * Validates and normalizes a quantity.
   *
   * Commerce stores quantities with two decimals, so up to two are allowed;
   * zero, negatives, exponents and thousands separators are rejected.
   *
   * @param string $quantity
   *   The quantity as typed.
   *
   * @return string|null
   *   The quantity, or NULL when invalid.
   */
  public function normalizeQuantity(string $quantity): ?string {
    $quantity = $this->asciiDigits(trim($quantity));
    // A decimal comma ("2,5") is read as a decimal point. Three digits after
    // either ("1,000", "1.000") could be a thousands separator and are
    // refused rather than guessed.
    if (preg_match('/^\d{1,6},\d{1,2}$/', $quantity)) {
      $quantity = str_replace(',', '.', $quantity);
    }
    if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $quantity)) {
      return NULL;
    }
    $trimmed = ltrim($quantity, '0');
    if (str_contains($trimmed, '.')) {
      $trimmed = rtrim(rtrim($trimmed, '0'), '.');
    }
    if ($trimmed === '' || $trimmed[0] === '.') {
      $trimmed = '0' . $trimmed;
    }
    if ((float) $trimmed <= 0) {
      return NULL;
    }
    return $trimmed;
  }

  /**
   * Turns decimal digits of any script into ASCII digits.
   *
   * Buyers typing on Arabic, Persian, Indic or Japanese keyboards enter
   * "٣", "۳", "३" or "３" for 3.
   *
   * @param string $value
   *   The typed value.
   *
   * @return string
   *   The value with ASCII digits.
   */
  protected function asciiDigits(string $value): string {
    if (preg_match('/[^\x00-\x7F]/', $value) !== 1) {
      return $value;
    }
    return (string) preg_replace_callback('/\p{Nd}/u', static function (array $match): string {
      $code_point = mb_ord($match[0], 'UTF-8');
      if (class_exists(\IntlChar::class)) {
        $digit = \IntlChar::charDigitValue($code_point);
        return $digit >= 0 ? (string) $digit : $match[0];
      }
      // Without intl: the zero of the common blocks of ten digits.
      $zeros = [
        0xFF10, 0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6,
        0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0E50, 0x0ED0, 0x0F20,
        0x1040, 0x17E0, 0x1810,
      ];
      foreach ($zeros as $zero) {
        if ($code_point >= $zero && $code_point <= $zero + 9) {
          return (string) ($code_point - $zero);
        }
      }
      return $match[0];
    }, $value);
  }

}
