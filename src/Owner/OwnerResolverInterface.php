<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Owner;

use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Decides whose part numbers apply to an account or an order.
 *
 * Services tagged "commerce_customer_part_number.owner_resolver" are asked
 * in priority order (highest first); the first non-NULL answer wins. The
 * module ships two: the Commerce 4 organization resolver (priority 100) and
 * the per-user fallback (priority -100). A site with its own notion of a
 * customer account (a company field on the user, a group) adds one here.
 *
 * Resolution is a security decision: an owner returned here can see and
 * order with every part number that owner holds.
 */
interface OwnerResolverInterface {

  /**
   * Resolves the owner an account shops as.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account. Often, but not always, the current user.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null
   *   The owner, or NULL to let the next resolver decide.
   */
  public function resolveForAccount(AccountInterface $account): ?PartNumberOwner;

  /**
   * Resolves the owner an order was placed for.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order or cart.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null
   *   The owner, or NULL to let the next resolver decide.
   */
  public function resolveForOrder(OrderInterface $order): ?PartNumberOwner;

  /**
   * Lists the entity types this resolver can return as owners.
   *
   * Used by the admin UI and the importer to offer a customer picker.
   *
   * @return string[]
   *   Entity type IDs.
   */
  public function getOwnerEntityTypeIds(): array;

}
