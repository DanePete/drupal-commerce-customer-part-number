<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Hook;

use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\commerce_customer_part_number\OwnerCleanupInterface;

/**
 * Entity hooks: the order item snapshot field, the product display, cleanup.
 */
class EntityHooks {

  use StringTranslationTrait;

  /**
   * The extra field shown on product variation displays.
   */
  public const EXTRA_FIELD = 'customer_part_number';

  /**
   * Variation view modes Commerce uses inside carts and orders.
   */
  public const ORDER_VIEW_MODES = ['cart', 'summary'];

  /**
   * Constructs EntityHooks.
   *
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $bundleInfo
   *   The bundle info.
   * @param \Drupal\commerce_customer_part_number\OwnerCleanupInterface $cleanup
   *   The cleanup service.
   */
  public function __construct(
    protected EntityTypeBundleInfoInterface $bundleInfo,
    protected OwnerCleanupInterface $cleanup,
  ) {}

  /**
   * Implements hook_entity_base_field_info().
   *
   * The order item keeps its own copy of the part number, so that a placed
   * order goes on showing what the customer saw when buying.
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   The field definitions.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'commerce_order_item') {
      return [];
    }
    return [
      OrderPartNumberApplierInterface::FIELD_NAME => BaseFieldDefinition::create('string')
        ->setLabel(new TranslatableMarkup('Customer part number'))
        ->setDescription(new TranslatableMarkup("The customer's part number, kept up to date in the cart and frozen when the order is placed."))
        ->setSetting('max_length', 255)
        ->setReadOnly(TRUE)
        ->setDisplayOptions('view', [
          'region' => 'hidden',
        ])
        ->setDisplayConfigurable('view', TRUE),
    ];
  }

  /**
   * Implements hook_entity_extra_field_info().
   *
   * @return array<string, mixed>
   *   The extra fields.
   */
  #[Hook('entity_extra_field_info')]
  public function entityExtraFieldInfo(): array {
    $extra = [];
    foreach (array_keys($this->bundleInfo->getBundleInfo('commerce_product_variation')) as $bundle) {
      $extra['commerce_product_variation'][$bundle]['display'][self::EXTRA_FIELD] = [
        'label' => $this->t('Customer part number'),
        'description' => $this->t("The signed-in customer's own part number for this variation; nothing for anyone else. Never shown in the Cart and Summary view modes, where the order's own part number column is used instead."),
        // Right after the price (0) and before Commerce's add to cart form
        // (1 on the default product display).
        'weight' => 0,
        'visible' => TRUE,
      ];
    }
    return $extra;
  }

  /**
   * Implements hook_ENTITY_TYPE_view() for commerce_product_variation.
   *
   * @param array<string, mixed> $build
   *   The build.
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The variation.
   * @param \Drupal\Core\Entity\Display\EntityViewDisplayInterface $display
   *   The display.
   * @param string $view_mode
   *   The view mode.
   */
  #[Hook('commerce_product_variation_view')]
  public function productVariationView(array &$build, EntityInterface $entity, EntityViewDisplayInterface $display, string $view_mode): void {
    $component = $display->getComponent(self::EXTRA_FIELD);
    if (!$component || $entity->isNew()) {
      return;
    }
    // Commerce renders variations in its cart and checkout summary in these
    // view modes. There the part number must be the order owner's, which
    // the order item column shows; this component shows the viewer's (an
    // administrator looking at a customer's cart would see their own).
    if (in_array($display->getOriginalMode(), self::ORDER_VIEW_MODES, TRUE)) {
      return;
    }
    // A placeholder keeps the product page's render cache shared by all
    // customers; the part number is filled in per owner. Commerce wraps lazy
    // built fields so that switching variations replaces it too.
    $build[self::EXTRA_FIELD] = [
      '#lazy_builder' => ['commerce_customer_part_number.lazy_builders:variationPartNumber', [(int) $entity->id()]],
      '#create_placeholder' => TRUE,
      '#cache' => [
        'keys' => ['commerce_customer_part_number', 'variation', (string) $entity->id()],
      ],
      '#weight' => $component['weight'] ?? 0,
    ];
  }

  /**
   * Implements hook_entity_delete().
   *
   * Part numbers die with their variation or their owner; a stale mapping
   * would otherwise point an order line at nothing, or survive in an export.
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    $this->cleanup->onEntityDelete($entity);
  }

}
