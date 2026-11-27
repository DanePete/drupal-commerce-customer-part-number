<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Owner;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_store\CurrentStoreInterface;

/**
 * Uses Commerce 4's organization API when it is present.
 *
 * On Commerce 4, a user buying "as" an organization uses the organization's
 * part numbers, and an order placed for an organization carries it in its
 * "organization_id" field. Commerce 3 has neither service nor field, so this
 * resolver answers NULL there and the per-user resolver takes over.
 *
 * The Commerce 4 services are injected as optional, untyped arguments: their
 * interfaces do not exist on Commerce 3, and naming them would fatal there.
 * The calls are guarded by method_exists() for the same reason.
 *
 * @see \Drupal\commerce_store\CurrentOrganizationInterface
 * @see \Drupal\commerce\Resolver\ChainOrganizationResolverInterface
 */
class CommerceOrganizationOwnerResolver implements OwnerResolverInterface {

  /**
   * Constructs a CommerceOrganizationOwnerResolver.
   *
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\commerce_store\CurrentStoreInterface $currentStore
   *   The current store.
   * @param object|null $currentOrganization
   *   Commerce 4's commerce_store.current_organization service, if present.
   * @param object|null $chainOrganizationResolver
   *   Commerce 4's commerce.chain_organization_resolver service, if present.
   * @param object|null $organizationEntityTypeRepository
   *   Commerce 4's commerce.organization_entity_type_repository, if present.
   */
  public function __construct(
    protected AccountInterface $currentUser,
    protected CurrentStoreInterface $currentStore,
    protected ?object $currentOrganization = NULL,
    protected ?object $chainOrganizationResolver = NULL,
    protected ?object $organizationEntityTypeRepository = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolveForAccount(AccountInterface $account): ?PartNumberOwner {
    $organization = NULL;
    // Compared as integers: a session's ID is an integer and a loaded user's
    // is often a string, and a strict comparison would silently ignore an
    // organization switch made in the session.
    if ((int) $account->id() === (int) $this->currentUser->id() && $this->currentOrganization && method_exists($this->currentOrganization, 'getOrganization')) {
      // The current organization honours an organization switch made in
      // this session, which the plain chain resolver cannot know about.
      $organization = $this->currentOrganization->getOrganization();
    }
    elseif ($this->chainOrganizationResolver && method_exists($this->chainOrganizationResolver, 'resolve')) {
      $organization = $this->chainOrganizationResolver->resolve($account, $this->currentStore->getStore());
    }
    return $this->toOwner($organization);
  }

  /**
   * {@inheritdoc}
   */
  public function resolveForOrder(OrderInterface $order): ?PartNumberOwner {
    if (!$order->hasField('organization_id')) {
      return NULL;
    }
    return $this->toOwner($order->get('organization_id')->entity);
  }

  /**
   * {@inheritdoc}
   */
  public function getOwnerEntityTypeIds(): array {
    if ($this->organizationEntityTypeRepository && method_exists($this->organizationEntityTypeRepository, 'getEntityTypeId')) {
      $entity_type_id = $this->organizationEntityTypeRepository->getEntityTypeId();
      return is_string($entity_type_id) && $entity_type_id !== '' ? [$entity_type_id] : [];
    }
    return [];
  }

  /**
   * Converts an organization to an owner.
   *
   * @param mixed $organization
   *   Whatever the organization API returned.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null
   *   The owner, or NULL when there is no usable organization.
   */
  protected function toOwner(mixed $organization): ?PartNumberOwner {
    if (!$organization instanceof ContentEntityInterface || $organization->isNew()) {
      return NULL;
    }
    try {
      return PartNumberOwner::fromEntity($organization);
    }
    catch (\InvalidArgumentException) {
      // An organization type with string IDs cannot own part numbers; fall
      // back to the next resolver rather than break the page.
      return NULL;
    }
  }

}
