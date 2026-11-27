<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\commerce_customer_part_number\EventSubscriber\SearchApiSubscriber;
use Drupal\commerce_customer_part_number\SearchApi\ReverseEntityReferencesWithoutPartNumbers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that part numbers can never be put in a shared Search API index.
 */
#[CoversClass(SearchApiSubscriber::class)]
#[CoversClass(ReverseEntityReferencesWithoutPartNumbers::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class SearchApiIsolationTest extends CustomerPartNumberKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'search_api',
  ];

  /**
   * Tests the datasource and the reverse references processor.
   */
  public function testPartNumbersCannotBeIndexed(): void {
    $datasources = $this->container->get('plugin.manager.search_api.datasource')->getDefinitions();
    $this->assertArrayHasKey('entity:commerce_product_variation', $datasources);
    $this->assertArrayNotHasKey('entity:commerce_customer_part_number', $datasources);

    $manager = $this->container->get('plugin.manager.search_api.processor');
    $this->assertSame(ReverseEntityReferencesWithoutPartNumbers::class, $manager->getDefinition('reverse_entity_references')['class']);
    $processor = $manager->createInstance('reverse_entity_references');
    assert($processor instanceof ReverseEntityReferencesWithoutPartNumbers);
    $references = $processor->getEntityReferences();
    // Other reverse references remain available.
    $this->assertArrayHasKey('commerce_product_variation__product_id', $references['commerce_product']);
    foreach ($references as $target => $list) {
      foreach ($list as $info) {
        $this->assertNotSame('commerce_customer_part_number', $info['entity_type'], "A reverse reference to $target exposes part numbers.");
      }
    }

    $requirements = $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'runtime_requirements');
    $this->assertSame(RequirementSeverity::OK, $requirements['commerce_customer_part_number_search_api']['severity']);
  }

}
