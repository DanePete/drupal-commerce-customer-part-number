<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Database\Database;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface;
use Drupal\commerce_customer_part_number\Import\SeenRows;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLazyBuilders;
use Drupal\commerce_customer_part_number\PartNumberLookup;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_product\Entity\ProductVariation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards query counts at realistic scale, and measures the timings.
 *
 * 100 customers with 1,000 part numbers each plus one customer with 50,000
 * (150,000 rows) are written straight to the table. Query counts are
 * asserted, since they are what regresses; timings are recorded, and written
 * to the JSON file named by the CCPN_PERF_REPORT environment variable when
 * it is set, for the best-in-class report.
 */
#[CoversClass(PartNumberLookup::class)]
#[CoversClass(PartNumberLazyBuilders::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class PerformanceTest extends CustomerPartNumberKernelTestBase {

  /**
   * Measurements, written out at the end.
   *
   * @var array<string, mixed>
   */
  protected array $measurements = [];

  /**
   * Inserts part number rows directly, in multi-row statements.
   *
   * @param int $owner_id
   *   The owner (a user ID that need not exist for lookups).
   * @param int $count
   *   How many rows.
   * @param int $first_variation
   *   The variation ID of the first row; each row gets the next.
   */
  protected function seed(int $owner_id, int $count, int $first_variation = 1): void {
    $connection = \Drupal::database();
    $time = \Drupal::time()->getRequestTime();
    for ($offset = 0; $offset < $count; $offset += 1000) {
      $insert = $connection->insert('commerce_customer_part_number')->fields([
        'uuid',
        'owner_type',
        'owner_id',
        'variation',
        'part_number',
        'part_number_normalized',
        'description',
        'created',
        'changed',
      ]);
      for ($i = $offset; $i < min($count, $offset + 1000); $i++) {
        $number = sprintf('C%d-%06d', $owner_id, $i);
        $insert->values([
          \Drupal::service('uuid')->generate(),
          'user',
          $owner_id,
          $first_variation + $i,
          $number,
          $number,
          '',
          $time,
          $time,
        ]);
      }
      $insert->execute();
    }
  }

  /**
   * Counts the queries a callable runs.
   *
   * @param callable $callable
   *   The code to measure.
   *
   * @return array{queries: int, part_number_queries: int, ms: float}
   *   All queries, those on the part number table, and the wall time.
   */
  protected function measure(callable $callable): array {
    \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number')->resetCache();
    $key = 'ccpn_' . $this->randomMachineName();
    Database::startLog($key);
    $start = hrtime(TRUE);
    $callable();
    $ms = (hrtime(TRUE) - $start) / 1e6;
    $log = Database::getLog($key);
    $part_number_queries = array_filter($log, static fn (array $query): bool => str_contains($query['query'], 'commerce_customer_part_number'));
    return ['queries' => count($log), 'part_number_queries' => count($part_number_queries), 'ms' => round($ms, 3)];
  }

  /**
   * Tests lookups, prefix search and batch lookups against 150,000 rows.
   */
  public function testLookupAtScale(): void {
    $start = hrtime(TRUE);
    for ($owner = 1000; $owner < 1100; $owner++) {
      $this->seed($owner, 1000);
    }
    $this->seed(5000, 50000);
    $this->measurements['seed_rows'] = 150000;
    $this->measurements['seed_seconds'] = round((hrtime(TRUE) - $start) / 1e9, 2);
    $this->measurements['database'] = \Drupal::database()->driver();

    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $big = new PartNumberOwner('user', 5000);

    // One lookup: an entity query and a load.
    $result = $this->measure(fn () => $this->assertNotNull($lookup->findByPartNumber($big, 'c5000-049999')));
    $this->assertSame(2, $result['queries']);
    $this->measurements['find_by_part_number'] = $result;

    // A miss is one query.
    $result = $this->measure(fn () => $this->assertNull($lookup->findByPartNumber($big, 'NOPE')));
    $this->assertSame(1, $result['queries']);

    // 200 lookups, averaged.
    $start = hrtime(TRUE);
    for ($i = 0; $i < 200; $i++) {
      $lookup->findByPartNumber($big, sprintf('C5000-%06d', ($i * 241) % 50000));
    }
    $this->measurements['find_by_part_number_avg_ms'] = round((hrtime(TRUE) - $start) / 1e6 / 200, 3);

    // A 100-line cart: one query and one load, whatever the row count.
    $ids = range(1, 100);
    $result = $this->measure(fn () => $this->assertCount(100, $lookup->findByVariations($big, $ids)));
    $this->assertSame(2, $result['queries']);
    $this->measurements['find_by_variations_100'] = $result;

    // 1,200 variations: chunked into three IN () lists.
    $result = $this->measure(fn () => $this->assertCount(1200, $lookup->findByVariations($big, range(1, 1200))));
    $this->assertSame(6, $result['queries']);
    $this->measurements['find_by_variations_1200'] = $result;

    // Autocomplete over the 50,000-row customer.
    $result = $this->measure(fn () => $this->assertCount(10, $lookup->matchPrefix($big, 'c5000-04', 10)));
    $this->assertSame(2, $result['queries']);
    $this->measurements['match_prefix_50k_owner'] = $result;
    $result = $this->measure(fn () => $this->assertCount(10, $lookup->matchPrefix(new PartNumberOwner('user', 1050), 'C1050-0', 10)));
    $this->measurements['match_prefix_1k_owner'] = $result;

    $result = $this->measure(fn () => $this->assertSame(50000, $lookup->count($big)));
    $this->assertSame(1, $result['queries']);
    $this->measurements['count_50k_owner'] = $result;
  }

  /**
   * Measures rebuilding 50,000 keys after the matching rules change.
   */
  public function testKeyRebuildAtScale(): void {
    $this->seed(7000, 50000);
    $this->container->get(KeyRebuilderInterface::class)->markCurrent();
    // Every seeded number has a hyphen, so every key changes.
    $this->config('commerce_customer_part_number.settings')->set('matching.ignored_characters', '-')->save();
    $rebuilder = $this->container->get(KeyRebuilderInterface::class);
    $start = hrtime(TRUE);
    $steps = 1;
    while (!$rebuilder->rebuildStep()) {
      $steps++;
    }
    $seconds = (hrtime(TRUE) - $start) / 1e9;
    // 100 full steps of 500 rows, as the batch and cron take them, and one
    // that finds nothing left and finishes.
    $this->assertSame(101, $steps);
    $this->assertSame([], $rebuilder->getConflicts());
    $this->assertSame('C7000-000123', $this->container->get(PartNumberLookupInterface::class)->findByPartNumber(new PartNumberOwner('user', 7000), 'C7000000123')?->getPartNumber());
    $this->measurements['key_rebuild_rows'] = 50000;
    $this->measurements['key_rebuild_rows_per_second'] = (int) round(50000 / $seconds);
  }

  /**
   * Tests the product page placeholder's cost.
   */
  public function testProductPagePlaceholder(): void {
    $customer = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($customer, $variation, 'AB-100');
    $this->seed(1000, 5000, 100);
    $this->setCurrentUser($customer);
    $builder = $this->container->get('commerce_customer_part_number.lazy_builders');
    \Drupal::service('commerce_customer_part_number.owner_resolver')->reset();
    // Warm the config and the resolver, as a page request would have.
    $builder->variationPartNumber((int) $variation->id());

    $result = $this->measure(function () use ($builder, $variation): void {
      $build = $builder->variationPartNumber((int) $variation->id());
      $this->assertSame('AB-100', $build['#part_number']);
    });
    $this->assertSame(2, $result['queries']);
    $this->measurements['product_page_placeholder'] = $result;

    // Through the renderer, as on a page: the second render is a cache hit
    // and touches no part number table.
    $renderer = $this->container->get('renderer');
    $element = fn (): array => [
      '#lazy_builder' => ['commerce_customer_part_number.lazy_builders:variationPartNumber', [(int) $variation->id()]],
      '#cache' => ['keys' => ['commerce_customer_part_number', 'variation', (string) $variation->id()]],
    ];
    $first = $element();
    $this->assertStringContainsString('AB-100', (string) $renderer->renderInIsolation($first));
    $key = 'ccpn_render';
    Database::startLog($key);
    $second = $element();
    $this->assertStringContainsString('AB-100', (string) $renderer->renderInIsolation($second));
    $queries = array_filter(Database::getLog($key), static fn (array $query): bool => str_contains($query['query'], 'commerce_customer_part_number'));
    $this->assertSame([], array_values($queries));
    $this->measurements['product_page_placeholder_cached_part_number_queries'] = count($queries);

    // Anonymous visitors cost nothing.
    $this->setCurrentUser(new AnonymousUserSession());
    \Drupal::service('commerce_customer_part_number.owner_resolver')->reset();
    $result = $this->measure(fn () => $this->assertArrayNotHasKey('#theme', $builder->variationPartNumber((int) $variation->id())));
    $this->assertSame(0, $result['part_number_queries']);
    $this->measurements['product_page_placeholder_anonymous'] = $result;
  }

  /**
   * Tests import throughput and that memory stays flat.
   */
  public function testImportThroughput(): void {
    $customer = $this->createCustomer();
    $rows = ["part_number,sku,description"];
    for ($i = 0; $i < 2000; $i++) {
      ProductVariation::create([
        'type' => 'default',
        'sku' => sprintf('SKU-%05d', $i),
        'title' => 'Variation ' . $i,
        'price' => ['number' => '1.00', 'currency_code' => 'USD'],
      ])->save();
      $rows[] = sprintf('PN-%05d,SKU-%05d,Item %d', $i, $i, $i);
    }
    $path = \Drupal::service('file_system')->getTempDirectory() . '/perf.csv';
    file_put_contents($path, implode("\r\n", $rows) . "\r\n");
    $importer = $this->container->get(PartNumberImporterInterface::class);
    $options = new ImportOptions(owner: $this->ownerOf($customer));

    $state = $importer->start($path, $options);
    $memory = [];
    $state_sizes = [];
    $start = hrtime(TRUE);
    while (!$state['finished']) {
      $state = $importer->processChunk($path, $options, $state, 100);
      $state_sizes[] = strlen(serialize($state));
      \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number')->resetCache();
      \Drupal::entityTypeManager()->getStorage('commerce_product_variation')->resetCache();
      $memory[] = memory_get_usage();
    }
    $seconds = (hrtime(TRUE) - $start) / 1e9;
    $this->assertSame(2000, $state['counts']['created']);
    $this->measurements['import_rows'] = 2000;
    $this->measurements['import_rows_per_second'] = (int) round(2000 / $seconds);
    // Batch API writes the state to the database on every request, so it must
    // not grow with the file: duplicate detection lives in a table. With the
    // hashes carried in the state it reached 140 KB at this size, and about
    // 6.4 MB at the default row limit.
    $this->measurements['import_state_bytes'] = max($state_sizes);
    $this->assertLessThan(5000, max($state_sizes));
    $this->assertLessThan(500, max($state_sizes) - min($state_sizes), 'The state does not grow as the import goes on.');
    // Nothing is left behind once the import has finished.
    $this->assertSame(0, (int) \Drupal::database()->select(SeenRows::TABLE)->countQuery()->execute()->fetchField());
    // Memory between the second and the last chunk grows by less than 4 MB.
    $growth = end($memory) - $memory[1];
    $this->measurements['import_memory_growth_bytes'] = $growth;
    $this->assertLessThan(4 * 1024 * 1024, $growth);

    // Re-importing the same file: every row unchanged.
    $start = hrtime(TRUE);
    $state = $importer->importFile($path, $options);
    $this->assertSame(2000, $state['counts']['unchanged']);
    $this->measurements['reimport_rows_per_second'] = (int) round(2000 / ((hrtime(TRUE) - $start) / 1e9));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $report = getenv('CCPN_PERF_REPORT');
    if ($report && $this->measurements) {
      $existing = is_file($report) ? json_decode((string) file_get_contents($report), TRUE) : [];
      $existing[$this->name()] = $this->measurements;
      file_put_contents($report, json_encode($existing, JSON_PRETTY_PRINT));
    }
    parent::tearDown();
  }

}
