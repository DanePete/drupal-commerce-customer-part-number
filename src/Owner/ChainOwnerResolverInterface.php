<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Owner;

/**
 * Runs the owner resolvers in priority order.
 *
 * Inject this service (not an individual resolver) wherever an owner is
 * needed, so every code path agrees on whose part numbers apply.
 */
interface ChainOwnerResolverInterface extends OwnerResolverInterface {

  /**
   * Adds a resolver. Called by the service collector.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\OwnerResolverInterface $resolver
   *   The resolver.
   * @param int $priority
   *   Higher runs first.
   */
  public function addResolver(OwnerResolverInterface $resolver, int $priority = 0): void;

  /**
   * Resolves the owner for the current user.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null
   *   The owner, or NULL when the current user has no part numbers (for
   *   example an anonymous visitor).
   */
  public function resolveCurrent(): ?PartNumberOwner;

  /**
   * Forgets memoized answers, for example after an organization switch.
   */
  public function reset(): void;

}
