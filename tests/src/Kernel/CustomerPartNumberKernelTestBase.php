<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Tests\commerce_cart\Kernel\CartKernelTestBase;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Import\SeenRows;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_price\Price;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\ProductVariationStorageInterface;
use Drupal\user\UserInterface;

/**
 * Shared set-up: a store, products, customers and part numbers.
 */
abstract class CustomerPartNumberKernelTestBase extends CartKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_customer_part_number',
  ];

  /**
   * Permissions of an ordinary business customer.
   */
  protected const CUSTOMER_PERMISSIONS = [
    'view own commerce_customer_part_number',
    'view commerce_product',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_customer_part_number');
    // Deleting users and uninstalling modules both clean up users_data.
    $this->installSchema('user', ['users_data']);
    $this->installSchema('commerce_customer_part_number', [SeenRows::TABLE]);
    $this->installConfig(['commerce_customer_part_number']);
    // As hook_install() does, which kernel tests do not run.
    $this->container->get(KeyRebuilderInterface::class)->markCurrent();
    // User 1 bypasses every permission; burn it so customers are ordinary.
    $this->createUser();
  }

  /**
   * Creates a published product with one variation in the default store.
   *
   * @param string $sku
   *   The SKU.
   * @param bool $published
   *   Whether the variation (and its product) are published.
   *
   * @return \Drupal\commerce_product\Entity\ProductVariationInterface
   *   The variation.
   */
  protected function createVariation(string $sku, bool $published = TRUE): ProductVariationInterface {
    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => $sku,
      'title' => 'Widget ' . $sku,
      'price' => new Price('10.00', 'USD'),
      'status' => $published,
    ]);
    $variation->save();
    $product = Product::create([
      'type' => 'default',
      'title' => 'Widget ' . $sku,
      'stores' => [$this->store],
      'variations' => [$variation],
      'status' => $published,
    ]);
    $product->save();
    $variation = ProductVariation::load($variation->id());
    assert($variation instanceof ProductVariationInterface);
    return $variation;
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
  protected function variationBySku(string $sku): ProductVariationInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_product_variation');
    $this->assertInstanceOf(ProductVariationStorageInterface::class, $storage);
    $variation = $storage->loadBySku($sku);
    $this->assertInstanceOf(ProductVariationInterface::class, $variation);
    return $variation;
  }

  /**
   * Creates a customer account.
   *
   * @param string[] $permissions
   *   The permissions.
   *
   * @return \Drupal\user\UserInterface
   *   The user.
   */
  protected function createCustomer(array $permissions = self::CUSTOMER_PERMISSIONS): UserInterface {
    return $this->createUser($permissions);
  }

  /**
   * Creates and saves a part number.
   *
   * @param \Drupal\user\UserInterface|\Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   * @param string $part_number
   *   The part number.
   * @param string $description
   *   The description.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface
   *   The saved part number.
   */
  protected function createPartNumber(UserInterface|PartNumberOwner $owner, ProductVariationInterface $variation, string $part_number, string $description = ''): CustomerPartNumberInterface {
    $mapping = CustomerPartNumber::create([
      'part_number' => $part_number,
      'variation' => $variation->id(),
      'description' => $description,
    ]);
    $mapping->setPartNumberOwner($owner instanceof PartNumberOwner ? $owner : PartNumberOwner::fromEntity($owner));
    $violations = $mapping->validate();
    $this->assertCount(0, $violations, (string) $violations);
    $mapping->save();
    return $mapping;
  }

  /**
   * Gets a user's owner.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner
   *   The owner.
   */
  protected function ownerOf(UserInterface $user): PartNumberOwner {
    return PartNumberOwner::fromEntity($user);
  }

}
