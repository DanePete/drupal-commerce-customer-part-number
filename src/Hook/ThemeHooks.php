<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Theme\Registry;
use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\commerce_order\Entity\OrderInterface;

/**
 * Theme hooks: the part number display and the order receipt.
 */
class ThemeHooks {

  /**
   * The receipt template suggestion this module provides.
   */
  public const RECEIPT_SUGGESTION = 'commerce_order_receipt__commerce_customer_part_number';

  /**
   * Constructs ThemeHooks.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Theme\Registry $themeRegistry
   *   The theme registry for the active theme.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected Registry $themeRegistry,
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Implements hook_theme().
   *
   * @return array<string, array<string, mixed>>
   *   The theme hooks.
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'commerce_customer_part_number_display' => [
        'variables' => [
          'label' => '',
          'part_number' => '',
          'description' => '',
          'link' => NULL,
        ],
      ],
      self::RECEIPT_SUGGESTION => [
        'base hook' => 'commerce_order_receipt',
      ],
    ];
  }

  /**
   * Implements hook_preprocess_HOOK() for commerce_order_receipt.
   *
   * Exposes the snapshot to every receipt template, including a theme's own
   * override: {{ customer_part_numbers[order_item.id] }}.
   *
   * @param array<string, mixed> $variables
   *   The variables.
   */
  #[Hook('preprocess_commerce_order_receipt')]
  public function preprocessOrderReceipt(array &$variables): void {
    $variables['customer_part_numbers'] = [];
    $variables['customer_part_number_label'] = (string) $this->configFactory->get('commerce_customer_part_number.settings')->get('label');
    $order = $variables['order_entity'] ?? NULL;
    if (!$order instanceof OrderInterface) {
      return;
    }
    foreach ($order->getItems() as $item) {
      if ($item->hasField(OrderPartNumberApplierInterface::FIELD_NAME) && ($value = (string) $item->get(OrderPartNumberApplierInterface::FIELD_NAME)->value) !== '') {
        $variables['customer_part_numbers'][$item->id()] = $value;
      }
    }
  }

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for commerce_order_receipt.
   *
   * The module's template extends Commerce's and only replaces its
   * "order_items" block. It is suggested only while the active theme has
   * not overridden the receipt itself; a theme override is never replaced,
   * since that would throw away the theme's design. Such themes print the
   * "customer_part_numbers" variable instead.
   *
   * @param string[] $suggestions
   *   The suggestions.
   * @param array<string, mixed> $variables
   *   The variables.
   */
  #[Hook('theme_suggestions_commerce_order_receipt_alter')]
  public function themeSuggestionsOrderReceiptAlter(array &$suggestions, array $variables): void {
    // Variants such as Commerce's own entity_print receipt keep their
    // template.
    if (($variables['theme_hook_original'] ?? '') !== 'commerce_order_receipt') {
      return;
    }
    if (!$this->configFactory->get('commerce_customer_part_number.settings')->get('receipt')) {
      return;
    }
    $info = $this->themeRegistry->getRuntime()->has('commerce_order_receipt') ? $this->themeRegistry->getRuntime()->get('commerce_order_receipt') : [];
    $path = is_array($info) ? (string) ($info['path'] ?? '') : '';
    if ($path === '' || !str_starts_with($path, $this->moduleList->getPath('commerce_order'))) {
      return;
    }
    array_unshift($suggestions, self::RECEIPT_SUGGESTION);
  }

}
