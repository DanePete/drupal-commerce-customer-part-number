<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Entity;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_product\Entity\ProductVariationInterface;

/**
 * A customer's own part number for one product variation.
 *
 * Per owner, a part number names exactly one variation and a variation has
 * at most one part number, so lookups in both directions are unambiguous.
 */
interface CustomerPartNumberInterface extends ContentEntityInterface, EntityChangedInterface {

  /**
   * Gets the owner: the user or organization this part number belongs to.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null
   *   The owner, or NULL on an incomplete entity.
   */
  public function getPartNumberOwner(): ?PartNumberOwner;

  /**
   * Sets the owner.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   *
   * @return $this
   */
  public function setPartNumberOwner(PartNumberOwner $owner): static;

  /**
   * Gets the part number as the customer writes it.
   *
   * @return string
   *   The part number.
   */
  public function getPartNumber(): string;

  /**
   * Sets the part number.
   *
   * @param string $part_number
   *   The part number.
   *
   * @return $this
   */
  public function setPartNumber(string $part_number): static;

  /**
   * Gets the stored comparison key.
   *
   * @return string
   *   The normalized part number, as of the last save.
   */
  public function getNormalizedPartNumber(): string;

  /**
   * Gets the product variation.
   *
   * @return \Drupal\commerce_product\Entity\ProductVariationInterface|null
   *   The variation, or NULL if it no longer exists.
   */
  public function getVariation(): ?ProductVariationInterface;

  /**
   * Gets the product variation ID.
   *
   * @return int|null
   *   The variation ID.
   */
  public function getVariationId(): ?int;

  /**
   * Sets the product variation.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   *
   * @return $this
   */
  public function setVariation(ProductVariationInterface $variation): static;

  /**
   * Gets the optional description.
   *
   * @return string
   *   The description, or an empty string.
   */
  public function getDescription(): string;

  /**
   * Sets the description.
   *
   * @param string $description
   *   The description.
   *
   * @return $this
   */
  public function setDescription(string $description): static;

  /**
   * Gets the creation timestamp.
   *
   * @return int
   *   The timestamp.
   */
  public function getCreatedTime(): int;

}
