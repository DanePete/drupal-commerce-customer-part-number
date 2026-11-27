<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number_organization_test;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;

/**
 * Mirrors Commerce 4's CurrentOrganization::getOrganization().
 *
 * Honors an organization "switch" stored in state, so tests can show that
 * the current organization (not plain membership) decides for the current
 * user.
 */
class FakeCurrentOrganization {

  /**
   * The state key holding per-user switches to another organization.
   */
  public const SWITCHED = 'commerce_customer_part_number_organization_test.switched';

  /**
   * Constructs the fake.
   *
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\commerce_customer_part_number_organization_test\FakeChainOrganizationResolver $chainResolver
   *   The fake chain resolver.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected AccountInterface $currentUser,
    protected FakeChainOrganizationResolver $chainResolver,
    protected StateInterface $state,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Gets the organization the current user acts as.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The organization.
   */
  public function getOrganization(): ?ContentEntityInterface {
    $switched = $this->state->get(self::SWITCHED, []);
    if (array_key_exists((int) $this->currentUser->id(), $switched)) {
      // NULL means "switched to buying personally".
      $id = $switched[(int) $this->currentUser->id()];
      if ($id === NULL) {
        return NULL;
      }
      $organization = $this->entityTypeManager->getStorage('entity_test')->load($id);
      return $organization instanceof ContentEntityInterface ? $organization : NULL;
    }
    return $this->chainResolver->resolve($this->currentUser);
  }

}
