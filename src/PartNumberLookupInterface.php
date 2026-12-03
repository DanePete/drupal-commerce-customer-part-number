<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;

/**
 * Finds part numbers for a given owner.
 *
 * Every method takes the owner explicitly and never looks beyond it. The
 * lookup does not check entity access itself: callers resolve the owner
 * from the current user (or the order) first, which is the access decision.
 * Callers showing a variation to a buyer must still check the variation's
 * own view access, since a part number can point at an unpublished product.
 */
interface PartNumberLookupInterface {

  /**
   * Finds the owner's mapping for a part number, ignoring case and spacing.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   * @param string $part_number
   *   The part number as typed.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface|null
   *   The mapping, or NULL. Also NULL while two of the owner's part numbers
   *   mean this one under the matching rules (a conflict the status report
   *   lists), since either answer could order the wrong product.
   */
  public function findByPartNumber(PartNumberOwner $owner, string $part_number): ?CustomerPartNumberInterface;

  /**
   * Finds the owner's part number for a variation.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   * @param int $variation_id
   *   The variation ID.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface|null
   *   The mapping, or NULL.
   */
  public function findByVariation(PartNumberOwner $owner, int $variation_id): ?CustomerPartNumberInterface;

  /**
   * Finds the owner's part numbers for several variations in one query.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   * @param int[] $variation_ids
   *   The variation IDs.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface[]
   *   Mappings keyed by variation ID; variations without one are absent.
   */
  public function findByVariations(PartNumberOwner $owner, array $variation_ids): array;

  /**
   * Finds the owner's part numbers starting with a prefix, for autocomplete.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   * @param string $prefix
   *   The typed prefix.
   * @param int $limit
   *   The most results to return.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface[]
   *   Mappings, ordered by part number. Part numbers in a conflict, which
   *   findByPartNumber() does not resolve, are left out.
   */
  public function matchPrefix(PartNumberOwner $owner, string $prefix, int $limit = 10): array;

  /**
   * Gets a page of the owner's mapping IDs in ID order, for batch work.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null $owner
   *   The owner, or NULL for every owner (administrators only).
   * @param int $after_id
   *   Only IDs greater than this.
   * @param int $limit
   *   The page size.
   *
   * @return int[]
   *   The IDs.
   */
  public function getIdsAfter(?PartNumberOwner $owner, int $after_id, int $limit): array;

  /**
   * Counts the owner's part numbers.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null $owner
   *   The owner, or NULL for every owner.
   *
   * @return int
   *   The count.
   */
  public function count(?PartNumberOwner $owner): int;

}
