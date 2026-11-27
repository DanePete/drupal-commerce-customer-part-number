<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Grants access to a part number only to the owner it belongs to.
 *
 * Isolation is the point of this module: a user who cannot administer part
 * numbers may only reach a part number whose owner is the owner they shop as
 * right now. The answer therefore varies by the owner cache context, not by
 * user, so organization members share cached results.
 */
class CustomerPartNumberAccessControlHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * Permission to see one's own part numbers.
   */
  public const VIEW_OWN = 'view own commerce_customer_part_number';

  /**
   * Permission to create, edit, delete, import and export one's own.
   */
  public const MANAGE_OWN = 'manage own commerce_customer_part_number';

  /**
   * The owner cache context ID.
   */
  public const OWNER_CONTEXT = 'commerce_customer_part_number_owner';

  /**
   * Constructs a CustomerPartNumberAccessControlHandler.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    protected ChainOwnerResolverInterface $ownerResolver,
  ) {
    parent::__construct($entity_type);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $entity_type,
      $container->get(ChainOwnerResolverInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    assert($entity instanceof CustomerPartNumberInterface);
    $admin_permission = (string) $this->entityType->getAdminPermission();
    if ($account->hasPermission($admin_permission)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    $permissions = $operation === 'view' ? [static::VIEW_OWN, static::MANAGE_OWN] : [static::MANAGE_OWN];
    $result = AccessResult::allowedIfHasPermissions($account, $permissions, 'OR');
    if (!$result->isAllowed()) {
      return $result;
    }

    $owner = $this->ownerResolver->resolveForAccount($account);
    $is_owner = $owner !== NULL && $owner->equals($entity->getPartNumberOwner());
    return $result
      ->andIf(AccessResult::allowedIf($is_owner)->addCacheContexts([static::OWNER_CONTEXT]))
      ->addCacheableDependency($entity);
  }

  /**
   * Checks create access.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param array<string, mixed> $context
   *   The context.
   * @param string|null $entity_bundle
   *   The bundle; this entity type has none.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The result.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return AccessResult::allowedIfHasPermissions($account, [
      (string) $this->entityType->getAdminPermission(),
      static::MANAGE_OWN,
    ], 'OR');
  }

  /**
   * Checks field access.
   *
   * @param string $operation
   *   The operation: "view" or "edit".
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The field values.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The result.
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation !== 'edit') {
      return parent::checkFieldAccess($operation, $field_definition, $account, $items);
    }
    switch ($field_definition->getName()) {
      // Moving a part number to another customer is an administrative act;
      // customers can only ever write to their own owner.
      case 'owner_type':
      case 'owner_id':
        return AccessResult::allowedIfHasPermission($account, (string) $this->entityType->getAdminPermission());

      case 'part_number_normalized':
        return AccessResult::forbidden('Maintained on save.');
    }
    return parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

}
