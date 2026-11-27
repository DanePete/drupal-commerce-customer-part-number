<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Owner;

use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Default chain owner resolver.
 *
 * Account answers are memoized per account ID because the owner cache
 * context asks on every cache lookup that carries it. Keying by ID (not by
 * a single slot) keeps the answer right when code switches the current user
 * mid-request, as cron and the account switcher do.
 */
class ChainOwnerResolver implements ChainOwnerResolverInterface, EventSubscriberInterface {

  /**
   * Resolvers, keyed by priority.
   *
   * @var array<int, \Drupal\commerce_customer_part_number\Owner\OwnerResolverInterface[]>
   */
  protected array $resolvers = [];

  /**
   * Resolvers sorted by priority, built on first use.
   *
   * @var \Drupal\commerce_customer_part_number\Owner\OwnerResolverInterface[]|null
   */
  protected ?array $sorted = NULL;

  /**
   * Memoized account answers, keyed by account ID.
   *
   * @var array<int|string, \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null>
   */
  protected array $accountOwners = [];

  /**
   * Constructs a ChainOwnerResolver.
   *
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(
    protected AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Commerce 4 dispatches this when a buyer switches organization. The
    // string is used so this works without Commerce 4 being installed.
    return ['commerce.organization.switch' => 'reset'];
  }

  /**
   * {@inheritdoc}
   */
  public function addResolver(OwnerResolverInterface $resolver, int $priority = 0): void {
    $this->resolvers[$priority][] = $resolver;
    $this->sorted = NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function resolveForAccount(AccountInterface $account): ?PartNumberOwner {
    if ($account->isAnonymous()) {
      return NULL;
    }
    $key = $account->id();
    if (!array_key_exists($key, $this->accountOwners)) {
      $owner = NULL;
      foreach ($this->getSortedResolvers() as $resolver) {
        $owner = $resolver->resolveForAccount($account);
        if ($owner !== NULL) {
          break;
        }
      }
      $this->accountOwners[$key] = $owner;
    }
    return $this->accountOwners[$key];
  }

  /**
   * {@inheritdoc}
   */
  public function resolveCurrent(): ?PartNumberOwner {
    return $this->resolveForAccount($this->currentUser);
  }

  /**
   * {@inheritdoc}
   */
  public function resolveForOrder(OrderInterface $order): ?PartNumberOwner {
    foreach ($this->getSortedResolvers() as $resolver) {
      $owner = $resolver->resolveForOrder($order);
      if ($owner !== NULL) {
        return $owner;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getOwnerEntityTypeIds(): array {
    $ids = [];
    foreach ($this->getSortedResolvers() as $resolver) {
      foreach ($resolver->getOwnerEntityTypeIds() as $id) {
        $ids[$id] = $id;
      }
    }
    return array_values($ids);
  }

  /**
   * {@inheritdoc}
   */
  public function reset(): void {
    $this->accountOwners = [];
  }

  /**
   * Gets the resolvers, highest priority first.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\OwnerResolverInterface[]
   *   The resolvers.
   */
  protected function getSortedResolvers(): array {
    if ($this->sorted === NULL) {
      krsort($this->resolvers);
      $this->sorted = $this->resolvers ? array_merge(...array_values($this->resolvers)) : [];
    }
    return $this->sorted;
  }

}
