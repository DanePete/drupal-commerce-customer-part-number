<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

/**
 * Turns typed part numbers into comparable keys.
 *
 * Buyers type "ab-100 ", "AB-100" and "AB-100" (with a no-break space) and
 * mean the same part. Uniqueness and lookup compare the normalized key; the
 * customer's own spelling is kept for display. Which differences count is
 * configurable (case, spaces, chosen punctuation, Unicode variants); a site
 * can also swap this service for its own rule. Stored keys are rebuilt
 * whenever getRulesFingerprint() changes (see KeyRebuilderInterface).
 */
interface PartNumberNormalizerInterface {

  /**
   * The longest part number accepted, in characters.
   */
  public const MAX_LENGTH = 128;

  /**
   * Tidies a part number for storage and display.
   *
   * Never configurable: it only removes what nobody can see or means, so the
   * stored spelling looks exactly like what the customer typed.
   *
   * @param string $part_number
   *   The part number as typed or imported.
   *
   * @return string
   *   Trimmed, with internal whitespace runs collapsed to one space and
   *   invisible formatting characters removed; '' for invalid UTF-8.
   */
  public function clean(string $part_number): string;

  /**
   * Builds the key used for uniqueness and lookup.
   *
   * @param string $part_number
   *   The part number as typed or imported.
   *
   * @return string
   *   The comparison key; '' when nothing is left to compare.
   */
  public function normalize(string $part_number): string;

  /**
   * Identifies the rules normalize() currently applies.
   *
   * @return string
   *   A value that changes whenever normalize() could return a different
   *   key for the same input.
   */
  public function getRulesFingerprint(): string;

}
