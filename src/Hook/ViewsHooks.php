<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\views\ViewExecutable;

/**
 * Views hooks: part numbers in Commerce's order item tables, and handlers.
 */
class ViewsHooks {

  use StringTranslationTrait;

  /**
   * Commerce views shown to staff, which get the neutral column label.
   */
  protected const ADMIN_VIEWS = ['commerce_order_item_table_admin'];

  /**
   * Fields after which the part number column is placed, first match wins.
   */
  protected const ANCHOR_FIELDS = ['purchased_entity', 'title'];

  /**
   * Constructs ViewsHooks.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_views_pre_view().
   *
   * Adds the order item part number column to the configured Commerce views
   * at run time, so the views themselves (owned by Commerce, often
   * customized by the site) are never rewritten. Sites that place the field
   * themselves clear the view in the settings.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view.
   * @param string $display_id
   *   The display ID.
   * @param array<int|string, mixed> $args
   *   The arguments.
   */
  #[Hook('views_pre_view')]
  public function viewsPreView(ViewExecutable $view, string $display_id, array &$args): void {
    $settings = $this->configFactory->get('commerce_customer_part_number.settings');
    $view_id = $view->id();
    // Order item tables list order items directly; the cart and checkout
    // views list orders and reach the items through a relationship.
    $relationship = $this->orderItemRelationship($view);
    if ($relationship === NULL) {
      return;
    }
    // Whether such a view gets the column, and its label, come from the
    // settings, which the view's saved cache metadata cannot know about. The
    // tag reaches the render cache entry of the view (and of the order page
    // around it), so a settings change shows at once.
    $view->element['#cache']['tags'] = Cache::mergeTags($view->element['#cache']['tags'] ?? [], $settings->getCacheTags());
    if (!in_array($view_id, (array) $settings->get('order_item_views'), TRUE)) {
      return;
    }
    $display = $view->getDisplay();
    $fields = $display->getOption('fields');
    if (!is_array($fields) || isset($fields[OrderPartNumberApplierInterface::FIELD_NAME])) {
      return;
    }
    $label = in_array($view_id, self::ADMIN_VIEWS, TRUE)
      ? (string) $this->t('Customer part number')
      : (string) ($settings->get('label') ?: $this->t('Your part number'));
    $handler = [
      'id' => OrderPartNumberApplierInterface::FIELD_NAME,
      'table' => 'commerce_order_item',
      'field' => OrderPartNumberApplierInterface::FIELD_NAME,
      'relationship' => $relationship,
      'plugin_id' => 'field',
      'label' => $label,
      'type' => 'string',
      'settings' => ['link_to_entity' => FALSE],
      'element_label_colon' => FALSE,
      'element_class' => 'customer-part-number',
      'hide_empty' => TRUE,
      'empty_zero' => FALSE,
      'exclude' => FALSE,
    ];

    // Insert after the product column so it reads as part of the line.
    $position = count($fields);
    foreach (self::ANCHOR_FIELDS as $anchor) {
      $index = array_search($anchor, array_keys($fields), TRUE);
      if ($index !== FALSE) {
        $position = $index + 1;
        break;
      }
    }
    $fields = array_slice($fields, 0, $position, TRUE)
      + [OrderPartNumberApplierInterface::FIELD_NAME => $handler]
      + array_slice($fields, $position, NULL, TRUE);
    $display->setOption('fields', $fields);

    // In a table, drop the whole column when no line has a part number, so
    // retail customers never see an empty heading.
    $style = $display->getOption('style');
    if (is_array($style) && ($style['type'] ?? '') === 'table') {
      $style['options']['info'][OrderPartNumberApplierInterface::FIELD_NAME] = [
        'empty_column' => TRUE,
        'responsive' => '',
      ];
      $display->setOption('style', $style);
    }
  }

  /**
   * Finds how a view reaches order items.
   *
   * @param \Drupal\views\ViewExecutable $view
   *   The view.
   *
   * @return string|null
   *   "none" when order items are the base table, the ID of the order's
   *   order items relationship, or NULL when the view has neither.
   */
  protected function orderItemRelationship(ViewExecutable $view): ?string {
    $base_table = $view->storage->get('base_table');
    if ($base_table === 'commerce_order_item') {
      return 'none';
    }
    if ($base_table !== 'commerce_order') {
      return NULL;
    }
    $relationships = $view->getDisplay()->getOption('relationships');
    foreach (is_array($relationships) ? $relationships : [] as $id => $relationship) {
      if (($relationship['table'] ?? '') === 'commerce_order__order_items' && ($relationship['relationship'] ?? 'none') === 'none') {
        return (string) $id;
      }
    }
    return NULL;
  }

  /**
   * Implements hook_views_data().
   *
   * @return array<string, mixed>
   *   The views data.
   */
  #[Hook('views_data')]
  public function viewsData(): array {
    $data['views']['commerce_customer_part_number_match'] = [
      'title' => $this->t('Customer part number match'),
      'help' => $this->t("When the search keywords are one of the current customer's own part numbers, shows that product with an add to cart button."),
      'area' => [
        'id' => 'commerce_customer_part_number_match',
      ],
    ];
    return $data;
  }

  /**
   * Implements hook_views_data_alter().
   *
   * @param array<string, mixed> $data
   *   The views data.
   */
  #[Hook('views_data_alter')]
  public function viewsDataAlter(array &$data): void {
    if (isset($data['commerce_product_variation_field_data'])) {
      $data['commerce_product_variation_field_data']['commerce_customer_part_number_current'] = [
        'title' => $this->t('Customer part number (current customer)'),
        'help' => $this->t("The signed-in customer's own part number for the variation. Never shows another customer's."),
        'group' => $this->t('Product variation'),
        'real field' => 'variation_id',
        'field' => [
          'id' => 'commerce_customer_part_number_current',
          'click sortable' => FALSE,
        ],
        'filter' => [
          'id' => 'commerce_customer_part_number_current',
        ],
      ];
    }

    // Isolation guard: no other table may relate into the part number table.
    // The owner filter only applies when part numbers are the view's base
    // table, so a relationship from, say, variations would list every
    // customer's part numbers.
    foreach ($data as $table => &$fields) {
      if ($table === 'commerce_customer_part_number' || !is_array($fields)) {
        continue;
      }
      foreach ($fields as $name => $definition) {
        if (is_array($definition) && isset($definition['relationship']['base']) && $definition['relationship']['base'] === 'commerce_customer_part_number') {
          unset($fields[$name]['relationship']);
        }
      }
    }
  }

}
