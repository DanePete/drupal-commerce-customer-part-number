<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Cache\Context;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Cache\Context\CacheContextInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;

/**
 * Varies caches by whose part numbers the current user sees.
 *
 * Cache context ID: 'commerce_customer_part_number_owner'.
 *
 * Not a child of "user": on Commerce 4 one user can switch between
 * organizations (so "user" is not finer than this context), and members of
 * one organization share an owner (so this context is coarser than "user"
 * and lets them share cache entries).
 */
class PartNumberOwnerCacheContext implements CacheContextInterface {

  /**
   * Constructs a PartNumberOwnerCacheContext.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   */
  public function __construct(
    protected ChainOwnerResolverInterface $ownerResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getLabel() {
    return (string) new TranslatableMarkup('Customer part number owner');
  }

  /**
   * {@inheritdoc}
   */
  public function getContext() {
    return $this->ownerResolver->resolveCurrent()?->key() ?? 'none';
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata() {
    return new CacheableMetadata();
  }

}
