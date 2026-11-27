<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\Tests\commerce\Functional\CommerceBrowserTestBase;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\Entity\ProductVariationType;
use Drupal\commerce_product\ProductVariationStorageInterface;
use Drupal\user\UserInterface;

/**
 * Shared set-up for the browser tests: products, customers, part numbers.
 */
abstract class CustomerPartNumberBrowserTestBase extends CommerceBrowserTestBase {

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
    'commerce_customer_part_number_test',
  ];

  /**
   * Permissions of an ordinary business customer.
   */
  protected const CUSTOMER_PERMISSIONS = [
    'view own commerce_customer_part_number',
    'manage own commerce_customer_part_number',
    'view commerce_product',
    'view own commerce_order',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Keep the variation titles the tests give ("Hinge H-100") instead of
    // generating them from the product title.
    ProductVariationType::load('default')->setGenerateTitle(FALSE)->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function getAdministratorPermissions() {
    return array_merge(parent::getAdministratorPermissions(), [
      'administer commerce_customer_part_number',
      'administer commerce_product',
      'administer commerce_order',
      'view commerce_product',
    ]);
  }

  /**
   * Creates a published product with one variation per SKU.
   *
   * @param string $title
   *   The product title.
   * @param string[] $sku_list
   *   The SKUs.
   * @param bool $published
   *   Whether the product is published.
   *
   * @return \Drupal\commerce_product\Entity\ProductInterface
   *   The product.
   */
  protected function createProduct(string $title, array $sku_list, bool $published = TRUE): ProductInterface {
    $variations = [];
    foreach ($sku_list as $sku) {
      $variation = $this->createEntity('commerce_product_variation', [
        'type' => 'default',
        'sku' => $sku,
        'title' => $title . ' ' . $sku,
        'price' => ['number' => '12.50', 'currency_code' => 'USD'],
        'status' => $published,
      ]);
      $variations[] = $variation;
    }
    $product = $this->createEntity('commerce_product', [
      'type' => 'default',
      'title' => $title,
      'stores' => [$this->store],
      'variations' => $variations,
      'status' => $published,
    ]);
    assert($product instanceof ProductInterface);
    return $product;
  }

  /**
   * Loads a variation by SKU.
   *
   * @param string $sku
   *   The SKU.
   *
   * @return \Drupal\commerce_product\Entity\ProductVariationInterface
   *   The variation.
   */
  protected function variation(string $sku): ProductVariationInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('commerce_product_variation');
    assert($storage instanceof ProductVariationStorageInterface);
    $variation = $storage->loadBySku($sku);
    assert($variation instanceof ProductVariationInterface);
    return $variation;
  }

  /**
   * Creates a customer.
   *
   * @param string[] $permissions
   *   The permissions; the ordinary customer's by default.
   *
   * @return \Drupal\user\UserInterface
   *   The user.
   */
  protected function createCustomer(array $permissions = self::CUSTOMER_PERMISSIONS): UserInterface {
    return $this->drupalCreateUser($permissions);
  }

  /**
   * Creates a part number.
   *
   * @param \Drupal\user\UserInterface $owner
   *   The owner.
   * @param string $sku
   *   The variation SKU.
   * @param string $part_number
   *   The part number.
   * @param string $description
   *   The description.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface
   *   The part number.
   */
  protected function createPartNumber(UserInterface $owner, string $sku, string $part_number, string $description = ''): CustomerPartNumberInterface {
    $mapping = CustomerPartNumber::create([
      'part_number' => $part_number,
      'variation' => $this->variation($sku)->id(),
      'description' => $description,
    ]);
    $mapping->setPartNumberOwner(PartNumberOwner::fromEntity($owner));
    $mapping->save();
    return $mapping;
  }

  /**
   * Loads a part number by the value it was saved with.
   *
   * Tests find what a form just saved this way rather than by a guessed
   * entity ID, which depends on how many were created before it.
   *
   * @param string $part_number
   *   The part number as saved.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface
   *   The part number.
   */
  protected function loadPartNumber(string $part_number): CustomerPartNumberInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number');
    $storage->resetCache();
    $found = $storage->loadByProperties(['part_number' => $part_number]);
    $this->assertCount(1, $found, "Exactly one part number saved as $part_number.");
    $entity = reset($found);
    assert($entity instanceof CustomerPartNumberInterface);
    return $entity;
  }

}
