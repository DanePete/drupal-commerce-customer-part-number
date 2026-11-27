<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;

/**
 * Renders a variation's part number for whoever is looking.
 *
 * Product pages are render-cached for everyone, so the part number is a
 * placeholder there and is built here per request. The result is cached per
 * owner and invalidated only by that owner's list tag.
 */
class PartNumberLazyBuilders implements TrustedCallbackInterface {

  use StringTranslationTrait;

  /**
   * Constructs PartNumberLazyBuilders.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected ChainOwnerResolverInterface $ownerResolver,
    protected PartNumberLookupInterface $lookup,
    protected AccountInterface $currentUser,
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['variationPartNumber'];
  }

  /**
   * Builds the part number display for a variation.
   *
   * @param int|string $variation_id
   *   The variation ID.
   *
   * @return array<string, mixed>
   *   A render array, empty (but cacheable) when there is nothing to show.
   */
  public function variationPartNumber(int|string $variation_id): array {
    $config = $this->configFactory->get('commerce_customer_part_number.settings');
    $cacheability = (new CacheableMetadata())
      ->addCacheContexts([
        CustomerPartNumberAccessControlHandler::OWNER_CONTEXT,
        'user.permissions',
      ])
      ->addCacheableDependency($config);

    $build = [];
    $owner = NULL;
    if ($this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::VIEW_OWN) || $this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
      $owner = $this->ownerResolver->resolveCurrent();
    }
    if ($owner) {
      $cacheability->addCacheTags([CustomerPartNumber::ownerCacheTag($owner)]);
      $mapping = $this->lookup->findByVariation($owner, (int) $variation_id);
      $link = $this->manageLink((int) $variation_id, $mapping, $cacheability);
      if ($mapping || $link) {
        $build = [
          '#theme' => 'commerce_customer_part_number_display',
          '#label' => (string) ($config->get('label') ?: $this->t('Your part number')),
          '#part_number' => $mapping?->getPartNumber() ?? '',
          '#description' => $mapping?->getDescription() ?? '',
          '#link' => $link,
        ];
      }
    }
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Builds the link that lets a customer add or change their number here.
   *
   * @param int $variation_id
   *   The variation ID.
   * @param \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface|null $mapping
   *   The current mapping, if any.
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the link.
   *
   * @return array<string, mixed>|null
   *   A link render array, or NULL when the user may not manage numbers.
   */
  protected function manageLink(int $variation_id, ?CustomerPartNumberInterface $mapping, CacheableMetadata $cacheability): ?array {
    if (!$this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
      return NULL;
    }
    $variation = $this->entityTypeManager->getStorage('commerce_product_variation')->load($variation_id);
    if (!$variation instanceof ProductVariationInterface) {
      return NULL;
    }
    // The link names the user's own pages, so it is per user (organization
    // members share the part number, not the link).
    $cacheability->addCacheContexts(['user'])->addCacheableDependency($variation);
    $options = ['query' => ['destination' => $variation->toUrl()->toString()]];
    if ($mapping) {
      $url = Url::fromRoute('commerce_customer_part_number.user_edit', [
        'user' => $this->currentUser->id(),
        'commerce_customer_part_number' => $mapping->id(),
      ], $options);
      $title = $this->t('Change<span class="visually-hidden"> your part number</span>');
    }
    else {
      $options['query']['variation'] = $variation_id;
      $url = Url::fromRoute('commerce_customer_part_number.user_add', ['user' => $this->currentUser->id()], $options);
      $title = $this->t('Add your part number');
    }
    return [
      '#type' => 'link',
      '#title' => $title,
      '#url' => $url,
    ];
  }

}
