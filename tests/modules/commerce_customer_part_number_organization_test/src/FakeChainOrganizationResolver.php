<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number_organization_test;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Mirrors Commerce 4's ChainOrganizationResolver::resolve($account, $store).
 *
 * State "commerce_customer_part_number_organization_test.members" maps user
 * IDs to entity_test IDs standing in for organizations.
 */
class FakeChainOrganizationResolver {

  /**
   * The state key holding memberships.
   */
  public const STATE = 'commerce_customer_part_number_organization_test.members';

  /**
   * Constructs the fake.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected StateInterface $state,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Resolves the organization an account buys for.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param mixed $store
   *   The store; ignored, as most Commerce 4 resolvers do.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The stand-in organization.
   */
  public function resolve(AccountInterface $account, mixed $store = NULL): ?ContentEntityInterface {
    $members = $this->state->get(self::STATE, []);
    $id = $members[(int) $account->id()] ?? NULL;
    if (!$id) {
      return NULL;
    }
    $organization = $this->entityTypeManager->getStorage('entity_test')->load($id);
    return $organization instanceof ContentEntityInterface ? $organization : NULL;
  }

}
