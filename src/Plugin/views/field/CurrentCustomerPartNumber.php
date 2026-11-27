<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\views\field;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\views\Attribute\ViewsField;
use Drupal\views\Plugin\views\field\FieldPluginBase;
use Drupal\views\ResultRow;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows the current customer's part number on a product variation row.
 *
 * Looked up for all rows in one query in preRender(), and only ever for the
 * owner the viewer shops as; the output varies by the owner cache context.
 */
#[ViewsField('commerce_customer_part_number_current')]
class CurrentCustomerPartNumber extends FieldPluginBase implements CacheableDependencyInterface {

  /**
   * The owner resolver.
   */
  protected ChainOwnerResolverInterface $ownerResolver;

  /**
   * The lookup.
   */
  protected PartNumberLookupInterface $lookup;

  /**
   * The current user.
   */
  protected AccountInterface $currentUser;

  /**
   * Part numbers for the current result, keyed by variation ID.
   *
   * @var array<int, string>
   */
  protected array $partNumbers = [];

  /**
   * Creates the plugin.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   *
   * @return static
   *   The plugin.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->ownerResolver = $container->get(ChainOwnerResolverInterface::class);
    $instance->lookup = $container->get(PartNumberLookupInterface::class);
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * Looks up the part numbers of every row at once.
   *
   * @param \Drupal\views\ResultRow[] $values
   *   The rows.
   */
  public function preRender(&$values): void {
    $this->partNumbers = [];
    if (!$this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::VIEW_OWN) && !$this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
      return;
    }
    $owner = $this->ownerResolver->resolveCurrent();
    if (!$owner) {
      return;
    }
    $ids = [];
    foreach ($values as $row) {
      $id = $this->getValue($row);
      if (is_numeric($id)) {
        $ids[] = (int) $id;
      }
    }
    foreach ($this->lookup->findByVariations($owner, $ids) as $variation_id => $mapping) {
      $this->partNumbers[$variation_id] = $mapping->getPartNumber();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function render(ResultRow $values) {
    $id = $this->getValue($values);
    if (!is_numeric($id) || !isset($this->partNumbers[(int) $id])) {
      return '';
    }
    return $this->sanitizeValue($this->partNumbers[(int) $id]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return [CustomerPartNumberAccessControlHandler::OWNER_CONTEXT, 'user.permissions'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    return ['commerce_customer_part_number_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    return Cache::PERMANENT;
  }

}
