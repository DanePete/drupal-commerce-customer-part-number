<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number_test\Owner;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\commerce_customer_part_number\Owner\OwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Puts users into "buying groups" (entity_test entities), like a site would.
 *
 * State "commerce_customer_part_number_test.groups" maps user IDs to
 * entity_test IDs. Users not in the map fall through to the next resolver.
 */
class GroupOwnerResolver implements OwnerResolverInterface {

  public const STATE = 'commerce_customer_part_number_test.groups';

  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolveForAccount(AccountInterface $account): ?PartNumberOwner {
    $groups = $this->state->get(self::STATE, []);
    $id = $groups[(int) $account->id()] ?? NULL;
    return $id ? new PartNumberOwner('entity_test', (int) $id) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function resolveForOrder(OrderInterface $order): ?PartNumberOwner {
    $groups = $this->state->get(self::STATE, []);
    $id = $groups[(int) $order->getCustomerId()] ?? NULL;
    return $id ? new PartNumberOwner('entity_test', (int) $id) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getOwnerEntityTypeIds(): array {
    return $this->state->get(self::STATE, []) ? ['entity_test'] : [];
  }

}
