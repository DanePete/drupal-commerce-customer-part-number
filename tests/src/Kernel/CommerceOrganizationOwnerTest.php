<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\UserSession;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\CommerceOrganizationOwnerResolver;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_order\Entity\Order;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the organization owner path against real Commerce 4 services.
 *
 * Commerce 4 ships an organization entity type for its own tests
 * ("commerce_organization_test") and a resolver driven by state. Using them
 * means the services, the "organization_id" order field, the switch event
 * and the published-only rule are Commerce's own, not this module's guess
 * at them. OwnerResolverTest covers the same resolver on Commerce 3 with
 * stand-ins; this runs only where Commerce 4 is installed.
 */
#[CoversClass(CommerceOrganizationOwnerResolver::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class CommerceOrganizationOwnerTest extends CustomerPartNumberKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_organization_test',
  ];

  /**
   * Commerce 4's chain organization resolver interface.
   */
  protected const CHAIN_RESOLVER_INTERFACE = 'Drupal\\commerce\\Resolver\\ChainOrganizationResolverInterface';

  /**
   * Commerce 4's organization switch event class.
   */
  protected const SWITCH_EVENT = 'Drupal\\commerce\\Event\\OrganizationSwitchEvent';

  /**
   * Commerce 4's organization switch event name.
   */
  protected const SWITCH_EVENT_NAME = 'commerce.organization.switch';

  /**
   * A published organization.
   */
  protected ContentEntityInterface $organization;

  /**
   * Another published organization.
   */
  protected ContentEntityInterface $otherOrganization;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Before the parent: on Commerce 3 the test module does not exist and
    // enabling it would fail.
    // Named as strings: these classes do not exist on Commerce 3.
    if (!interface_exists(self::CHAIN_RESOLVER_INTERFACE)) {
      $this->markTestSkipped('Needs the organization API of Commerce 4; Commerce 3 is covered by OwnerResolverTest with stand-in services.');
    }
    parent::setUp();
    $this->installEntitySchema('commerce_organization_test');
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_organization_test');
    $organization = $storage->create(['name' => 'Northwind Traders']);
    $other = $storage->create(['name' => 'Acme Corporation']);
    assert($organization instanceof ContentEntityInterface && $other instanceof ContentEntityInterface);
    $organization->save();
    $other->save();
    $this->organization = $organization;
    $this->otherOrganization = $other;
  }

  /**
   * Returns a class name as a plain string.
   *
   * Static analysis on Commerce 3 cannot find Commerce 4's classes; this
   * keeps them out of its sight, since the test only runs where they exist.
   *
   * @param string $name
   *   The class name.
   *
   * @return class-string
   *   The same name.
   */
  protected function commerceClass(string $name): string {
    assert(class_exists($name));
    return $name;
  }

  /**
   * Makes Commerce's test resolver put an account into an organization.
   *
   * @param string|int $account_id
   *   The user ID.
   * @param int|string|null $organization_id
   *   The organization ID, or NULL for none.
   */
  protected function resolveOrganization(string|int $account_id, int|string|null $organization_id): void {
    $state = \Drupal::state();
    $map = $state->get('commerce_organization_test.organizations', []);
    $map[$account_id . ':' . $this->store->id()] = $organization_id;
    $state->set('commerce_organization_test.organizations', $map);
  }

  /**
   * Tests members share the organization's owner and others do not.
   */
  public function testMembersShareTheOrganizationOwner(): void {
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $member = $this->createCustomer();
    $colleague = $this->createCustomer();
    $loner = $this->createCustomer();
    $other_member = $this->createCustomer();
    $this->resolveOrganization($member->id(), $this->organization->id());
    $this->resolveOrganization($colleague->id(), $this->organization->id());
    $this->resolveOrganization($other_member->id(), $this->otherOrganization->id());
    $resolver->reset();

    $key = 'commerce_organization_test:' . $this->organization->id();
    $this->assertSame($key, $resolver->resolveForAccount($member)->key());
    $this->assertSame($key, $resolver->resolveForAccount($colleague)->key());
    $this->assertSame('commerce_organization_test:' . $this->otherOrganization->id(), $resolver->resolveForAccount($other_member)->key());
    $this->assertSame('user:' . $loner->id(), $resolver->resolveForAccount($loner)->key());
    $this->assertEqualsCanonicalizing(['commerce_organization_test', 'user'], $resolver->getOwnerEntityTypeIds());

    // An unpublished organization is never resolved by Commerce, so its
    // member buys personally until it is published again.
    $this->otherOrganization->set('status', FALSE)->save();
    $resolver->reset();
    $this->assertSame('user:' . $other_member->id(), $resolver->resolveForAccount($other_member)->key());
  }

  /**
   * Tests a part number owned by an organization reaches only its members.
   */
  public function testOrganizationPartNumberIsolation(): void {
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $member = $this->createCustomer();
    $other_member = $this->createCustomer();
    $loner = $this->createCustomer();
    $this->resolveOrganization($member->id(), $this->organization->id());
    $this->resolveOrganization($other_member->id(), $this->otherOrganization->id());
    $resolver->reset();
    $variation = $this->createVariation('W-100');
    $mapping = $this->createPartNumber(PartNumberOwner::fromEntity($this->organization), $variation, 'NW-100');

    $this->assertTrue($mapping->access('view', $member));
    $this->assertFalse($mapping->access('view', $other_member));
    $this->assertFalse($mapping->access('view', $loner));
    $this->assertNotNull($lookup->findByPartNumber($resolver->resolveForAccount($member), 'nw-100'));
    $this->assertNull($lookup->findByPartNumber($resolver->resolveForAccount($other_member), 'nw-100'));
    $this->assertNull($lookup->findByPartNumber($resolver->resolveForAccount($loner), 'nw-100'));

    // The cache context follows the current owner: members share an entry,
    // everyone else gets their own.
    $context = $this->container->get('cache_context.commerce_customer_part_number_owner');
    $keys = [];
    foreach (['member' => $member, 'other' => $other_member, 'loner' => $loner] as $label => $account) {
      $this->setCurrentUser($account);
      $resolver->reset();
      $keys[$label] = $context->getContext();
    }
    $this->assertSame('commerce_organization_test:' . $this->organization->id(), $keys['member']);
    $this->assertCount(3, array_unique($keys));

    // Deleting the organization removes its part numbers.
    $this->organization->delete();
    $this->assertSame(0, $lookup->count(new PartNumberOwner('commerce_organization_test', (int) $this->organization->id())));
  }

  /**
   * Tests the current user follows Commerce's current organization.
   *
   * A buyer who switches organization in a session must see the new one's
   * part numbers at once. The current user is identified by ID, and an ID
   * is an integer on a session and a string on a loaded user, so the
   * comparison must not care which it is.
   */
  public function testCurrentUserFollowsTheSwitchedOrganization(): void {
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $member = $this->createCustomer();
    $this->resolveOrganization($member->id(), $this->organization->id());
    $this->setCurrentUser(new UserSession(['uid' => (int) $member->id()]));
    $resolver->reset();

    // Commerce memoizes the current organization until the switch event.
    $current = $this->container->get('commerce_store.current_organization');
    $this->assertEquals($this->organization->id(), $current->getOrganization()->id());
    $this->resolveOrganization($member->id(), $this->otherOrganization->id());

    // The same buyer, asked about through an account whose ID is a string.
    $account = new UserSession(['uid' => (string) $member->id()]);
    $this->assertSame('commerce_organization_test:' . $this->organization->id(), $resolver->resolveForAccount($account)->key(), 'The current user is answered by the current organization, not by a fresh resolve.');

    $switch = new \ReflectionClass($this->commerceClass(self::SWITCH_EVENT));
    $this->container->get('event_dispatcher')->dispatch($switch->newInstance($account, $this->otherOrganization, $this->organization), self::SWITCH_EVENT_NAME);
    $this->assertSame('commerce_organization_test:' . $this->otherOrganization->id(), $resolver->resolveCurrent()->key());
    $this->assertSame('commerce_organization_test:' . $this->otherOrganization->id(), $this->container->get('cache_context.commerce_customer_part_number_owner')->getContext());

    // Switching back to buying personally.
    $this->resolveOrganization($member->id(), NULL);
    $this->container->get('event_dispatcher')->dispatch($switch->newInstance($account, NULL, $this->otherOrganization), self::SWITCH_EVENT_NAME);
    $this->assertSame('user:' . $member->id(), $resolver->resolveCurrent()->key());
  }

  /**
   * Tests orders resolve to their organization, else their customer.
   */
  public function testOrdersResolveToTheirOrganization(): void {
    $resolver = $this->container->get(ChainOwnerResolverInterface::class);
    $member = $this->createCustomer();
    $order = Order::create([
      'type' => 'default',
      'uid' => $member->id(),
      'store_id' => $this->store->id(),
      'organization_id' => $this->organization->id(),
    ]);
    $this->assertSame('commerce_organization_test:' . $this->organization->id(), $resolver->resolveForOrder($order)->key());
    $personal = Order::create(['type' => 'default', 'uid' => $member->id(), 'store_id' => $this->store->id()]);
    $this->assertSame('user:' . $member->id(), $resolver->resolveForOrder($personal)->key());
    $guest = Order::create(['type' => 'default', 'uid' => 0, 'store_id' => $this->store->id()]);
    $this->assertNull($resolver->resolveForOrder($guest));
  }

}
