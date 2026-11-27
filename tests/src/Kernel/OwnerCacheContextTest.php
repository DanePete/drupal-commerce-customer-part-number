<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Session\AnonymousUserSession;
use Drupal\commerce_customer_part_number\Cache\Context\PartNumberOwnerCacheContext;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLazyBuilders;
use Drupal\commerce_customer_part_number_test\Owner\GroupOwnerResolver;
use Drupal\entity_test\Entity\EntityTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that render caches really vary by whose part numbers are shown.
 *
 * Customers who may only view their part numbers get no "user" cache context
 * from a manage link, so the owner context is the only thing standing
 * between one customer's cached fragment and the next customer. These tests
 * render through the render cache, with the contexts the module declares,
 * and fail when the owner context stops telling customers apart.
 */
#[CoversClass(PartNumberOwnerCacheContext::class)]
#[CoversClass(PartNumberLazyBuilders::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class OwnerCacheContextTest extends CustomerPartNumberKernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
  }

  /**
   * Renders the variation's part number through the render cache.
   *
   * @param int|string $variation_id
   *   The variation ID.
   *
   * @return string
   *   The HTML.
   */
  protected function renderPartNumber(int|string $variation_id): string {
    $element = [
      '#lazy_builder' => ['commerce_customer_part_number.lazy_builders:variationPartNumber', [(int) $variation_id]],
      '#cache' => ['keys' => ['commerce_customer_part_number', 'variation', (string) $variation_id]],
    ];
    return (string) $this->container->get('renderer')->renderInIsolation($element);
  }

  /**
   * Tests view-only customers each get their own fragment.
   */
  public function testViewOnlyCustomersDoNotShareFragments(): void {
    $variation = $this->createVariation('W-100');
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $outsider = $this->createCustomer();
    $this->createPartNumber($acme, $variation, 'AB-100');
    $this->createPartNumber($northwind, $variation, 'NW-100');

    $this->setCurrentUser($acme);
    $this->assertStringContainsString('AB-100', $this->renderPartNumber($variation->id()));
    // Rendered again, from the render cache.
    $this->assertStringContainsString('AB-100', $this->renderPartNumber($variation->id()));

    $this->setCurrentUser($northwind);
    $html = $this->renderPartNumber($variation->id());
    $this->assertStringContainsString('NW-100', $html);
    $this->assertStringNotContainsString('AB-100', $html);

    // Someone with the same permissions and no part number gets nothing
    // from either customer's cached fragment.
    $this->setCurrentUser($outsider);
    $html = $this->renderPartNumber($variation->id());
    $this->assertStringNotContainsString('AB-100', $html);
    $this->assertStringNotContainsString('NW-100', $html);
  }

  /**
   * Tests members of one group share a fragment and outsiders do not get it.
   */
  public function testGroupMembersShareAndOutsidersDoNot(): void {
    $group = EntityTest::create(['name' => 'Acme buying group']);
    $group->save();
    $buyer = $this->createCustomer();
    $colleague = $this->createCustomer();
    $outsider = $this->createCustomer();
    \Drupal::state()->set(GroupOwnerResolver::STATE, [
      (int) $buyer->id() => (int) $group->id(),
      (int) $colleague->id() => (int) $group->id(),
    ]);
    $this->container->get(ChainOwnerResolverInterface::class)->reset();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber(PartNumberOwner::fromEntity($group), $variation, 'GRP-100');

    $this->setCurrentUser($buyer);
    $this->assertStringContainsString('GRP-100', $this->renderPartNumber($variation->id()));
    $this->setCurrentUser($colleague);
    $this->assertStringContainsString('GRP-100', $this->renderPartNumber($variation->id()));
    $this->setCurrentUser($outsider);
    $this->assertStringNotContainsString('GRP-100', $this->renderPartNumber($variation->id()));
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertStringNotContainsString('GRP-100', $this->renderPartNumber($variation->id()));
  }

  /**
   * Tests the context's value tells owners apart.
   */
  public function testContextValues(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $context = $this->container->get('cache_context.commerce_customer_part_number_owner');
    $values = [];
    foreach ([$acme, $northwind, new AnonymousUserSession()] as $account) {
      $this->setCurrentUser($account);
      $values[] = $context->getContext();
    }
    $this->assertSame(['user:' . $acme->id(), 'user:' . $northwind->id(), 'none'], $values);
  }

}
