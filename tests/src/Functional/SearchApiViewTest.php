<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Composer\Semver\Semver;
use Drupal\Component\Serialization\Yaml;
use Drupal\commerce_customer_part_number\Plugin\views\area\PartNumberMatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the match area on a Search API view with the database backend.
 *
 * The area reads the keywords and looks them up itself, so it works the
 * same on any backend (database, Solr, Elasticsearch, OpenSearch); this
 * runs it on the one every site can install.
 */
#[CoversClass(PartNumberMatch::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class SearchApiViewTest extends CustomerPartNumberBrowserTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'commerce_customer_part_number_search_api_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // The test index needs Search API's database backend. Its releases for
    // Drupal 11 do not allow Drupal 12 in core_version_requirement, so a test
    // site cannot install it there; the backend-agnostic parts of the Search
    // API integration (no datasource, no reverse references) run on Drupal 12
    // in SearchApiIsolationTest, and this page test runs on Drupal 11.
    foreach (['modules/contrib', 'modules'] as $directory) {
      $file = DRUPAL_ROOT . '/' . $directory . '/search_api/modules/search_api_db/search_api_db.info.yml';
      if (!is_file($file)) {
        continue;
      }
      $info = Yaml::decode((string) file_get_contents($file));
      $requirement = (string) ($info['core_version_requirement'] ?? '*');
      if (!Semver::satisfies((string) preg_replace('/-.*$/', '', \Drupal::VERSION), $requirement)) {
        $this->markTestSkipped(sprintf('search_api_db requires Drupal %s and cannot be installed on Drupal %s.', $requirement, \Drupal::VERSION));
      }
      break;
    }
    parent::setUp();
  }

  /**
   * Tests a part number typed into a Search API search.
   */
  public function testSearchApiView(): void {
    $this->createProduct('Concealed hinge', ['H-100']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-100');
    $url = '/test-cpn-search-api';

    // The index holds products, never part numbers.
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load('test_cpn_variations');
    $this->assertSame(['entity:commerce_product_variation'], array_keys($index->getDatasources()));
    $index->indexItems();

    $this->drupalLogin($acme);
    $this->drupalGet($url, ['query' => ['keys' => 'ab-100']]);
    $this->assertSession()->pageTextContains('Your part number AB-100 is Concealed hinge H-100 (SKU H-100).');
    // The backend itself knows nothing of the part number.
    $this->assertSession()->pageTextContains('No products match.');
    // Ordinary searches still reach the backend.
    $this->drupalGet($url, ['query' => ['keys' => 'hinge']]);
    $this->assertSession()->pageTextContains('Concealed hinge H-100');
    $this->assertSession()->pageTextNotContains('Your part number');

    $this->drupalLogin($northwind);
    $this->drupalGet($url, ['query' => ['keys' => 'ab-100']]);
    $this->assertSession()->pageTextNotContains('Your part number');
    $this->assertSession()->pageTextNotContains('AB-100 is');
  }

}
