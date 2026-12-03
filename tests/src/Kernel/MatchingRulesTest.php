<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\KeyRebuilder;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number\PartNumberNormalizer;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests configurable matching rules and the rebuild of stored keys.
 */
#[CoversClass(KeyRebuilder::class)]
#[CoversClass(PartNumberNormalizer::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class MatchingRulesTest extends CustomerPartNumberKernelTestBase {

  /**
   * The key rebuilder.
   */
  protected KeyRebuilderInterface $rebuilder;

  /**
   * The lookup.
   */
  protected PartNumberLookupInterface $lookup;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->rebuilder = $this->container->get(KeyRebuilderInterface::class);
    $this->lookup = $this->container->get(PartNumberLookupInterface::class);
    foreach (['W-100', 'W-200', 'W-300', 'W-400'] as $sku) {
      $this->createVariation($sku);
    }
  }

  /**
   * Changes a matching rule.
   *
   * @param string $rule
   *   The rule.
   * @param mixed $value
   *   Its value.
   */
  protected function setRule(string $rule, mixed $value): void {
    $this->config('commerce_customer_part_number.settings')->set('matching.' . $rule, $value)->save();
  }

  /**
   * Finds the SKU behind a customer's part number.
   *
   * @param \Drupal\user\UserInterface $customer
   *   The customer.
   * @param string $part_number
   *   The typed part number.
   *
   * @return string|null
   *   The SKU, or NULL.
   */
  protected function sku(UserInterface $customer, string $part_number): ?string {
    return $this->lookup->findByPartNumber($this->ownerOf($customer), $part_number)?->getVariation()?->getSku();
  }

  /**
   * Tests that the default rules keep look-alike numbers apart.
   *
   * Unicode compatibility folding (NFKC) would merge "AB²" with "AB2" and
   * "Ⅷ" with "VIII", numbers a buyer may mean as different, so it is a
   * deliberate choice, off by default; full-width forms still match.
   */
  public function testUnicodeVariantsAreKeptApartByDefault(): void {
    $acme = $this->createCustomer();
    $settings = $this->config('commerce_customer_part_number.settings');
    $this->assertFalse($settings->get('matching.unicode_nfkc'));
    $this->createPartNumber($acme, $this->variationBySku('W-100'), 'AB2');
    // No duplicate error: these are different part numbers by default.
    $this->createPartNumber($acme, $this->variationBySku('W-200'), 'AB²');
    $this->createPartNumber($acme, $this->variationBySku('W-300'), 'Ⅷ-1');
    $this->createPartNumber($acme, $this->variationBySku('W-400'), 'ＡＢ-9');
    $this->assertSame('W-100', $this->sku($acme, 'ab2'));
    $this->assertSame('W-200', $this->sku($acme, 'ab²'));
    $this->assertNull($this->sku($acme, 'VIII-1'));
    $this->assertSame('W-400', $this->sku($acme, 'AB-9'));

    // Switched on, they are one part, and the status report says nothing
    // while intl is there.
    $this->setRule('unicode_nfkc', TRUE);
    $this->assertFalse($this->rebuilder->isCurrent());
    $steps = 1;
    while (!$this->rebuilder->rebuildStep()) {
      $this->assertLessThan(10, ++$steps);
    }
    $this->assertSame('W-300', $this->sku($acme, 'viii-1'));
    $this->assertCount(1, $this->rebuilder->getConflicts());
  }

  /**
   * Tests ignoring punctuation, with a conflict and its resolution.
   */
  public function testIgnoredCharacters(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $dashed = $this->createPartNumber($acme, $this->variationBySku('W-100'), 'AB-12');
    $plain = $this->createPartNumber($acme, $this->variationBySku('W-200'), 'AB12');
    $this->createPartNumber($acme, $this->variationBySku('W-300'), 'cd.5');
    $this->createPartNumber($northwind, $this->variationBySku('W-100'), 'AB12');
    $this->assertTrue($this->rebuilder->isCurrent());
    $this->assertNull($this->sku($acme, 'CD5'));

    $this->setRule('ignored_characters', '-.');
    $this->assertFalse($this->rebuilder->isCurrent());
    $requirements = $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'runtime_requirements');
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_customer_part_number_keys']['severity']);
    $this->assertSame(['done' => 0, 'total' => 4], $this->rebuilder->getProgress());

    // Small steps, as cron or a batch take them.
    $steps = 1;
    while (!$this->rebuilder->rebuildStep(2)) {
      $steps++;
      $this->assertLessThan(10, $steps);
    }
    $this->assertGreaterThan(1, $steps);
    $this->assertTrue($this->rebuilder->isCurrent());
    $this->assertSame(['done' => 4, 'total' => 4], $this->rebuilder->getProgress());
    $this->assertSame('W-300', $this->sku($acme, 'CD5'));
    $this->assertSame('W-300', $this->sku($acme, 'cd-5'));
    $this->assertSame('W-100', $this->sku($northwind, 'AB-12'));

    // "AB-12" now matches Acme's "AB12": the first keeps its old key.
    $this->assertSame([(int) $dashed->id()], $this->rebuilder->getConflicts());
    // W-100's page still shows "AB-12"; ordering it must not buy W-200, so
    // neither spelling resolves until the conflict is settled.
    $this->assertNull($this->sku($acme, 'AB-12'));
    $this->assertNull($this->sku($acme, 'AB12'));
    $requirements = $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'runtime_requirements');
    $this->assertArrayNotHasKey('commerce_customer_part_number_keys', $requirements);
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_customer_part_number_key_conflicts']['severity']);
    $this->assertStringContainsString('/admin/commerce/customer-part-numbers/' . $dashed->id() . '/edit', (string) $requirements['commerce_customer_part_number_key_conflicts']['description']);

    // A new part number that matches an existing one is refused.
    $w400 = $this->variationBySku('W-400')->id();
    $duplicate = CustomerPartNumber::create(['part_number' => 'C.D-5', 'variation' => $w400]);
    $duplicate->setPartNumberOwner($this->ownerOf($acme));
    $this->assertSame('part_number', $duplicate->validate()->get(0)->getPropertyPath());
    // So is one with nothing left to compare.
    $empty = CustomerPartNumber::create(['part_number' => '-.-', 'variation' => $w400]);
    $empty->setPartNumberOwner($this->ownerOf($acme));
    $violations = $empty->validate();
    $this->assertCount(1, $violations);
    $this->assertStringContainsString('consists only of characters that are ignored', (string) $violations->get(0)->getMessage());

    // Deleting one of the pair and saving the other resolves the conflict.
    $plain->delete();
    $dashed = CustomerPartNumber::load($dashed->id());
    $dashed->save();
    $this->assertSame([], $this->rebuilder->getConflicts());
    $this->assertSame('W-100', $this->sku($acme, 'AB12'));
    $this->assertSame('AB-12', $dashed->getPartNumber(), 'The customer still sees their own spelling.');
  }

  /**
   * Tests case sensitivity both ways.
   */
  public function testCaseSensitivity(): void {
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, $this->variationBySku('W-100'), 'ab-1');
    $this->setRule('case_sensitive', TRUE);
    $this->assertTrue($this->rebuilder->rebuildStep());
    $this->assertNull($this->sku($acme, 'AB-1'));
    $this->assertSame('W-100', $this->sku($acme, 'ab-1'));
    // Now a second number differing only in case is a different number.
    $this->createPartNumber($acme, $this->variationBySku('W-200'), 'AB-1');
    $this->assertSame('W-200', $this->sku($acme, 'AB-1'));

    // Back to ignoring case: the two collide.
    $this->setRule('case_sensitive', FALSE);
    $this->assertTrue($this->rebuilder->rebuildStep());
    $this->assertCount(1, $this->rebuilder->getConflicts());
  }

  /**
   * Tests that two numbers merged by new rules order neither product.
   *
   * The row that lost the collision keeps its old key, and its product page
   * still shows its own spelling. Looking that spelling up under the new
   * rules finds the other row, so pasting the number the page shows would
   * order a different product. Until staff resolve the conflict, neither
   * spelling resolves.
   */
  public function testConflictingNumbersResolveToNothing(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->setRule('case_sensitive', TRUE);
    $this->rebuilder->markCurrent();
    $lower = $this->createPartNumber($acme, $this->variationBySku('W-100'), 'ab-1');
    $this->createPartNumber($acme, $this->variationBySku('W-200'), 'AB-1');
    $this->createPartNumber($acme, $this->variationBySku('W-300'), 'CD-1');
    $this->createPartNumber($northwind, $this->variationBySku('W-100'), 'ab-1');

    $this->setRule('case_sensitive', FALSE);
    $this->assertTrue($this->rebuilder->rebuildStep());
    $this->assertSame([(int) $lower->id()], $this->rebuilder->getConflicts());
    $this->assertNull($this->sku($acme, 'ab-1'));
    $this->assertNull($this->sku($acme, 'AB-1'));
    // Other numbers of the same customer, and other customers, are fine.
    $this->assertSame('W-300', $this->sku($acme, 'cd-1'));
    $this->assertSame('W-100', $this->sku($northwind, 'AB-1'));
    // Autocomplete offers neither of the two, since neither can be ordered.
    $suggest = fn (UserInterface $customer, string $prefix): array => array_map(
      static fn ($mapping): string => $mapping->getPartNumber(),
      $this->lookup->matchPrefix($this->ownerOf($customer), $prefix),
    );
    $this->assertSame([], $suggest($acme, 'ab'));
    $this->assertSame(['CD-1'], $suggest($acme, 'c'));
    $this->assertSame(['ab-1'], $suggest($northwind, 'AB'));

    // Renaming one of the two settles it.
    $lower->setPartNumber('ab-1-old')->save();
    $this->assertSame('W-200', $this->sku($acme, 'ab-1'));
    $this->assertSame('W-100', $this->sku($acme, 'AB-1-OLD'));
    $this->assertSame(['AB-1', 'ab-1-old'], $suggest($acme, 'ab'));
  }

  /**
   * Tests a key that outgrows its column under new rules.
   *
   * Upper-casing can lengthen a number ("ß" becomes "SS"). The edit form
   * refuses such a key; a rebuild must not write it either, or MySQL and
   * PostgreSQL stop every rebuild (and cron) at that row.
   */
  public function testRebuildSkipsKeyTooLongForColumn(): void {
    $acme = $this->createCustomer();
    $this->setRule('case_sensitive', TRUE);
    $this->rebuilder->markCurrent();
    $long = $this->createPartNumber($acme, $this->variationBySku('W-100'), str_repeat('ß', 128));
    $this->createPartNumber($acme, $this->variationBySku('W-200'), 'AB-1');
    $this->assertSame(128, mb_strlen($long->getNormalizedPartNumber()));

    $this->setRule('case_sensitive', FALSE);
    $this->assertTrue($this->rebuilder->rebuildStep());
    $this->assertTrue($this->rebuilder->isCurrent());
    $this->assertSame([(int) $long->id()], $this->rebuilder->getConflicts());
    $stored = $this->container->get('database')->select('commerce_customer_part_number', 'cpn')
      ->fields('cpn', ['part_number_normalized'])
      ->condition('id', $long->id())
      ->execute()
      ->fetchField();
    $this->assertSame(str_repeat('ß', 128), $stored, 'The old key is kept.');
    $this->assertSame('W-200', $this->sku($acme, 'ab-1'));
  }

  /**
   * Tests that cron finishes a rebuild left by a config change.
   */
  public function testCron(): void {
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, $this->variationBySku('W-100'), 'AB 12');
    // As a config import would: the form's batch never runs.
    $this->setRule('ignore_spaces', TRUE);
    $this->assertNull($this->sku($acme, 'AB12'));
    $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'cron');
    $this->assertTrue($this->rebuilder->isCurrent());
    $this->assertSame('W-100', $this->sku($acme, 'AB12'));
  }

  /**
   * Tests that a rebuild starts over when the rules change again mid-way.
   */
  public function testRulesChangeMidway(): void {
    $acme = $this->createCustomer();
    foreach (['W-100' => 'A-1', 'W-200' => 'A-2', 'W-300' => 'A-3'] as $sku => $number) {
      $this->createPartNumber($acme, $this->variationBySku($sku), $number);
    }
    $this->setRule('ignored_characters', '-');
    $this->assertFalse($this->rebuilder->rebuildStep(1));
    $this->assertSame(1, $this->rebuilder->getProgress()['done']);
    $this->setRule('ignored_characters', '');
    $this->setRule('case_sensitive', TRUE);
    $this->assertSame(0, $this->rebuilder->getProgress()['done']);
    $steps = 1;
    while (!$this->rebuilder->rebuildStep(1)) {
      $this->assertLessThan(10, ++$steps);
    }
    // The first row was rebuilt with the dropped rule and is put back.
    $this->assertSame('W-100', $this->sku($acme, 'A-1'));
    $this->assertNull($this->sku($acme, 'a-1'));
    $this->assertNull($this->sku($acme, 'A1'));
    $this->assertSame([], $this->rebuilder->getConflicts());
  }

}
