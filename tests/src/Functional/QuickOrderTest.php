<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\commerce_customer_part_number\Form\AddByPartNumberForm;
use Drupal\commerce_customer_part_number\Form\QuickOrderForm;
use Drupal\commerce_customer_part_number\Plugin\Block\AddByPartNumberBlock;
use Drupal\commerce_customer_part_number\Plugin\views\area\PartNumberMatch;
use Drupal\commerce_customer_part_number\QuickOrder\PartNumberCart;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests ordering and searching by the customer's own part numbers.
 */
#[CoversClass(QuickOrderForm::class)]
#[CoversClass(AddByPartNumberForm::class)]
#[CoversClass(AddByPartNumberBlock::class)]
#[CoversClass(PartNumberCart::class)]
#[CoversClass(PartNumberMatch::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class QuickOrderTest extends CustomerPartNumberBrowserTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'dynamic_page_cache',
  ];

  /**
   * Gets the quantities in the customer's carts, keyed by SKU.
   *
   * @return array<string, string>
   *   The quantities.
   */
  protected function cartQuantities(): array {
    \Drupal::entityTypeManager()->getStorage('commerce_order')->resetCache();
    \Drupal::entityTypeManager()->getStorage('commerce_order_item')->resetCache();
    $quantities = [];
    foreach (Order::loadMultiple() as $order) {
      foreach ($order->getItems() as $item) {
        $variation = $item->getPurchasedEntity();
        $this->assertInstanceOf(ProductVariationInterface::class, $variation);
        $sku = $variation->getSku();
        $quantities[$sku] = (string) (float) $item->getQuantity();
      }
    }
    ksort($quantities);
    return $quantities;
  }

  /**
   * Tests pasting lines: all or nothing, and only own numbers.
   */
  public function testPasteLines(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $this->createProduct('Retired', ['R-100'], FALSE);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-100');
    $this->createPartNumber($acme, 'H-200', 'AB 200');
    $this->createPartNumber($acme, 'R-100', 'AB-RETIRED');
    $this->createPartNumber($northwind, 'H-100', 'NW-100');
    $this->drupalLogin($acme);

    $this->drupalGet('/part-numbers/quick-order');
    $this->submitForm(['lines' => "ab-100, 2\nNW-100, 1\nAB-RETIRED\nAB 200, x\nUNKNOWN"], 'Add to cart');
    $this->assertSession()->pageTextContains('Nothing was added. Fix these 4 problems and try again:');
    // Listed in line order, whichever check found them.
    $items = array_map(static fn ($li) => $li->getText(), $this->getSession()->getPage()->findAll('css', '[role="alert"] li, .messages--error li'));
    $this->assertSame([
      'Line 2: "NW-100" is not one of your part numbers.',
      'Line 3: AB-RETIRED is not available to order.',
      'Line 4: "x" is not a valid quantity.',
      'Line 5: "UNKNOWN" is not one of your part numbers.',
    ], array_values(array_unique($items)));
    $this->assertSame([], $this->cartQuantities());

    $this->submitForm(['lines' => "ab-100, 2\nAB 200\t3\nAB-100;1.5"], 'Add to cart');
    $this->assertSession()->pageTextContains('Added 3 lines to your cart.');
    $this->assertSession()->linkExists('View cart');
    // Repeated lines combine into one cart line.
    $this->assertSame(['H-100' => '3.5', 'H-200' => '3'], $this->cartQuantities());
  }

  /**
   * Tests the block and the part number autocomplete behind it.
   */
  public function testBlockAndAutocomplete(): void {
    $this->createProduct('Hinge', ['H-100']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-<i>100</i>');
    $this->createPartNumber($northwind, 'H-100', 'AB-999');
    $this->drupalPlaceBlock('commerce_customer_part_number_add', ['region' => 'content']);

    // The block is invisible to visitors who cannot use part numbers.
    $this->drupalGet('<front>');
    $this->assertSession()->buttonNotExists('Add to cart');

    $this->drupalLogin($acme);
    $this->drupalGet('<front>');
    $field = $this->getSession()->getPage()->findField('Your part number');
    $path = $field->getAttribute('data-autocomplete-path');
    $this->drupalGet($path, ['query' => ['q' => 'ab']]);
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'private');
    $matches = Json::decode($this->getSession()->getPage()->getContent());
    $this->assertCount(1, $matches, 'Only own part numbers are suggested.');
    $this->assertSame('AB-<i>100</i>', $matches[0]['value']);
    $this->assertSame('AB-&lt;i&gt;100&lt;/i&gt;: Hinge H-100 (H-100)', $matches[0]['label']);
    $this->drupalGet($path, ['query' => ['q' => 'AB-9']]);
    $this->assertSame([], Json::decode($this->getSession()->getPage()->getContent()));
    $this->drupalGet($path, ['query' => ['q' => str_repeat('x', 200)]]);
    $this->assertSame([], Json::decode($this->getSession()->getPage()->getContent()));

    // The block's form does not make the pages it is on uncacheable. (The
    // front page of a test site is the user's own profile, which is per
    // user anyway; a search page is not.)
    $this->drupalGet('/test-cpn-search');
    $this->drupalGet('/test-cpn-search');
    $session = $this->getSession();
    $this->assertSession()->buttonExists('Add to cart');
    $this->assertSame('HIT', $session->getResponseHeader('X-Drupal-Dynamic-Cache'), sprintf('Contexts: %s; max-age: %s', $session->getResponseHeader('X-Drupal-Cache-Contexts'), $session->getResponseHeader('X-Drupal-Cache-Max-Age')));
    $this->drupalGet('<front>');
    $this->submitForm(['part_number' => 'ab-<i>100</i>', 'quantity' => '4'], 'Add to cart');
    $this->assertSession()->pageTextContains('Hinge H-100 was added to your cart.');
    $this->assertSame(['H-100' => '4'], $this->cartQuantities());

    $this->submitForm(['part_number' => 'AB-999', 'quantity' => '1'], 'Add to cart');
    $this->assertSession()->pageTextContains('"AB-999" is not one of your part numbers.');
    $this->submitForm(['part_number' => 'ab-<i>100</i>', 'quantity' => '0'], 'Add to cart');
    $this->assertSame(['H-100' => '4'], $this->cartQuantities());
  }

  /**
   * Tests the search results area: own match only, per owner caching.
   */
  public function testSearchArea(): void {
    $this->createProduct('Hinge', ['H-100']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-100');
    $url = '/test-cpn-search';

    $this->drupalLogin($acme);
    $this->drupalGet($url, ['query' => ['keys' => 'ab-100']]);
    $this->assertSession()->pageTextContains('Your part number AB-100 is Hinge H-100 (SKU H-100).');
    $this->assertSession()->linkExists('Hinge H-100');
    $this->drupalGet($url, ['query' => ['keys' => 'ab-100']]);
    $session = $this->getSession();
    $this->assertSame('HIT', $session->getResponseHeader('X-Drupal-Dynamic-Cache'), sprintf('Contexts: %s; max-age: %s', $session->getResponseHeader('X-Drupal-Cache-Contexts'), $session->getResponseHeader('X-Drupal-Cache-Max-Age')));
    // The button names the part number it adds, starting with its visible
    // text, so a screen reader or voice control user can tell it apart.
    $this->assertSession()->elementAttributeContains('css', '.customer-part-number-match input[type="submit"]', 'aria-label', 'Add to cart, part number AB-100');
    $this->submitForm(['quantity' => '2'], 'Add to cart');
    $this->assertSession()->pageTextContains('Hinge H-100 was added to your cart.');
    $this->assertSame(['H-100' => '2'], $this->cartQuantities());

    // The same URL for another customer: no match, nothing leaked.
    $this->drupalLogin($northwind);
    $this->drupalGet($url, ['query' => ['keys' => 'ab-100']]);
    $this->assertSession()->pageTextNotContains('Your part number');
    $this->assertSession()->pageTextContains('No products match.');

    // Ordinary search still works around the area.
    $this->drupalGet($url, ['query' => ['keys' => 'Hinge']]);
    $this->assertSession()->pageTextContains('Hinge H-100');
    $this->assertSession()->pageTextNotContains('Your part number');
  }

  /**
   * Tests the JSON data endpoint for decoupled front ends.
   */
  public function testDataEndpoint(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $this->createProduct('Secret', ['S-100'], FALSE);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-100', 'Left door');
    $this->createPartNumber($acme, 'S-100', 'AB-SECRET');
    $this->createPartNumber($northwind, 'H-200', 'NW-200');
    $ids = [
      'H-100' => (int) $this->variation('H-100')->id(),
      'H-200' => (int) $this->variation('H-200')->id(),
      'S-100' => (int) $this->variation('S-100')->id(),
    ];
    $query = [
      'variation' => array_values($ids),
      'part_number' => ['ab-100', 'AB-SECRET', 'NW-200'],
    ];

    $this->drupalLogin($acme);
    $data = json_decode($this->drupalGet('/part-numbers/data', ['query' => $query]), TRUE);
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');
    $this->assertSession()->responseHeaderContains('Content-Type', 'application/json');
    // Only Acme's own numbers, and only for products Acme may view.
    $this->assertSame([
      'variations' => [
        (string) $ids['H-100'] => ['part_number' => 'AB-100', 'description' => 'Left door'],
      ],
      'part_numbers' => [
        'ab-100' => ['variation' => $ids['H-100'], 'sku' => 'H-100', 'part_number' => 'AB-100'],
      ],
    ], $data);

    // A comma-separated list works too.
    $data = json_decode($this->drupalGet('/part-numbers/data', ['query' => ['variation' => implode(',', $ids)]]), TRUE);
    // JSON object keys come back as integer array keys.
    $this->assertSame([$ids['H-100']], array_keys($data['variations']));

    $this->drupalLogin($northwind);
    $data = json_decode($this->drupalGet('/part-numbers/data', ['query' => $query]), TRUE);
    $this->assertSame([$ids['H-200']], array_keys($data['variations']));
    $this->assertSame(['NW-200'], array_keys($data['part_numbers']));

    // Too many at once.
    $this->drupalGet('/part-numbers/data', ['query' => ['variation' => range(1, 201)]]);
    $this->assertSession()->statusCodeEquals(400);

    // Nothing for visitors.
    $this->drupalLogout();
    $this->drupalGet('/part-numbers/data', ['query' => $query]);
    $this->assertSession()->statusCodeEquals(403);
  }

}
