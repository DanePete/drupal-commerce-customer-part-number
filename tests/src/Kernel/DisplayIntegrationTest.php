<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\commerce_customer_part_number\Hook\EntityHooks;
use Drupal\commerce_customer_part_number\Hook\ViewsHooks;
use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests where the module puts part numbers in Commerce's own output.
 */
#[CoversClass(ViewsHooks::class)]
#[CoversClass(EntityHooks::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class DisplayIntegrationTest extends CustomerPartNumberKernelTestBase {

  /**
   * Tests the column added to order item tables, on both base tables.
   */
  public function testOrderItemColumns(): void {
    $field = OrderPartNumberApplierInterface::FIELD_NAME;
    $prepare = function (string $view_id): array {
      $view = Views::getView($view_id);
      $view->setDisplay('default');
      $view->preExecute([1]);
      $view->build();
      return [$view, array_keys($view->field)];
    };

    // The cart lists orders and reaches items through a relationship.
    [$view, $fields] = $prepare('commerce_cart_form');
    $this->assertSame([
      'purchased_entity',
      $field,
      'unit_price__number',
      'edit_quantity',
      'remove_button',
      'total_price__number',
    ], $fields);
    $this->assertSame('order_items', $view->field[$field]->options['relationship']);
    $this->assertSame('Your part number', $view->field[$field]->options['label']);
    $this->assertTrue($view->style_plugin->options['info'][$field]['empty_column']);

    // The order item table lists items directly; the staff view gets the
    // neutral label.
    [$view, $fields] = $prepare('commerce_order_item_table');
    $this->assertSame('none', $view->field[$field]->options['relationship']);
    $this->assertSame(1, array_search($field, $fields, TRUE), 'The column follows the title.');
    [$view] = $prepare('commerce_order_item_table_admin');
    $this->assertSame('Customer part number', $view->field[$field]->options['label']);

    // A view taken out of the settings is left alone; the saved view never
    // changes either way.
    $this->config('commerce_customer_part_number.settings')->set('order_item_views', ['commerce_order_item_table'])->save();
    [, $fields] = $prepare('commerce_cart_form');
    $this->assertNotContains($field, $fields);
    $stored = \Drupal::entityTypeManager()->getStorage('view')->load('commerce_order_item_table')->getDisplay('default')['display_options']['fields'];
    $this->assertArrayNotHasKey($field, $stored);

    // A custom label reaches customer-facing views.
    $this->config('commerce_customer_part_number.settings')->set('label', 'Your item number')->save();
    [$view] = $prepare('commerce_order_item_table');
    $this->assertSame('Your item number', $view->field[$field]->options['label']);
  }

  /**
   * Tests that the display component stays out of cart and summary rows.
   *
   * There the number must be the order owner's, not the viewer's. Commerce
   * ships displays for both view modes (as optional config).
   */
  public function testComponentSkipsOrderViewModes(): void {
    $customer = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($customer, $variation, 'AB-100');
    $this->setCurrentUser($customer);
    $builder = \Drupal::entityTypeManager()->getViewBuilder('commerce_product_variation');
    $this->assertInstanceOf(EntityViewBuilder::class, $builder);
    $render = function (string $view_mode) use ($builder, $variation): array {
      $build = $builder->view($variation, $view_mode);
      // Run the deferred build, as the renderer would.
      return $builder->build($build);
    };

    $this->assertArrayHasKey(EntityHooks::EXTRA_FIELD, $render('full'));
    $this->assertArrayNotHasKey(EntityHooks::EXTRA_FIELD, $render('cart'));
    $this->assertArrayNotHasKey(EntityHooks::EXTRA_FIELD, $render('summary'));

    // Even a cart display that enables the component explicitly does not:
    // a cart row must never show the viewer's number.
    EntityViewDisplay::load('commerce_product_variation.default.cart')
      ->setComponent(EntityHooks::EXTRA_FIELD, ['weight' => 0])
      ->save();
    $builder->resetCache();
    $this->assertArrayNotHasKey(EntityHooks::EXTRA_FIELD, $render('cart'));
  }

}
