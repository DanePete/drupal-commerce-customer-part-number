<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\commerce_customer_part_number\Hook\ThemeHooks;
use Drupal\commerce_customer_part_number\Hook\ViewsHooks;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Test\AssertMailTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the part number in the cart, on order pages and in the receipt.
 */
#[CoversClass(ViewsHooks::class)]
#[CoversClass(ThemeHooks::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class CartOrderReceiptTest extends CustomerPartNumberBrowserTestBase {

  use AssertMailTrait;

  /**
   * Adds a variation to the customer's cart through the product page.
   *
   * @param int|string $product_id
   *   The product ID.
   */
  protected function addToCart(int|string $product_id): void {
    $this->drupalGet('/product/' . $product_id);
    $this->submitForm([], 'Add to cart');
  }

  /**
   * Gets the customer's cart.
   *
   * @return \Drupal\commerce_order\Entity\OrderInterface
   *   The cart.
   */
  protected function loadCart(): OrderInterface {
    $ids = \Drupal::entityQuery('commerce_order')->accessCheck(FALSE)->condition('cart', TRUE)->sort('order_id', 'DESC')->range(0, 1)->execute();
    \Drupal::entityTypeManager()->getStorage('commerce_order')->resetCache();
    $order = Order::load(reset($ids));
    assert($order instanceof OrderInterface);
    return $order;
  }

  /**
   * Tests cart, order pages and receipt, then the settings that turn it off.
   */
  public function testCartOrderAndReceipt(): void {
    $hinge = $this->createProduct('Hinge', ['H-100']);
    $screw = $this->createProduct('Screw', ['S-100']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-HINGE');
    $this->createPartNumber($northwind, 'H-100', 'NW-HINGE');

    // A customer whose lines have no part number never sees the column.
    $this->drupalLogin($northwind);
    $this->addToCart($screw->id());
    $this->drupalGet('/cart');
    $this->assertSession()->pageTextContains('Screw');
    $this->assertSession()->pageTextNotContains('Your part number');

    $this->drupalLogin($acme);
    $this->addToCart($hinge->id());
    $this->addToCart($screw->id());
    $this->drupalGet('/cart');
    $this->assertSession()->elementTextContains('css', 'table', 'Your part number');
    $this->assertSession()->elementTextEquals('css', 'td.views-field-customer-part-number', 'AB-HINGE');
    $this->assertSession()->pageTextNotContains('NW-HINGE');
    // The column follows the product column.
    $headers = array_map(static fn ($th) => trim($th->getText()), $this->getSession()->getPage()->findAll('css', 'table thead th'));
    $this->assertSame(1 + (int) array_search('Item', $headers, TRUE), array_search('Your part number', $headers, TRUE));

    // Place the order; the receipt carries the frozen part number.
    $order = $this->loadCart();
    $order->getState()->applyTransitionById('place');
    $order->save();
    $mails = $this->getMails(['id' => 'commerce_order_receipt']);
    $this->assertCount(1, $mails);
    $body = (string) $mails[0]['body'];
    $this->assertStringContainsString('Your part number: AB-HINGE', preg_replace('/\s+/', ' ', strip_tags($body)));
    $this->assertStringNotContainsString('NW-HINGE', $body);

    $this->drupalGet('/user/' . $acme->id() . '/orders/' . $order->id());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementTextContains('css', 'table', 'Your part number');
    $this->assertSession()->pageTextContains('AB-HINGE');

    $this->drupalLogin($this->adminUser);
    $this->drupalGet('/admin/commerce/orders/' . $order->id());
    $this->assertSession()->pageTextContains('Customer part number');
    $this->assertSession()->pageTextContains('AB-HINGE');

    // Turning the column and the receipt off.
    $this->drupalGet('/admin/commerce/config/customer-part-numbers');
    $this->assertSession()->checkboxChecked('order_item_views[commerce_cart_form]');
    $this->submitForm([
      'label' => 'Your item number',
      'order_item_views[commerce_cart_form]' => FALSE,
      'receipt' => FALSE,
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('commerce_customer_part_number.settings');
    $this->assertNotContains('commerce_cart_form', $config->get('order_item_views'));
    $this->assertContains('commerce_order_item_table', $config->get('order_item_views'));
    $this->assertFalse($config->get('receipt'));
    $this->assertSame('Your item number', $config->get('label'));

    $this->drupalLogin($acme);
    $this->addToCart($hinge->id());
    $this->drupalGet('/cart');
    $this->assertSession()->pageTextNotContains('Your item number');
    $this->assertSession()->pageTextNotContains('AB-HINGE');

    // The new label reaches the order page.
    $this->drupalGet('/user/' . $acme->id() . '/orders/' . $order->id());
    $this->assertSession()->pageTextContains('Your item number');

    $order = $this->loadCart();
    $order->getState()->applyTransitionById('place');
    $order->save();
    $mails = $this->getMails(['id' => 'commerce_order_receipt']);
    $this->assertCount(2, $mails);
    $this->assertStringNotContainsString('AB-HINGE', (string) $mails[1]['body']);
  }

  /**
   * Tests that settings changes reach order pages already in the cache.
   *
   * Nothing else changes between the visits, so only the settings can
   * invalidate the cached order item table.
   */
  public function testSettingsReachCachedOrderPages(): void {
    $this->createProduct('Hinge', ['H-100']);
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-HINGE');
    $this->drupalLogin($acme);
    $this->addToCart($this->variation('H-100')->getProductId());
    $order = $this->loadCart();
    $order->getState()->applyTransitionById('place');
    $order->save();
    $url = '/user/' . $acme->id() . '/orders/' . $order->id();

    $this->drupalGet($url);
    $this->assertSession()->elementTextContains('css', 'table', 'Your part number');
    $this->assertSession()->pageTextContains('AB-HINGE');

    $settings = $this->config('commerce_customer_part_number.settings');
    $settings->set('label', 'Our reference')->save();
    $this->drupalGet($url);
    $this->assertSession()->elementTextContains('css', 'table', 'Our reference');
    $this->assertSession()->pageTextNotContains('Your part number');

    $views = $settings->get('order_item_views');
    $settings->set('order_item_views', [])->save();
    $this->drupalGet($url);
    $this->assertSession()->pageTextNotContains('AB-HINGE');

    // A view added to the settings gets the column at once too.
    $settings->set('order_item_views', $views)->save();
    $this->drupalGet($url);
    $this->assertSession()->pageTextContains('AB-HINGE');
  }

}
