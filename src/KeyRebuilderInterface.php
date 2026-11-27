<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

/**
 * Keeps stored part number keys in step with the matching rules.
 *
 * Each part number stores its normalized key, so lookups and the unique
 * index are fast. When the matching rules change (settings form, config
 * import, a swapped normalizer, the intl extension appearing), every stored
 * key is recomputed: from the settings form at once in a batch, otherwise
 * by cron or `drush commerce-customer-part-number:rebuild-keys`.
 *
 * Under the new rules two part numbers of one customer can become equal
 * (for example "AB-12" and "AB12" once hyphens are ignored). Such a part
 * number keeps its old key, is listed as a conflict in the status report,
 * and gets the new key once one of the two is changed or deleted.
 */
interface KeyRebuilderInterface {

  /**
   * Checks whether stored keys follow the current rules.
   *
   * @return bool
   *   TRUE when no rebuild is needed.
   *
   * @phpstan-impure
   */
  public function isCurrent(): bool;

  /**
   * Records that stored keys follow the current rules, without a rebuild.
   *
   * Only for when no part numbers exist yet, such as at install.
   */
  public function markCurrent(): void;

  /**
   * Rebuilds the next chunk of keys.
   *
   * Safe to call from several processes; a lock keeps one at work.
   *
   * @param int $limit
   *   The most part numbers to check.
   *
   * @return bool
   *   TRUE once every key follows the current rules.
   */
  public function rebuildStep(int $limit = 500): bool;

  /**
   * Reports how far the current rebuild is.
   *
   * @return array{done: int, total: int}
   *   Part numbers checked so far and in all.
   */
  public function getProgress(): array;

  /**
   * Lists part numbers whose key conflicts with another of the same owner.
   *
   * @return int[]
   *   Part number entity IDs that still keep a key from older rules.
   */
  public function getConflicts(): array;

  /**
   * Starts a batch that rebuilds every key.
   */
  public function setBatch(): void;

}
