<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\PartNumberLookup;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests finding part numbers in both directions, always within one owner.
 */
#[CoversClass(PartNumberLookup::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class PartNumberLookupTest extends CustomerPartNumberKernelTestBase {

  /**
   * Tests lookup by part number, ignoring case and spacing.
   */
  public function testFindByPartNumber(): void {
    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($acme, $variation, 'AB-100 Blue');

    foreach (['AB-100 Blue', 'ab-100 blue', "  AB-100\t BLUE ", "AB-100\u{00A0}Blue"] as $typed) {
      $mapping = $lookup->findByPartNumber($this->ownerOf($acme), $typed);
      $this->assertNotNull($mapping, $typed);
      $this->assertSame((int) $variation->id(), $mapping->getVariationId());
    }
    // Punctuation and inner spacing are significant.
    $this->assertNull($lookup->findByPartNumber($this->ownerOf($acme), 'AB100 Blue'));
    $this->assertNull($lookup->findByPartNumber($this->ownerOf($acme), 'AB-100Blue'));
    // Another owner never finds it.
    $this->assertNull($lookup->findByPartNumber($this->ownerOf($northwind), 'AB-100 Blue'));
    $this->assertNull($lookup->findByPartNumber($this->ownerOf($acme), ''));
    $this->assertNull($lookup->findByPartNumber($this->ownerOf($acme), '   '));
  }

  /**
   * Tests lookup by variation, singly and in a batch past one chunk.
   */
  public function testFindByVariations(): void {
    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $variations = [];
    // 503 variations crosses the 500-ID chunk boundary.
    for ($i = 1; $i <= 503; $i++) {
      $variations[$i] = $this->createVariation(sprintf('W-%04d', $i));
    }
    foreach ([1, 250, 500, 501, 503] as $i) {
      $this->createPartNumber($acme, $variations[$i], sprintf('AB-%04d', $i));
    }
    $this->createPartNumber($northwind, $variations[2], 'NW-0002');

    $ids = array_map(static fn ($variation) => (int) $variation->id(), $variations);
    $found = $lookup->findByVariations($this->ownerOf($acme), array_merge($ids, [0, -1, $ids[1]]));
    $expected = [];
    foreach ([1, 250, 500, 501, 503] as $i) {
      $expected[$ids[$i]] = sprintf('AB-%04d', $i);
    }
    $actual = array_map(static fn ($mapping) => $mapping->getPartNumber(), $found);
    ksort($actual);
    ksort($expected);
    $this->assertSame($expected, $actual);

    $this->assertSame('NW-0002', $lookup->findByVariation($this->ownerOf($northwind), $ids[2])?->getPartNumber());
    $this->assertNull($lookup->findByVariation($this->ownerOf($northwind), $ids[1]));
    $this->assertSame([], $lookup->findByVariations($this->ownerOf($acme), []));
  }

  /**
   * Tests autocomplete matching: prefix, order, limit and isolation.
   */
  public function testMatchPrefix(): void {
    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    foreach (['AB-300', 'ab-100', 'AB-200', 'XY-100', 'AB_100'] as $index => $number) {
      $this->createPartNumber($acme, $this->createVariation('A' . $index), $number);
    }
    $this->createPartNumber($northwind, $this->createVariation('N1'), 'AB-150');

    $numbers = static fn (array $mappings): array => array_map(static fn ($mapping) => $mapping->getPartNumber(), $mappings);
    $this->assertSame(['ab-100', 'AB-200', 'AB-300'], $numbers($lookup->matchPrefix($this->ownerOf($acme), 'ab-')));
    $this->assertSame(['ab-100', 'AB-200'], $numbers($lookup->matchPrefix($this->ownerOf($acme), 'AB-', 2)));
    // "_" is literal, not a LIKE wildcard.
    $this->assertSame(['AB_100'], $numbers($lookup->matchPrefix($this->ownerOf($acme), 'AB_')));
    $this->assertSame([], $lookup->matchPrefix($this->ownerOf($acme), ''));
    $this->assertSame([], $lookup->matchPrefix($this->ownerOf($acme), 'AB', 0));
    $this->assertSame(['AB-150'], $numbers($lookup->matchPrefix($this->ownerOf($northwind), 'AB')));
  }

  /**
   * Tests paging through IDs and counting, per owner and overall.
   */
  public function testPagingAndCounting(): void {
    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $acme_ids = [];
    for ($i = 1; $i <= 5; $i++) {
      $acme_ids[] = (int) $this->createPartNumber($acme, $this->createVariation('A' . $i), 'AB-' . $i)->id();
      $this->createPartNumber($northwind, $this->createVariation('N' . $i), 'NW-' . $i);
    }
    $this->assertSame(array_slice($acme_ids, 0, 2), $lookup->getIdsAfter($this->ownerOf($acme), 0, 2));
    $this->assertSame(array_slice($acme_ids, 2, 2), $lookup->getIdsAfter($this->ownerOf($acme), $acme_ids[1], 2));
    $this->assertSame([], $lookup->getIdsAfter($this->ownerOf($acme), $acme_ids[4], 2));
    $this->assertCount(10, $lookup->getIdsAfter(NULL, 0, 50));
    $this->assertSame(5, $lookup->count($this->ownerOf($acme)));
    $this->assertSame(10, $lookup->count(NULL));
  }

}
