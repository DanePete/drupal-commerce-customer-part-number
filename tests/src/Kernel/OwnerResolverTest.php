<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\commerce_customer_part_number\Cache\Context\PartNumberOwnerCacheContext;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolver;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\CommerceOrganizationOwnerResolver;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\Owner\UserOwnerResolver;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number_organization_test\FakeChainOrganizationResolver;
use Drupal\commerce_customer_part_number_organization_test\FakeCurrentOrganization;
use Drupal\commerce_customer_part_number_test\Owner\GroupOwnerResolver;
use Drupal\commerce_order\Entity\Order;
use Drupal\entity_test\Entity\EntityTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who owns part numbers: users, site groups and Commerce 4 orgs.
 *
 * Commerce 4 is not installable next to Commerce 3, so the organization
 * test module provides services with Commerce 4's IDs and method names,
 * and the "organization_id" order field. That is exactly the surface the
 * organization resolver relies on.
 */
#[CoversClass(ChainOwnerResolver::class)]
#[CoversClass(UserOwnerResolver::class)]
#[CoversClass(CommerceOrganizationOwnerResolver::class)]
#[CoversClass(PartNumberOwnerCacheContext::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class OwnerResolverTest extends CustomerPartNumberKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'entity_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
  }

  /**
   * Tests the per-user default.
   */
  public function testUserOwner(): void {
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $acme = $this->createCustomer();
    $this->assertTrue($resolver->resolveForAccount($acme)->equals(new PartNumberOwner('user', (int) $acme->id())));
    $anonymous = new AnonymousUserSession();
    $this->assertNull($resolver->resolveForAccount($anonymous));
    $this->assertSame(['user'], $resolver->getOwnerEntityTypeIds());

    $this->setCurrentUser($acme);
    $context = $this->container->get('cache_context.commerce_customer_part_number_owner');
    $this->assertSame('user:' . $acme->id(), $context->getContext());
    $this->setCurrentUser($anonymous);
    $this->assertSame('none', $context->getContext());

    $order = Order::create(['type' => 'default', 'uid' => $acme->id(), 'store_id' => $this->store->id()]);
    $this->assertTrue($resolver->resolveForOrder($order)->equals($this->ownerOf($acme)));
    $guest = Order::create(['type' => 'default', 'uid' => 0, 'store_id' => $this->store->id()]);
    $this->assertNull($resolver->resolveForOrder($guest));
  }

  /**
   * Tests a site resolver sharing one owner between two buyers.
   */
  public function testSiteResolverSharesOwner(): void {
    $this->enableModules(['commerce_customer_part_number_test']);
    $group = EntityTest::create(['name' => 'Acme buying group']);
    $group->save();
    $buyer = $this->createCustomer();
    $colleague = $this->createCustomer();
    $outsider = $this->createCustomer();
    \Drupal::state()->set(GroupOwnerResolver::STATE, [
      (int) $buyer->id() => (int) $group->id(),
      (int) $colleague->id() => (int) $group->id(),
    ]);
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $resolver->reset();

    $variation = $this->createVariation('W-100');
    $this->createPartNumber(PartNumberOwner::fromEntity($group), $variation, 'ACME-1');
    $lookup = $this->container->get(PartNumberLookupInterface::class);

    $this->assertSame('entity_test:' . $group->id(), $resolver->resolveForAccount($buyer)->key());
    $this->assertTrue($resolver->resolveForAccount($buyer)->equals($resolver->resolveForAccount($colleague)));
    $this->assertNotNull($lookup->findByPartNumber($resolver->resolveForAccount($colleague), 'acme-1'));
    $this->assertNull($lookup->findByPartNumber($resolver->resolveForAccount($outsider), 'acme-1'));
    $this->assertSame('user', $resolver->resolveForAccount($outsider)->entityTypeId);
    $this->assertEqualsCanonicalizing(['entity_test', 'user'], $resolver->getOwnerEntityTypeIds());

    // Both members see the same owner key, so they share cache entries.
    $context = $this->container->get('cache_context.commerce_customer_part_number_owner');
    $this->setCurrentUser($buyer);
    $buyer_key = $context->getContext();
    $this->setCurrentUser($colleague);
    $this->assertSame($buyer_key, $context->getContext());
  }

  /**
   * Tests the Commerce 4 organization resolver, current user and order.
   */
  public function testCommerceOrganizations(): void {
    if (interface_exists('Drupal\\commerce\\Resolver\\ChainOrganizationResolverInterface')) {
      $this->markTestSkipped('Commerce 4 provides the organization services itself, and the stand-ins would replace them; CommerceOrganizationOwnerTest covers the real ones.');
    }
    $this->enableModules(['commerce_customer_part_number_organization_test']);
    // The organization_id order field appears with the module.
    \Drupal::service('entity_field.manager')->clearCachedFieldDefinitions();
    $definition = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('commerce_order')['organization_id'];
    \Drupal::entityDefinitionUpdateManager()->installFieldStorageDefinition('organization_id', 'commerce_order', 'commerce_customer_part_number_organization_test', $definition);

    $org = EntityTest::create(['name' => 'Northwind Traders']);
    $org->save();
    $other_org = EntityTest::create(['name' => 'Acme Corporation']);
    $other_org->save();
    $member = $this->createCustomer();
    $loner = $this->createCustomer();
    \Drupal::state()->set(FakeChainOrganizationResolver::STATE, [(int) $member->id() => (int) $org->id()]);
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $resolver->reset();

    // Another account resolves through the chain organization resolver.
    $this->assertSame('entity_test:' . $org->id(), $resolver->resolveForAccount($member)->key());
    $this->assertSame('user:' . $loner->id(), $resolver->resolveForAccount($loner)->key());
    $this->assertSame(['entity_test', 'user'], $resolver->getOwnerEntityTypeIds());

    // The current user resolves through the current organization, which
    // honors a switch.
    $this->setCurrentUser($member);
    $resolver->reset();
    $this->assertSame('entity_test:' . $org->id(), $resolver->resolveCurrent()->key());
    \Drupal::state()->set(FakeCurrentOrganization::SWITCHED, [(int) $member->id() => (int) $other_org->id()]);
    // Answers are memoized until Commerce 4 announces the switch.
    $this->assertSame('entity_test:' . $org->id(), $resolver->resolveCurrent()->key());
    $this->container->get('event_dispatcher')->dispatch(new \stdClass(), 'commerce.organization.switch');
    $this->assertSame('entity_test:' . $other_org->id(), $resolver->resolveCurrent()->key());
    // Switching to "personal" makes the user the owner again.
    \Drupal::state()->set(FakeCurrentOrganization::SWITCHED, [(int) $member->id() => NULL]);
    $resolver->reset();
    $this->assertSame('user:' . $member->id(), $resolver->resolveCurrent()->key());

    // Orders resolve to their organization, else their customer.
    $order = Order::create([
      'type' => 'default',
      'uid' => $member->id(),
      'store_id' => $this->store->id(),
      'organization_id' => $org->id(),
    ]);
    $this->assertSame('entity_test:' . $org->id(), $resolver->resolveForOrder($order)->key());
    $personal = Order::create(['type' => 'default', 'uid' => $member->id(), 'store_id' => $this->store->id()]);
    $this->assertSame('user:' . $member->id(), $resolver->resolveForOrder($personal)->key());

    // Deleting an organization deletes its part numbers.
    $variation = $this->createVariation('W-100');
    $this->createPartNumber(PartNumberOwner::fromEntity($org), $variation, 'NW-1');
    $org->delete();
    $this->assertSame(0, $this->container->get(PartNumberLookupInterface::class)->count(new PartNumberOwner('entity_test', (int) $org->id())));
  }

  /**
   * Tests priority order and memoization per account.
   */
  public function testChainPriorityAndMemo(): void {
    $current_user = $this->container->get('current_user');
    $chain = new ChainOwnerResolver($current_user);
    $low = new class () extends UserOwnerResolver {

      /**
       * How often this resolver was asked.
       */
      public int $calls = 0;

      /**
       * {@inheritdoc}
       */
      public function resolveForAccount(AccountInterface $account): PartNumberOwner {
        $this->calls++;
        return new PartNumberOwner('user', 999);
      }

    };
    $high = new class () extends UserOwnerResolver {

      /**
       * {@inheritdoc}
       */
      public function resolveForAccount(AccountInterface $account): ?PartNumberOwner {
        return (int) $account->id() === 2 ? new PartNumberOwner('entity_test', 7) : NULL;
      }

    };
    $chain->addResolver($low, -10);
    $chain->addResolver($high, 10);
    $first = $this->createCustomer();
    $second = $this->createCustomer();
    $this->assertSame(2, (int) $first->id());

    $this->assertSame('entity_test:7', $chain->resolveForAccount($first)->key());
    $this->assertSame('user:999', $chain->resolveForAccount($second)->key());
    $this->assertSame('user:999', $chain->resolveForAccount($second)->key());
    $this->assertSame(1, $low->calls, 'The answer for an account is memoized.');
    $chain->reset();
    $chain->resolveForAccount($second);
    $this->assertSame(2, $low->calls);
  }

}
