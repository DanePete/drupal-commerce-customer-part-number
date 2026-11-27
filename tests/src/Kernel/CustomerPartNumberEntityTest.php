<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\commerce_customer_part_number\CustomerPartNumberStorageSchema;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number\Plugin\Validation\Constraint\CustomerPartNumberUniqueConstraintValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests storage, normalization and one-to-one uniqueness per owner.
 *
 * Made-up test data words, for the spell checker:
 * cspell:ignore Деталь ДЕТАЛЬ قطعة قطعه
 * (that line lists them).
 */
#[CoversClass(CustomerPartNumber::class)]
#[CoversClass(CustomerPartNumberStorageSchema::class)]
#[CoversClass(CustomerPartNumberUniqueConstraintValidator::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class CustomerPartNumberEntityTest extends CustomerPartNumberKernelTestBase {

  /**
   * Tests that the display spelling is tidied and the key normalized.
   */
  public function testNormalization(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $mapping = $this->createPartNumber($acme, $variation, "  ab-100\u{00A0}\t x  ", '  Blue widget ');

    $mapping = CustomerPartNumber::load($mapping->id());
    $this->assertSame('ab-100 x', $mapping->getPartNumber());
    $this->assertSame('AB-100 X', $mapping->getNormalizedPartNumber());
    $this->assertSame('Blue widget', $mapping->getDescription());
    $this->assertSame((int) $variation->id(), $mapping->getVariationId());
    $this->assertTrue($mapping->getPartNumberOwner()->equals(new PartNumberOwner('user', (int) $acme->id())));
    $this->assertSame('ab-100 x', $mapping->label());
  }

  /**
   * Tests that a part number is unique per owner, ignoring case and spacing.
   */
  public function testUniquePerOwner(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $first = $this->createVariation('W-100');
    $second = $this->createVariation('W-200');
    $this->createPartNumber($acme, $first, 'AB-100');

    // The same owner cannot reuse the number for another product.
    $duplicate = CustomerPartNumber::create(['part_number' => ' ab-100 ', 'variation' => $second->id()]);
    $duplicate->setPartNumberOwner($this->ownerOf($acme));
    $violations = $duplicate->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('part_number', $violations->get(0)->getPropertyPath());
    $this->assertSame('The part number <em class="placeholder">ab-100</em> is already assigned to <em class="placeholder">W-100 (Widget W-100)</em>.', (string) $violations->get(0)->getMessage());

    // Another owner can use the very same number for any product.
    $this->createPartNumber($northwind, $second, 'AB-100');
    $this->assertCount(2, CustomerPartNumber::loadMultiple());
  }

  /**
   * Tests that a variation has at most one part number per owner.
   */
  public function testOneNumberPerVariation(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($acme, $variation, 'AB-100');

    $second = CustomerPartNumber::create(['part_number' => 'AB-999', 'variation' => $variation->id()]);
    $second->setPartNumberOwner($this->ownerOf($acme));
    $violations = $second->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('variation', $violations->get(0)->getPropertyPath());
    $this->assertStringContainsString('already has the part number', (string) $violations->get(0)->getMessage());

    // Editing the existing mapping is not a conflict with itself.
    $existing = CustomerPartNumber::load(1);
    $existing->setDescription('Renamed');
    $this->assertCount(0, $existing->validate());
  }

  /**
   * Tests that the database keys hold even when validation is skipped.
   *
   * Two imports racing each other both pass validation; the unique keys are
   * what keeps the data one-to-one.
   */
  public function testDatabaseUniqueKeys(): void {
    $acme = $this->createCustomer();
    $first = $this->createVariation('W-100');
    $second = $this->createVariation('W-200');
    $this->createPartNumber($acme, $first, 'AB-100');

    $race = CustomerPartNumber::create(['part_number' => 'ab-100', 'variation' => $second->id()]);
    $race->setPartNumberOwner($this->ownerOf($acme));
    $this->expectException(EntityStorageException::class);
    $race->save();
  }

  /**
   * Tests the database key for one part number per variation and owner.
   */
  public function testDatabaseVariationKey(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($acme, $variation, 'AB-100');

    $race = CustomerPartNumber::create(['part_number' => 'AB-200', 'variation' => $variation->id()]);
    $race->setPartNumberOwner($this->ownerOf($acme));
    $this->expectException(EntityStorageException::class);
    $race->save();
  }

  /**
   * Tests part numbers written in any script.
   *
   * Invisible marks that copying adds (zero-width space, right-to-left
   * mark, soft hyphen) are removed; joiners that Persian and emoji need are
   * kept.
   */
  public function testAnyScript(): void {
    $acme = $this->createCustomer();
    $values = [
      'W-100' => ['قطعة-١٢', 'قطعة-١٢'],
      'W-200' => ["قطعه\u{200C}ها-7", "قطعه\u{200C}ها-7"],
      'W-300' => ['部品-ＡＢ１２', '部品-ＡＢ１２'],
      'W-400' => ["\u{200F}AB\u{200B}-12\u{00AD}\u{2069}", 'AB-12'],
      'W-500' => ['Деталь 5 🔧', 'Деталь 5 🔧'],
      'W-600' => ["👩\u{200D}🔧-9", "👩\u{200D}🔧-9"],
    ];
    foreach ($values as $sku => [$typed, $stored]) {
      $this->assertSame($stored, $this->createPartNumber($acme, $this->createVariation($sku), $typed)->getPartNumber(), $sku);
    }
    $lookup = $this->container->get(PartNumberLookupInterface::class);
    $owner = $this->ownerOf($acme);
    $this->assertSame('W-100', $lookup->findByPartNumber($owner, ' قطعة-١٢ ')?->getVariation()?->getSku());
    // Full-width and half-width forms match by default.
    $this->assertSame('W-300', $lookup->findByPartNumber($owner, '部品-ab12')?->getVariation()?->getSku());
    $this->assertSame('W-400', $lookup->findByPartNumber($owner, 'ab-12')?->getVariation()?->getSku());
    $this->assertSame('W-500', $lookup->findByPartNumber($owner, 'ДЕТАЛЬ 5 🔧')?->getVariation()?->getSku());
  }

  /**
   * Tests malformed part numbers and owners.
   */
  public function testInvalidValues(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $cases = [
      'control character' => ["AB\u{0007}100", 'part_number'],
      'escape character' => ["AB\u{001B}100", 'part_number'],
      'too long' => [str_repeat('A', 129), 'part_number'],
      // 128 characters, but 256 once upper-cased ("ß" becomes "SS").
      'too long once normalized' => [str_repeat('ß', 128), 'part_number'],
      'empty' => ['', 'part_number'],
    ];
    foreach ($cases as $label => [$value, $path]) {
      $mapping = CustomerPartNumber::create(['part_number' => $value, 'variation' => $variation->id()]);
      $mapping->setPartNumberOwner($this->ownerOf($acme));
      $paths = [];
      foreach ($mapping->validate() as $violation) {
        // Property constraints report "part_number.0.value".
        $paths[] = explode('.', $violation->getPropertyPath())[0];
      }
      $this->assertContains($path, $paths, $label);
    }

    // A customer that does not exist.
    $ghost = CustomerPartNumber::create(['part_number' => 'AB-1', 'variation' => $variation->id()]);
    $ghost->setPartNumberOwner(new PartNumberOwner('user', 9999));
    $violations = $ghost->validate();
    $this->assertCount(1, $violations);
    $this->assertSame('owner_id', $violations->get(0)->getPropertyPath());

    // An owner entity type that does not exist.
    $ghost->setPartNumberOwner(new PartNumberOwner('no_such_type', 1));
    $this->assertSame('owner_id', $ghost->validate()->get(0)->getPropertyPath());

    // A variation that does not exist.
    $missing = CustomerPartNumber::create(['part_number' => 'AB-2', 'variation' => 9999]);
    $missing->setPartNumberOwner($this->ownerOf($acme));
    $paths = [];
    foreach ($missing->validate() as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    $this->assertContains('variation.0.target_id', $paths);
  }

  /**
   * Tests that saves invalidate only the affected owners' cache tags.
   */
  public function testOwnerCacheTags(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $acme_tag = CustomerPartNumber::ownerCacheTag($this->ownerOf($acme));
    $northwind_tag = CustomerPartNumber::ownerCacheTag($this->ownerOf($northwind));
    $this->assertSame('commerce_customer_part_number_list:user:' . $acme->id(), $acme_tag);

    $cache = \Drupal::cache();
    $cache->set('acme', 'x', Cache::PERMANENT, [$acme_tag]);
    $cache->set('northwind', 'x', Cache::PERMANENT, [$northwind_tag]);
    $mapping = $this->createPartNumber($acme, $variation, 'AB-100');
    $this->assertFalse($cache->get('acme'), 'Creating a part number invalidates its owner.');
    $this->assertNotFalse($cache->get('northwind'), 'Other owners are untouched.');

    // Moving a part number to another customer invalidates both.
    $cache->set('acme', 'x', Cache::PERMANENT, [$acme_tag]);
    $mapping->setPartNumberOwner($this->ownerOf($northwind))->save();
    $this->assertFalse($cache->get('acme'));
    $this->assertFalse($cache->get('northwind'));

    // Deleting invalidates the owner.
    $cache->set('northwind', 'x', Cache::PERMANENT, [$northwind_tag]);
    $mapping->delete();
    $this->assertFalse($cache->get('northwind'));
  }

  /**
   * Tests the entity type flags that keep part numbers out of web APIs.
   */
  public function testEntityTypeIsInternal(): void {
    $entity_type = \Drupal::entityTypeManager()->getDefinition('commerce_customer_part_number');
    $this->assertTrue($entity_type->isInternal());
    $this->assertTrue($entity_type->hasHandlerClass('query_access'));
    $this->assertNull($entity_type->get('field_ui_base_route'));
  }

}
