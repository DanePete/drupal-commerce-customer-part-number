<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\EventSubscriber\SearchApiSubscriber;
use Drupal\commerce_customer_part_number\Hook\SystemHooks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the Search API integration is inert without Search API.
 */
#[CoversClass(SearchApiSubscriber::class)]
#[CoversClass(SystemHooks::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class WithoutSearchApiTest extends CustomerPartNumberKernelTestBase {

  /**
   * Tests the container, the status report and the search area's home.
   */
  public function testWithoutSearchApi(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('search_api'));
    // The subscriber is registered by event name and never loads a Search
    // API class.
    $listeners = $this->container->get('event_dispatcher')->getListeners('search_api.gathering_data_sources');
    $this->assertCount(1, $listeners);
    $requirements = $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'runtime_requirements');
    $this->assertArrayHasKey('commerce_customer_part_number_permissions', $requirements);
    $this->assertArrayNotHasKey('commerce_customer_part_number_search_api', $requirements);
    // The match area works on any view, Search API or not.
    $this->assertArrayHasKey('commerce_customer_part_number_match', $this->container->get('views.views_data')->get('views'));
  }

}
