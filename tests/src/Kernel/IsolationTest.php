<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\CustomerPartNumberQueryAccessHandler;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Hook\ViewsHooks;
use Drupal\commerce_customer_part_number\Plugin\views\field\CurrentCustomerPartNumber as CurrentCustomerPartNumberField;
use Drupal\commerce_customer_part_number\Plugin\views\filter\CurrentCustomerPartNumber as CurrentCustomerPartNumberFilter;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that no customer can reach another customer's part numbers.
 *
 * Covers entity access, field access, access-checked entity queries, a
 * Views listing built on the part number table, the variation Views field
 * and filter, and the Views data guard against reverse relationships.
 */
#[CoversClass(CustomerPartNumberAccessControlHandler::class)]
#[CoversClass(CustomerPartNumberQueryAccessHandler::class)]
#[CoversClass(CurrentCustomerPartNumberField::class)]
#[CoversClass(CurrentCustomerPartNumberFilter::class)]
#[CoversClass(ViewsHooks::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class IsolationTest extends CustomerPartNumberKernelTestBase {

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
    $this->installConfig(['commerce_customer_part_number_test']);
  }

  /**
   * Tests entity and field access for every kind of user.
   */
  public function testEntityAccess(): void {
    $acme = $this->createCustomer(['view own commerce_customer_part_number']);
    $acme_manager = $this->createCustomer(['manage own commerce_customer_part_number']);
    $northwind = $this->createCustomer(['manage own commerce_customer_part_number']);
    $no_permission = $this->createCustomer([]);
    $admin = $this->createCustomer(['administer commerce_customer_part_number']);
    $variation = $this->createVariation('W-100');
    $acme_part = $this->createPartNumber($acme, $variation, 'AB-100');
    $manager_part = $this->createPartNumber($acme_manager, $variation, 'MG-100');

    $anonymous = new AnonymousUserSession();
    $matrix = [
      // [account, entity, view, update, delete].
      'owner with view permission' => [$acme, $acme_part, TRUE, FALSE, FALSE],
      'owner with manage permission' => [$acme_manager, $manager_part, TRUE, TRUE, TRUE],
      'another customer with manage permission' => [$northwind, $acme_part, FALSE, FALSE, FALSE],
      'a viewer looking at another customer' => [$acme, $manager_part, FALSE, FALSE, FALSE],
      'no permission' => [$no_permission, $acme_part, FALSE, FALSE, FALSE],
      'anonymous' => [$anonymous, $acme_part, FALSE, FALSE, FALSE],
      'administrator' => [$admin, $acme_part, TRUE, TRUE, TRUE],
    ];
    foreach ($matrix as $label => [$account, $entity, $view, $update, $delete]) {
      $this->assertSame($view, $entity->access('view', $account), "$label: view");
      $this->assertSame($update, $entity->access('update', $account), "$label: update");
      $this->assertSame($delete, $entity->access('delete', $account), "$label: delete");
    }

    // The result varies by owner, not by user, so organization members can
    // share caches.
    $result = $acme_part->access('view', $acme, TRUE);
    $this->assertInstanceOf(AccessResult::class, $result);
    $this->assertContains(CustomerPartNumberAccessControlHandler::OWNER_CONTEXT, $result->getCacheContexts());
    $this->assertContains('user.permissions', $result->getCacheContexts());

    $handler = \Drupal::entityTypeManager()->getAccessControlHandler('commerce_customer_part_number');
    $this->assertTrue($handler->createAccess(NULL, $acme_manager));
    $this->assertFalse($handler->createAccess(NULL, $acme));
    $this->assertTrue($handler->createAccess(NULL, $admin));

    // Only administrators may move a part number to another customer.
    foreach (['owner_type', 'owner_id'] as $field) {
      $this->assertFalse($acme_part->get($field)->access('edit', $acme_manager), $field);
      $this->assertTrue($acme_part->get($field)->access('edit', $admin), $field);
    }
    $this->assertFalse($acme_part->get('part_number_normalized')->access('edit', $admin));
    $this->assertTrue($manager_part->get('part_number')->access('edit', $acme_manager));
  }

  /**
   * Tests that access-checked entity queries only return own rows.
   */
  public function testQueryAccess(): void {
    $acme = $this->createCustomer(['view own commerce_customer_part_number']);
    $northwind = $this->createCustomer(['view own commerce_customer_part_number']);
    $no_permission = $this->createCustomer([]);
    $admin = $this->createCustomer(['administer commerce_customer_part_number']);
    $variation = $this->createVariation('W-100');
    $acme_part = $this->createPartNumber($acme, $variation, 'AB-100');
    $northwind_part = $this->createPartNumber($northwind, $variation, 'NW-100');

    $storage = \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number');
    $ids = fn () => array_values(array_map('intval', $storage->getQuery()->accessCheck(TRUE)->sort('id')->execute()));

    $this->setCurrentUser($acme);
    $this->assertSame([(int) $acme_part->id()], $ids());
    // Even naming the other customer's number finds nothing.
    $this->assertSame([], array_values($storage->getQuery()->accessCheck(TRUE)->condition('part_number', 'NW-100')->execute()));

    $this->setCurrentUser($northwind);
    $this->assertSame([(int) $northwind_part->id()], $ids());

    $this->setCurrentUser($no_permission);
    $this->assertSame([], $ids());

    $this->setCurrentUser($admin);
    $this->assertSame([(int) $acme_part->id(), (int) $northwind_part->id()], $ids());

    // Unchecked queries are for trusted code and see everything.
    $this->setCurrentUser($acme);
    $this->assertCount(2, $storage->getQuery()->accessCheck(FALSE)->execute());
  }

  /**
   * Tests a Views listing built on the part number table.
   */
  public function testViewsListingIsScopedToOwner(): void {
    $acme = $this->createCustomer(['view own commerce_customer_part_number']);
    $northwind = $this->createCustomer(['view own commerce_customer_part_number']);
    $variation = $this->createVariation('W-100');
    $other = $this->createVariation('W-200');
    $this->createPartNumber($acme, $variation, 'AB-100');
    $this->createPartNumber($acme, $other, 'AB-200');
    $this->createPartNumber($northwind, $variation, 'NW-100');

    $rows = function (): array {
      $view = Views::getView('test_cpn_list');
      $view->setDisplay('default');
      $view->execute();
      $values = [];
      foreach ($view->result as $row) {
        $this->assertInstanceOf(CustomerPartNumberInterface::class, $row->_entity);
        $values[] = $row->_entity->getPartNumber();
      }
      return $values;
    };
    $this->setCurrentUser($acme);
    $this->assertSame(['AB-100', 'AB-200'], $rows());
    $this->setCurrentUser($northwind);
    $this->assertSame(['NW-100'], $rows());
    $this->setCurrentUser($this->createCustomer([]));
    $this->assertSame([], $rows());
  }

  /**
   * Tests the variation field and filter against the current owner.
   */
  public function testVariationViewsHandlers(): void {
    $acme = $this->createCustomer(['view own commerce_customer_part_number']);
    $northwind = $this->createCustomer(['view own commerce_customer_part_number']);
    $w100 = $this->createVariation('W-100');
    $w200 = $this->createVariation('W-200');
    $this->createVariation('W-300');
    $this->createPartNumber($acme, $w100, 'AB-100');
    $this->createPartNumber($acme, $w200, 'AB-200 special');
    $this->createPartNumber($northwind, $w200, 'NW-200');

    $run = function (string $operator, string $value = ''): array {
      $view = Views::getView('test_cpn_variations');
      $view->setDisplay('default');
      $view->setHandlerOption('default', 'filter', 'commerce_customer_part_number_current', 'operator', $operator);
      $view->setHandlerOption('default', 'filter', 'commerce_customer_part_number_current', 'value', $value);
      $view->preview();
      $rows = [];
      foreach ($view->result as $index => $row) {
        $this->assertInstanceOf(ProductVariationInterface::class, $row->_entity);
        $rows[$row->_entity->getSku()] = (string) $view->style_plugin->getField($index, 'commerce_customer_part_number_current');
      }
      return $rows;
    };

    $this->setCurrentUser($acme);
    $this->assertSame(['W-100' => 'AB-100', 'W-200' => 'AB-200 special'], $run('has'));
    $this->assertSame(['W-300' => ''], $run('not'));
    $this->assertSame(['W-100' => 'AB-100'], $run('=', ' ab-100 '));
    $this->assertSame(['W-200' => 'AB-200 special'], $run('starts', 'ab-2'));
    $this->assertSame(['W-200' => 'AB-200 special'], $run('contains', 'SPEC'));
    // Another customer's number matches nothing for this customer.
    $this->assertSame([], $run('=', 'NW-200'));
    // LIKE wildcards in the input are literal.
    $this->assertSame([], $run('contains', '%'));

    $this->setCurrentUser($northwind);
    $this->assertSame(['W-200' => 'NW-200'], $run('has'));

    // No permission: no owner, nothing matches, and the field stays empty.
    $this->setCurrentUser($this->createCustomer([]));
    $this->assertSame([], $run('has'));
    $this->assertSame(['W-100' => '', 'W-200' => '', 'W-300' => ''], $run('not'));
  }

  /**
   * Tests that the filter keeps letter case apart when the rules do.
   *
   * SQLite's LIKE and PostgreSQL's ILIKE ignore case, MySQL's binary column
   * does not; the result must be the same on all of them.
   */
  public function testVariationFilterHonorsCase(): void {
    $this->config('commerce_customer_part_number.settings')->set('matching.case_sensitive', TRUE)->save();
    $this->container->get('commerce_customer_part_number.key_rebuilder')->markCurrent();
    $acme = $this->createCustomer(['view own commerce_customer_part_number']);
    $this->createPartNumber($acme, $this->createVariation('W-100'), 'ab-1');
    $this->createPartNumber($acme, $this->createVariation('W-200'), 'AB-2');
    $this->createPartNumber($acme, $this->createVariation('W-300'), 'x_ab%1');
    $this->setCurrentUser($acme);

    $run = function (string $operator, string $value): array {
      $view = Views::getView('test_cpn_variations');
      $view->setDisplay('default');
      $view->setHandlerOption('default', 'filter', 'commerce_customer_part_number_current', 'operator', $operator);
      $view->setHandlerOption('default', 'filter', 'commerce_customer_part_number_current', 'value', $value);
      $view->preview();
      $sku_list = [];
      foreach ($view->result as $row) {
        $this->assertInstanceOf(ProductVariationInterface::class, $row->_entity);
        $sku_list[] = $row->_entity->getSku();
      }
      return $sku_list;
    };
    $this->assertSame(['W-100'], $run('starts', 'ab'));
    $this->assertSame(['W-200'], $run('starts', 'AB'));
    $this->assertSame(['W-100', 'W-300'], $run('contains', 'ab'));
    $this->assertSame(['W-200'], $run('contains', 'B-2'));
    $this->assertSame([], $run('contains', 'b-2'));
    // Wildcards stay literal, and a prefix is only a prefix.
    $this->assertSame(['W-300'], $run('starts', 'x_ab%'));
    $this->assertSame(['W-300'], $run('contains', '_ab%'));
    $this->assertSame([], $run('starts', 'ab%'));
  }

  /**
   * Tests the cacheability the Views handlers declare.
   */
  public function testViewsCacheMetadata(): void {
    $view = Views::getView('test_cpn_variations');
    $view->setDisplay('default');
    $metadata = $view->getDisplay()->calculateCacheMetadata();
    $this->assertContains(CustomerPartNumberAccessControlHandler::OWNER_CONTEXT, $metadata->getCacheContexts());
    $this->assertContains('commerce_customer_part_number_list', $metadata->getCacheTags());

    $view = Views::getView('test_cpn_search');
    $view->setDisplay('page_1');
    $metadata = $view->getDisplay()->calculateCacheMetadata();
    $this->assertContains(CustomerPartNumberAccessControlHandler::OWNER_CONTEXT, $metadata->getCacheContexts());
    $this->assertContains('url.query_args:keys', $metadata->getCacheContexts());
  }

  /**
   * Tests that no table relates into the part number table.
   *
   * The owner filter only applies when part numbers are the base table, so
   * a relationship from another base table would bypass it.
   */
  public function testNoRelationshipsIntoPartNumbers(): void {
    $data = \Drupal::service('views.views_data')->getAll();
    $this->assertArrayHasKey('commerce_customer_part_number', $data);
    foreach ($data as $table => $fields) {
      if ($table === 'commerce_customer_part_number' || !is_array($fields)) {
        continue;
      }
      foreach ($fields as $name => $definition) {
        $base = is_array($definition) ? ($definition['relationship']['base'] ?? NULL) : NULL;
        $this->assertNotSame('commerce_customer_part_number', $base, "$table.$name relates into part numbers.");
      }
    }
    // The forward relationships exist.
    $this->assertSame('users_field_data', $data['commerce_customer_part_number']['owner_user']['relationship']['base']);
    $this->assertArrayHasKey('commerce_customer_part_number_current', $data['commerce_product_variation_field_data']);
  }

  /**
   * Tests that the lookup counts per owner.
   */
  public function testCountIsPerOwner(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($acme, $variation, 'AB-100');
    $this->assertCount(1, CustomerPartNumber::loadMultiple());
    $this->assertSame(1, \Drupal::service('commerce_customer_part_number.lookup')->count($this->ownerOf($acme)));
    $this->assertSame(0, \Drupal::service('commerce_customer_part_number.lookup')->count($this->ownerOf($this->createCustomer())));
  }

}
