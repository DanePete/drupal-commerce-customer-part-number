<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\entity\QueryAccess\ConditionGroup;
use Drupal\entity\QueryAccess\QueryAccessHandlerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Filters entity queries and Views to the current owner's part numbers.
 *
 * The entity module applies these conditions to every access-checked entity
 * query and to every Views query whose base table is this entity type, so a
 * listing built in the Views UI cannot show another customer's rows. The
 * conditions mirror CustomerPartNumberAccessControlHandler exactly.
 */
class CustomerPartNumberQueryAccessHandler extends QueryAccessHandlerBase {

  /**
   * The owner resolver.
   */
  protected ChainOwnerResolverInterface $ownerResolver;

  /**
   * Constructs a CustomerPartNumberQueryAccessHandler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $bundle_info
   *   The bundle info.
   * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface $event_dispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $owner_resolver
   *   The owner resolver.
   */
  public function __construct(EntityTypeInterface $entity_type, EntityTypeBundleInfoInterface $bundle_info, EventDispatcherInterface $event_dispatcher, AccountInterface $current_user, ChainOwnerResolverInterface $owner_resolver) {
    parent::__construct($entity_type, $bundle_info, $event_dispatcher, $current_user);
    $this->ownerResolver = $owner_resolver;
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $entity_type,
      $container->get('entity_type.bundle.info'),
      $container->get('event_dispatcher'),
      $container->get('current_user'),
      $container->get(ChainOwnerResolverInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildConditions($operation, AccountInterface $account) {
    if ($account->hasPermission((string) $this->entityType->getAdminPermission())) {
      $conditions = new ConditionGroup('AND');
      $conditions->addCacheContexts(['user.permissions']);
      return $conditions;
    }

    $permissions = $operation === 'view'
      ? [CustomerPartNumberAccessControlHandler::VIEW_OWN, CustomerPartNumberAccessControlHandler::MANAGE_OWN]
      : [CustomerPartNumberAccessControlHandler::MANAGE_OWN];
    $has_permission = FALSE;
    foreach ($permissions as $permission) {
      $has_permission = $has_permission || $account->hasPermission($permission);
    }

    $conditions = new ConditionGroup('AND');
    $conditions->addCacheContexts(['user.permissions', CustomerPartNumberAccessControlHandler::OWNER_CONTEXT]);
    $owner = $has_permission ? $this->ownerResolver->resolveForAccount($account) : NULL;
    if ($owner === NULL) {
      $conditions->alwaysFalse();
      return $conditions;
    }
    $conditions->addCondition('owner_type', $owner->entityTypeId);
    $conditions->addCondition('owner_id', $owner->id);
    return $conditions;
  }

}
