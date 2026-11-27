<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\user\UserInterface;
use Symfony\Component\Routing\Route;

/**
 * Guards the /user/{user}/part-numbers pages.
 *
 * A customer reaches only their own pages; administrators reach anyone's.
 * When the route also names a part number, it must belong to the owner the
 * page's user shops as, so a part number ID from another customer cannot be
 * edited through someone's own URL. Parameters are read from the route
 * match rather than type-hinted, so the check never fails on a route that
 * does not upcast them.
 *
 * Requirement: _commerce_customer_part_number_self_service: 'view' or
 * 'manage'.
 */
class SelfServiceAccessCheck implements AccessInterface {

  /**
   * Constructs a SelfServiceAccessCheck.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   */
  public function __construct(
    protected ChainOwnerResolverInterface $ownerResolver,
  ) {}

  /**
   * Checks access.
   *
   * @param \Symfony\Component\Routing\Route $route
   *   The route.
   * @param \Drupal\Core\Routing\RouteMatchInterface $route_match
   *   The route match.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The result.
   */
  public function access(Route $route, RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $user = $route_match->getParameter('user');
    if (!$user instanceof UserInterface) {
      return AccessResult::forbidden('No user in the route.');
    }
    $part_number = $route_match->getParameter('commerce_customer_part_number');
    if ($part_number !== NULL && !$part_number instanceof CustomerPartNumberInterface) {
      return AccessResult::forbidden('No part number in the route.');
    }

    if ($account->hasPermission('administer commerce_customer_part_number')) {
      $result = AccessResult::allowed()->cachePerPermissions();
    }
    else {
      $level = $route->getRequirement('_commerce_customer_part_number_self_service');
      $permissions = $level === 'manage'
        ? [CustomerPartNumberAccessControlHandler::MANAGE_OWN]
        : [CustomerPartNumberAccessControlHandler::VIEW_OWN, CustomerPartNumberAccessControlHandler::MANAGE_OWN];
      $result = AccessResult::allowedIfHasPermissions($account, $permissions, 'OR')
        ->andIf(AccessResult::allowedIf((int) $user->id() === (int) $account->id())->cachePerUser());
    }
    $result->addCacheableDependency($user);

    if ($part_number instanceof CustomerPartNumberInterface) {
      $owner = $this->ownerResolver->resolveForAccount($user);
      $result = $result
        ->andIf(AccessResult::allowedIf($owner !== NULL && $owner->equals($part_number->getPartNumberOwner())))
        ->addCacheableDependency($part_number)
        ->addCacheContexts([CustomerPartNumberAccessControlHandler::OWNER_CONTEXT]);
    }
    return $result;
  }

}
