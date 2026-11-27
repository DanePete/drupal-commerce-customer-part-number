<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\EventSubscriber\OrderPlacementSubscriber;
use Drupal\commerce_customer_part_number\OrderPartNumberApplier;
use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\commerce_customer_part_number\OrderProcessor\PartNumberOrderProcessor;
use Drupal\commerce_customer_part_number_test\EventSubscriber\TestSubscriber;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_order\Entity\OrderItemInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the part number on order items: live in the cart, frozen on placing.
 */
#[CoversClass(OrderPartNumberApplier::class)]
#[CoversClass(PartNumberOrderProcessor::class)]
#[CoversClass(OrderPlacementSubscriber::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class OrderSnapshotTest extends CustomerPartNumberKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'entity_test',
    'commerce_customer_part_number_test',
  ];

  /**
   * Reloads an order item.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $item
   *   The item.
   *
   * @return string|null
   *   Its stored part number.
   */
  protected function storedPartNumber(OrderItemInterface $item): ?string {
    \Drupal::entityTypeManager()->getStorage('commerce_order_item')->resetCache([$item->id()]);
    $reloaded = OrderItem::load($item->id());
    $value = $reloaded->get(OrderPartNumberApplierInterface::FIELD_NAME)->value;
    return $value === NULL ? NULL : (string) $value;
  }

  /**
   * Places an order.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   */
  protected function place(OrderInterface $order): void {
    $order = Order::load($order->id());
    $order->getState()->applyTransitionById('place');
    $order->save();
  }

  /**
   * Tests the cart following the mapping, and placement freezing it.
   */
  public function testSnapshotLifecycle(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $w100 = $this->createVariation('W-100');
    $w200 = $this->createVariation('W-200');
    $mapping = $this->createPartNumber($acme, $w100, 'AB-100');
    $this->createPartNumber($northwind, $w100, 'NW-100');

    $this->setCurrentUser($acme);
    $cart = $this->cartProvider->createCart('default', $this->store, $acme);
    $first = $this->cartManager->addEntity($cart, $w100);
    $second = $this->cartManager->addEntity($cart, $w200);
    // The owner comes from the order, never from another customer.
    $this->assertSame('AB-100', $this->storedPartNumber($first));
    $this->assertNull($this->storedPartNumber($second));

    // The cart follows edits made while it is open.
    $mapping->setPartNumber('AB-100-NEW')->save();
    $cart = Order::load($cart->id());
    $cart->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $cart->save();
    $this->assertSame('AB-100-NEW', $this->storedPartNumber($first));

    // A part number added later shows up on the next refresh too.
    $this->createPartNumber($acme, $w200, 'AB-200');
    $cart = Order::load($cart->id());
    $cart->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $cart->save();
    $this->assertSame('AB-200', $this->storedPartNumber($second));

    // Placing freezes the current values, even if the cart was stale.
    $mapping->setPartNumber('AB-100-FINAL')->save();
    $this->place($cart);
    $this->assertSame('AB-100-FINAL', $this->storedPartNumber($first));

    // After placement, mapping changes never rewrite history.
    $mapping->setPartNumber('AB-100-LATER')->save();
    $order = Order::load($cart->id());
    $order->save();
    $this->assertSame('AB-100-FINAL', $this->storedPartNumber($first));
    $mapping->delete();
    $this->assertSame('AB-100-FINAL', $this->storedPartNumber($first));
  }

  /**
   * Tests that an administrator's cart edits store the customer's numbers.
   */
  public function testOwnerComesFromTheOrder(): void {
    $acme = $this->createCustomer();
    $admin = $this->createCustomer(['administer commerce_customer_part_number', 'administer commerce_order']);
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($acme, $variation, 'AB-100');
    $this->createPartNumber($admin, $variation, 'ADMIN-100');

    $this->setCurrentUser($admin);
    $cart = $this->cartProvider->createCart('default', $this->store, $acme);
    $item = $this->cartManager->addEntity($cart, $variation);
    $this->assertSame('AB-100', $this->storedPartNumber($item));
  }

  /**
   * Tests guests, removed numbers and items that are not variations.
   */
  public function testNothingToStore(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $mapping = $this->createPartNumber($acme, $variation, 'AB-100');

    // A guest cart has no owner.
    $guest_cart = $this->cartProvider->createCart('default', $this->store, $this->container->get('current_user'));
    $guest_item = $this->cartManager->addEntity($guest_cart, $variation);
    $this->assertNull($this->storedPartNumber($guest_item));

    // Deleting the mapping clears it from an open cart.
    $cart = $this->cartProvider->createCart('default', $this->store, $acme);
    $item = $this->cartManager->addEntity($cart, $variation);
    $this->assertSame('AB-100', $this->storedPartNumber($item));
    $mapping->delete();
    $cart = Order::load($cart->id());
    $cart->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $cart->save();
    $this->assertNull($this->storedPartNumber($item));

    // An order item without a purchased entity is left alone.
    $custom = OrderItem::create([
      'type' => 'test',
      'title' => 'Custom work',
      'quantity' => 1,
      'unit_price' => ['number' => '5.00', 'currency_code' => 'USD'],
    ]);
    $custom->save();
    $cart = Order::load($cart->id());
    $cart->addItem($custom);
    $cart->setRefreshState(OrderInterface::REFRESH_ON_SAVE);
    $cart->save();
    $this->assertNull($this->storedPartNumber($custom));
  }

  /**
   * Tests that subscribers can change what is stored.
   */
  public function testEventChangesStoredValue(): void {
    \Drupal::state()->set(TestSubscriber::STATE, TRUE);
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($acme, $variation, 'AB-100', 'Left hinge');
    $cart = $this->cartProvider->createCart('default', $this->store, $acme);
    $item = $this->cartManager->addEntity($cart, $variation);
    $this->assertSame('AB-100 (Left hinge)', $this->storedPartNumber($item));
    $this->place($cart);
    $this->assertSame('AB-100 (Left hinge) [placed]', $this->storedPartNumber($item));
  }

}
