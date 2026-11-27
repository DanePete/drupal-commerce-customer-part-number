<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\FunctionalJavascript;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Tests\commerce\FunctionalJavascript\CommerceWebDriverTestBase;
use Drupal\commerce_customer_part_number\Controller\PartNumberController;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Hook\EntityHooks;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the behaviors that run in the browser.
 *
 * The module ships no JavaScript of its own; these test how its output
 * works with Commerce's variation switching and core's autocomplete.
 */
#[CoversClass(EntityHooks::class)]
#[CoversClass(PartNumberController::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class PartNumberJavascriptTest extends CommerceWebDriverTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_cart',
    'commerce_order',
    'commerce_product',
    'commerce_customer_part_number',
  ];

  /**
   * A customer.
   */
  protected UserInterface $customer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // A variation select (rather than attributes) keeps the set-up small;
    // both re-render the variation fields over AJAX the same way.
    EntityFormDisplay::load('commerce_order_item.default.add_to_cart')
      ->setComponent('purchased_entity', ['type' => 'commerce_product_variation_title'])
      ->save();
    ProductVariationType::load('default')->setGenerateTitle(FALSE)->save();

    $variations = [];
    foreach (['V-1', 'V-2', 'V-3'] as $sku) {
      $variations[$sku] = $this->createEntity('commerce_product_variation', [
        'type' => 'default',
        'sku' => $sku,
        'title' => 'Hinge ' . $sku,
        'price' => ['number' => '9.99', 'currency_code' => 'USD'],
      ]);
    }
    $this->createEntity('commerce_product', [
      'type' => 'default',
      'title' => 'Hinge',
      'stores' => [$this->store],
      'variations' => array_values($variations),
    ]);
    $customer = $this->drupalCreateUser([
      'view own commerce_customer_part_number',
      'view commerce_product',
    ]);
    $this->customer = $customer;
    $other = $this->drupalCreateUser(['view own commerce_customer_part_number']);
    foreach (['V-1' => 'AB-<i>1</i>', 'V-2' => 'AB-2'] as $sku => $number) {
      $mapping = CustomerPartNumber::create(['part_number' => $number, 'variation' => $variations[$sku]->id()]);
      $mapping->setPartNumberOwner(PartNumberOwner::fromEntity($customer))->save();
    }
    $mapping = CustomerPartNumber::create(['part_number' => 'AB-OTHER', 'variation' => $variations['V-3']->id()]);
    $mapping->setPartNumberOwner(PartNumberOwner::fromEntity($other))->save();
  }

  /**
   * Tests that switching variations swaps the part number.
   */
  public function testVariationSwitch(): void {
    $this->drupalLogin($this->customer);
    $this->drupalGet('/product/1');
    $page = $this->getSession()->getPage();
    $this->assertSame('AB-<i>1</i>', $this->shownPartNumber());

    $page->selectFieldOption('purchased_entity[0][variation]', '2');
    $this->assertTrue($page->waitFor(10, fn (): bool => $this->shownPartNumber() === 'AB-2'), 'The part number follows the selected variation.');

    // V-3 belongs to another customer's mapping only: nothing is shown,
    // and switching back still works because the wrapper stays.
    $page->selectFieldOption('purchased_entity[0][variation]', '3');
    $this->assertTrue($page->waitFor(10, fn (): bool => $this->shownPartNumber() === NULL));
    $this->assertSession()->pageTextNotContains('AB-OTHER');
    $page->selectFieldOption('purchased_entity[0][variation]', '1');
    $this->assertTrue($page->waitFor(10, fn (): bool => $this->shownPartNumber() === 'AB-<i>1</i>'));
  }

  /**
   * Reads the part number shown on the page.
   *
   * @return string|null
   *   The text, or NULL when none is shown.
   *
   * @phpstan-impure
   */
  protected function shownPartNumber(): ?string {
    return $this->getSession()->getPage()->find('css', '.customer-part-number__value')?->getText();
  }

  /**
   * Tests the part number autocomplete: own numbers, escaped labels.
   */
  public function testAutocomplete(): void {
    $this->drupalPlaceBlock('commerce_customer_part_number_add', ['region' => 'content']);
    $this->drupalLogin($this->customer);
    $this->drupalGet('<front>');
    $assert = $this->assertSession();
    $field = $assert->fieldExists('Your part number');
    $field->setValue('ab');
    $this->getSession()->getDriver()->keyDown($field->getXpath(), 'b');
    $assert->waitOnAutocomplete();
    $items = $this->getSession()->getPage()->findAll('css', '.ui-autocomplete li');
    $labels = array_map(static fn ($item) => $item->getText(), $items);
    // The label is shown as text, never as markup, and only own numbers,
    // in byte order of the normalized number ("2" sorts before "<").
    $this->assertSame(['AB-2: Hinge V-2 (V-2)', 'AB-<i>1</i>: Hinge V-1 (V-1)'], $labels);
    $this->assertEmpty($this->getSession()->getPage()->findAll('css', '.ui-autocomplete li i'));

    // Core renders each suggestion as a link inside the list item.
    $items[0]->find('css', 'a')->click();
    $this->assertSame('AB-2', $field->getValue());
    $this->getSession()->getPage()->pressButton('Add to cart');
    // Wait for the next page rather than assume the click waited for it.
    $this->assertTrue($assert->waitForText('Hinge V-2 was added to your cart.'));
  }

}
