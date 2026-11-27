<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Owner;

use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Makes each signed-in user the owner of their own part numbers.
 *
 * This is the Commerce 3 behavior and the fallback on Commerce 4 when a
 * user is not buying for an organization. Anonymous visitors never own part
 * numbers, which is what keeps anonymous pages (served from the page cache
 * to everyone) free of customer data.
 */
class UserOwnerResolver implements OwnerResolverInterface {

  /**
   * {@inheritdoc}
   */
  public function resolveForAccount(AccountInterface $account): ?PartNumberOwner {
    $id = (int) $account->id();
    return $id > 0 ? new PartNumberOwner('user', $id) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function resolveForOrder(OrderInterface $order): ?PartNumberOwner {
    $id = (int) $order->getCustomerId();
    return $id > 0 ? new PartNumberOwner('user', $id) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getOwnerEntityTypeIds(): array {
    return ['user'];
  }

}
