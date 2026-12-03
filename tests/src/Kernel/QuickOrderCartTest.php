<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\QuickOrder\PartNumberCart;
use Drupal\commerce_customer_part_number\QuickOrder\PartNumberCartInterface;
use Drupal\commerce_customer_part_number\QuickOrder\QuickOrderParser;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a pasted line never orders a product the buyer did not mean.
 */
#[CoversClass(QuickOrderParser::class)]
#[CoversClass(PartNumberCart::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class QuickOrderCartTest extends CustomerPartNumberKernelTestBase {

  /**
   * Parses and prepares pasted text as the quick order form does.
   *
   * @param string $text
   *   The pasted text.
   *
   * @return array{items: array<int, string>, errors: array<int, string>}
   *   "SKU x quantity" per ready line and the messages per failed line,
   *   both keyed by line number.
   */
  protected function prepare(string $text): array {
    $parsed = $this->container->get(QuickOrderParser::class)->parse($text, 100);
    $this->assertSame([], $parsed['errors']);
    $prepared = $this->container->get(PartNumberCartInterface::class)->prepare($parsed['lines']);
    $items = [];
    foreach ($prepared['items'] as $item) {
      $variation = $item['order_item']->getPurchasedEntity();
      $this->assertInstanceOf(ProductVariationInterface::class, $variation);
      $items[$item['line']] = $variation->getSku() . ' x ' . (float) $item['order_item']->getQuantity();
    }
    $errors = [];
    foreach ($prepared['errors'] as $error) {
      $errors[$error['line']] = (string) $error['message'];
    }
    return ['items' => $items, 'errors' => $errors];
  }

  /**
   * Tests a line that is a whole part number and also reads as a quantity.
   *
   * "R1,5" alone splits into part number "R1" and quantity 5. When "R1,5" is
   * itself one of the buyer's part numbers, ordering five of R1 would buy
   * the wrong product in the wrong quantity without a word; the line is
   * refused instead, and a quantity written after it settles it.
   */
  public function testWholeLinePartNumberIsNotSplitSilently(): void {
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, $this->createVariation('R-1'), 'R1');
    $this->createPartNumber($acme, $this->createVariation('R-15'), 'R1,5');
    $this->createPartNumber($acme, $this->createVariation('S-1'), 'S1;2');
    $this->setCurrentUser($acme);

    $result = $this->prepare("R1,5\nR1,5; 2\nR1; 3\nS1;2\nS1;2; 4\nR1, 6");
    $this->assertSame([2 => 'R-15 x 2', 3 => 'R-1 x 3', 5 => 'S-1 x 4', 6 => 'R-1 x 6'], $result['items']);
    $this->assertSame([1, 4], array_keys($result['errors']));
    $this->assertStringContainsString('R1,5', $result['errors'][1]);
    $this->assertStringContainsString('"R1,5; 1"', $result['errors'][1]);

    // Only one reading resolves: still refused, with a message that names
    // the buyer's own part number rather than "R1 is not yours".
    $northwind = $this->createCustomer();
    $this->createPartNumber($northwind, $this->variationBySku('R-15'), 'R1,5');
    $this->setCurrentUser($northwind);
    $result = $this->prepare("R1,5");
    $this->assertSame([], $result['items']);
    $this->assertStringContainsString('"R1,5; 1"', $result['errors'][1]);

    // Readings that name the same part number are not ambiguous, say when
    // commas are ignored and "AB," is the same part as "AB".
    $this->config('commerce_customer_part_number.settings')->set('matching.ignored_characters', ',')->save();
    $this->container->get('commerce_customer_part_number.key_rebuilder')->markCurrent();
    $third_customer = $this->createCustomer();
    $this->createPartNumber($third_customer, $this->variationBySku('R-1'), 'AB');
    $this->setCurrentUser($third_customer);
    $this->assertSame(['items' => [1 => 'R-1 x 1'], 'errors' => []], $this->prepare('AB,'));
  }

}
