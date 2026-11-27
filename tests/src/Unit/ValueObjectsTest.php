<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Unit;

use Drupal\Core\Entity\EntityInterface;
use Drupal\commerce_customer_part_number\Export\ExportOptions;
use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the owner and the import and export option objects.
 */
#[CoversClass(PartNumberOwner::class)]
#[CoversClass(ImportOptions::class)]
#[CoversClass(ExportOptions::class)]
#[Group('commerce_customer_part_number')]
class ValueObjectsTest extends UnitTestCase {

  /**
   * Tests owner keys, equality and validation.
   */
  public function testOwner(): void {
    $owner = new PartNumberOwner('user', 42);
    $this->assertSame('user:42', $owner->key());
    $this->assertTrue($owner->equals(new PartNumberOwner('user', 42)));
    $this->assertFalse($owner->equals(new PartNumberOwner('user', 43)));
    $this->assertFalse($owner->equals(new PartNumberOwner('organization', 42)));
    $this->assertFalse($owner->equals(NULL));

    $entity = $this->createStub(EntityInterface::class);
    $entity->method('id')->willReturn('7');
    $entity->method('getEntityTypeId')->willReturn('organization');
    $this->assertSame('organization:7', PartNumberOwner::fromEntity($entity)->key());
  }

  /**
   * Tests that owners with string IDs are refused.
   */
  public function testOwnerRefusesStringIds(): void {
    $entity = $this->createStub(EntityInterface::class);
    $entity->method('id')->willReturn('acme');
    $entity->method('getEntityTypeId')->willReturn('organization');
    $this->expectException(\InvalidArgumentException::class);
    PartNumberOwner::fromEntity($entity);
  }

  /**
   * Tests invalid owners.
   */
  public function testInvalidOwners(): void {
    foreach ([['', 1], ['user', 0], ['user', -5], [str_repeat('a', 33), 1]] as [$type, $id]) {
      try {
        new PartNumberOwner($type, $id);
        $this->fail("Accepted $type:$id");
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * Tests that options survive the batch round trip and refuse nonsense.
   */
  public function testOptionsRoundTrip(): void {
    $owner = new PartNumberOwner('user', 5);
    $import = new ImportOptions(ImportOptions::MODE_CREATE, TRUE, "\t", $owner, 'mail', 5, 'Windows-1252');
    $copy = ImportOptions::fromArray($import->toArray());
    $this->assertEquals($import, $copy);
    $this->assertTrue($copy->isSelfService());
    $this->assertFalse((new ImportOptions())->isSelfService());

    $export = new ExportOptions($owner, FALSE, 'name', ';');
    $this->assertEquals($export, ExportOptions::fromArray($export->toArray()));
    $this->assertEquals(new ExportOptions(), ExportOptions::fromArray((new ExportOptions())->toArray()));

    $bad = [
      fn () => new ImportOptions('merge'),
      fn () => new ImportOptions(delimiter: 'x'),
      fn () => new ImportOptions(encoding: 'no-such-encoding'),
      fn () => new ImportOptions(encoding: 'BASE64'),
      fn () => new ImportOptions(customerIdentifier: 'phone'),
      // A self-service import must name its owner.
      fn () => new ImportOptions(accountId: 5),
      fn () => new ExportOptions(customerIdentifier: 'phone'),
      fn () => new ExportOptions(delimiter: ''),
    ];
    foreach ($bad as $index => $build) {
      try {
        $build();
        $this->fail("Case $index was accepted.");
      }
      catch (\InvalidArgumentException) {
        $this->addToAssertionCount(1);
      }
    }
  }

}
