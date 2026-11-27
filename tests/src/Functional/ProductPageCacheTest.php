<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Hook\EntityHooks;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLazyBuilders;
use Drupal\commerce_customer_part_number_test\Owner\GroupOwnerResolver;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests product pages show each customer only their own part number.
 *
 * Runs with the internal page cache and the dynamic page cache on, because
 * the danger is a page cached for one customer and served to another.
 */
#[CoversClass(PartNumberLazyBuilders::class)]
#[CoversClass(EntityHooks::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class ProductPageCacheTest extends CustomerPartNumberBrowserTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'page_cache',
    'dynamic_page_cache',
    'entity_test',
  ];

  /**
   * Tests isolation through both page caches, and invalidation.
   */
  public function testIsolationThroughCaches(): void {
    $product = $this->createProduct('Hinge', ['H-100']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $browser = $this->createCustomer(['view commerce_product']);
    $acme_part = $this->createPartNumber($acme, 'H-100', 'AB-100', 'Left hinge');
    $this->createPartNumber($northwind, 'H-100', 'NW-<b>100</b>');
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('view commerce_product')->save();
    $url = $product->toUrl();

    // Anonymous first, twice, so the internal page cache holds the page.
    $this->drupalLogout();
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'MISS');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertSession()->pageTextContains('Hinge');
    $this->assertSession()->pageTextNotContains('Your part number');

    $this->drupalLogin($acme);
    $this->drupalGet($url);
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'AB-100');
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__description', '(Left hinge)');
    $this->assertSession()->pageTextNotContains('NW-');
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'AB-100');

    // Same page from the dynamic page cache, another customer's number.
    $this->drupalLogin($northwind);
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Dynamic-Cache', 'HIT');
    // Escaped, not rendered as markup.
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'NW-<b>100</b>');
    $this->assertSession()->pageTextNotContains('AB-100');
    $this->assertSession()->pageTextNotContains('Left hinge');

    // Signed in without the permission: nothing.
    $this->drupalLogin($browser);
    $this->drupalGet($url);
    $this->assertSession()->pageTextContains('Hinge');
    $this->assertSession()->elementNotExists('css', '.customer-part-number');

    // Anonymous still gets the cached page without anyone's number.
    $this->drupalLogout();
    $this->drupalGet($url);
    $this->assertSession()->responseHeaderEquals('X-Drupal-Cache', 'HIT');
    $this->assertSession()->elementNotExists('css', '.customer-part-number');

    // An edit shows up at once for its owner and nobody else.
    $acme_part->setPartNumber('AB-100-REV2')->save();
    $this->drupalLogin($acme);
    $this->drupalGet($url);
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'AB-100-REV2');
    $this->drupalLogin($northwind);
    $this->drupalGet($url);
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'NW-<b>100</b>');

    // Deleting the mapping removes it; a customer who manages their own
    // part numbers is offered to add one right there.
    $acme_part->delete();
    $this->drupalLogin($acme);
    $this->drupalGet($url);
    $this->assertSession()->elementNotExists('css', '.customer-part-number__value');
    $this->clickLink('Add your part number');
    $this->assertSession()->fieldValueEquals('variation[0][target_id]', 'Hinge H-100 (' . $this->variation('H-100')->id() . ')');
    $this->submitForm(['part_number[0][value]' => 'AB-NEW'], 'Save');
    // Back on the product page, with the new number and a change link.
    $this->assertSession()->addressEquals($url);
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'AB-NEW');
    $this->assertSession()->linkExists('Change your part number');
    // A customer who may only view their numbers gets no links.
    $viewer = $this->createCustomer(['view own commerce_customer_part_number', 'view commerce_product']);
    $this->drupalLogin($viewer);
    $this->drupalGet($url);
    $this->assertSession()->elementNotExists('css', '.customer-part-number');
  }

  /**
   * Tests customers who can only view their numbers, and shared owners.
   *
   * These customers get no manage link, so no "user" cache context reaches
   * the fragment: the owner cache context alone must keep the cached page
   * and fragment from crossing between customers.
   */
  public function testViewOnlyCustomersAndSharedOwnersThroughCaches(): void {
    $product = $this->createProduct('Bracket', ['B-100']);
    $permissions = ['view own commerce_customer_part_number', 'view commerce_product'];
    $acme = $this->createCustomer($permissions);
    $northwind = $this->createCustomer($permissions);
    $stranger = $this->createCustomer($permissions);
    $this->createPartNumber($acme, 'B-100', 'AB-100');
    $this->createPartNumber($northwind, 'B-100', 'NW-100');
    $url = $product->toUrl();

    foreach ([$acme, $northwind, $acme, $northwind, $stranger, $acme] as $round => $account) {
      $this->drupalLogin($account);
      $this->drupalGet($url);
      $expected = match ($account) {
        $acme => 'AB-100',
        $northwind => 'NW-100',
        default => NULL,
      };
      $message = "Round $round, user {$account->id()}";
      if ($expected === NULL) {
        $this->assertSession()->elementNotExists('css', '.customer-part-number');
        continue;
      }
      $this->assertSame($expected, $this->getSession()->getPage()->find('css', '.customer-part-number__value')?->getText(), $message);
      foreach (['AB-100', 'NW-100'] as $other) {
        if ($other !== $expected) {
          $this->assertSession()->pageTextNotContains($other);
        }
      }
    }

    // Two buyers of one group share its part number; a user outside the
    // group, with the same permissions, never receives it.
    $group = EntityTest::create(['name' => 'Acme buying group']);
    $group->save();
    $colleague = $this->createCustomer($permissions);
    \Drupal::state()->set(GroupOwnerResolver::STATE, [
      (int) $acme->id() => (int) $group->id(),
      (int) $colleague->id() => (int) $group->id(),
    ]);
    \Drupal::service(ChainOwnerResolverInterface::class)->reset();
    $mapping = CustomerPartNumber::create(['part_number' => 'GRP-100', 'variation' => $this->variation('B-100')->id()]);
    $mapping->setPartNumberOwner(PartNumberOwner::fromEntity($group));
    $mapping->save();
    foreach ([$acme, $colleague, $stranger, $colleague, $stranger] as $round => $account) {
      $this->drupalLogin($account);
      $this->drupalGet($url);
      $message = "Group round $round, user {$account->id()}";
      if ($account === $stranger) {
        $this->assertSession()->pageTextNotContains('GRP-100');
        $this->assertSession()->pageTextNotContains('AB-100');
        continue;
      }
      $this->assertSame('GRP-100', $this->getSession()->getPage()->find('css', '.customer-part-number__value')?->getText(), $message);
    }
  }

  /**
   * Tests that the display component can be hidden and moved.
   */
  public function testDisplayComponent(): void {
    $product = $this->createProduct('Bracket', ['B-100']);
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, 'B-100', 'BR-1');
    $this->drupalLogin($acme);
    $this->drupalGet($product->toUrl());
    $this->assertSession()->elementExists('css', '.customer-part-number');
    // It sits after the price and before Commerce's add to cart form.
    $html = $this->getSession()->getPage()->getContent();
    $position = strpos($html, 'class="customer-part-number"');
    $this->assertGreaterThan(strpos($html, 'product--variation-field--variation_price__'), $position);
    $this->assertLessThan(strpos($html, 'commerce-order-item-add-to-cart-form'), $position);

    $display = EntityViewDisplay::load('commerce_product_variation.default.default') ?? EntityViewDisplay::create([
      'targetEntityType' => 'commerce_product_variation',
      'bundle' => 'default',
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $display->removeComponent(EntityHooks::EXTRA_FIELD)->save();
    // Commerce renders variation fields into the product without their
    // display's cache tags, so a display change needs a render cache clear,
    // as it would after any Manage display change.
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['rendered']);
    $this->drupalGet($product->toUrl());
    $this->assertSession()->elementNotExists('css', '.customer-part-number');
  }

}
