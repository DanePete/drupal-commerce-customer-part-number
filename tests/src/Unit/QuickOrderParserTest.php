<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Unit;

use Drupal\commerce_customer_part_number\QuickOrder\QuickOrderParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests parsing pasted "part number, quantity" lines.
 *
 * Made-up test data words, for the spell checker:
 * cspell:ignore CROU
 * (that line lists them).
 */
#[CoversClass(QuickOrderParser::class)]
#[Group('commerce_customer_part_number')]
class QuickOrderParserTest extends UnitTestCase {

  /**
   * Tests separators, defaults and blank lines.
   */
  public function testLines(): void {
    $text = "AB-100, 2\r\nAB-200;3\n\n  \nAB 300\t4\nAB-400\nAB-500,\nAB, 600, 7\n";
    $parsed = (new QuickOrderParser())->parse($text, 100);
    $this->assertSame([], $parsed['errors']);
    $this->assertSame([
      // A comma or semicolon can be part of a part number, so the whole line
      // goes along for the cart to check (see PartNumberCart::prepare()).
      ['line' => 1, 'part_number' => 'AB-100', 'quantity' => '2', 'unsplit' => 'AB-100, 2'],
      ['line' => 2, 'part_number' => 'AB-200', 'quantity' => '3', 'unsplit' => 'AB-200;3'],
      // A tab cannot be, so a spreadsheet's two columns are never ambiguous.
      ['line' => 5, 'part_number' => 'AB 300', 'quantity' => '4'],
      ['line' => 6, 'part_number' => 'AB-400', 'quantity' => '1'],
      ['line' => 7, 'part_number' => 'AB-500', 'quantity' => '1', 'unsplit' => 'AB-500,'],
      // The last separator splits off the quantity.
      ['line' => 8, 'part_number' => 'AB, 600', 'quantity' => '7', 'unsplit' => 'AB, 600, 7'],
    ], $parsed['lines']);
  }

  /**
   * Tests that a tab is the only separator on a line that has one.
   */
  public function testTabWins(): void {
    $parsed = (new QuickOrderParser())->parse("AB,12;X\t3\nCD, 4", 10);
    $this->assertSame([
      ['line' => 1, 'part_number' => 'AB,12;X', 'quantity' => '3'],
      ['line' => 2, 'part_number' => 'CD', 'quantity' => '4', 'unsplit' => 'CD, 4'],
    ], $parsed['lines']);
  }

  /**
   * Tests that a semicolon wins over commas, for decimal commas.
   */
  public function testSemicolonWins(): void {
    $parsed = (new QuickOrderParser())->parse("AB-1; 2,5\nAB,12;3\nCD-1\t1,25", 10);
    $this->assertSame([], $parsed['errors']);
    $this->assertSame([
      ['line' => 1, 'part_number' => 'AB-1', 'quantity' => '2.5', 'unsplit' => 'AB-1; 2,5'],
      ['line' => 2, 'part_number' => 'AB,12', 'quantity' => '3', 'unsplit' => 'AB,12;3'],
      ['line' => 3, 'part_number' => 'CD-1', 'quantity' => '1.25'],
    ], $parsed['lines']);
  }

  /**
   * Tests that spaces never split a part number from a quantity.
   */
  public function testSpacesAreNotSeparators(): void {
    $parsed = (new QuickOrderParser())->parse('AB 12', 10);
    $this->assertSame([['line' => 1, 'part_number' => 'AB 12', 'quantity' => '1']], $parsed['lines']);
  }

  /**
   * Tests bad lines and the line limit.
   */
  public function testErrors(): void {
    $parser = new QuickOrderParser();
    $parsed = $parser->parse(",5\nAB-1, two\nAB-2, 0\nAB-3, -1\nAB-4, 1e3\nAB-5, 1.234\nAB-6, 1000000\nAB-7, 1,5", 100);
    $lines = array_column($parsed['errors'], 'line');
    $this->assertSame([1, 2, 3, 4, 5, 6, 7], $lines);
    $this->assertSame('There is no part number.', $parsed['errors'][0]['message']->getUntranslatedString());
    $this->assertSame('"@quantity" is not a valid quantity.', $parsed['errors'][1]['message']->getUntranslatedString());
    $this->assertSame(['@quantity' => 'two'], $parsed['errors'][1]['message']->getArguments());
    // "AB-7, 1,5" is read as part "AB-7, 1" and quantity 5.
    $this->assertSame([['line' => 8, 'part_number' => 'AB-7, 1', 'quantity' => '5', 'unsplit' => 'AB-7, 1,5']], $parsed['lines']);

    $parsed = $parser->parse("A\nB\nC", 2);
    $this->assertCount(2, $parsed['lines']);
    $this->assertSame(3, $parsed['errors'][0]['line']);
    $this->assertSame(['@max' => 2], $parsed['errors'][0]['message']->getArguments());

    $parsed = $parser->parse("\xC9CROU, 1", 10);
    $this->assertSame([], $parsed['lines']);
    $this->assertSame(0, $parsed['errors'][0]['line']);
  }

  /**
   * Provides quantities and their normalized form.
   *
   * @return array<string, array{string, string|null}>
   *   The cases.
   */
  public static function providerQuantities(): array {
    return [
      'integer' => ['3', '3'],
      'leading zeros' => ['007', '7'],
      'two decimals' => ['1.50', '1.5'],
      'whole decimal' => ['10.00', '10'],
      'fraction' => ['0.25', '0.25'],
      'bare fraction' => ['.5', NULL],
      'zero' => ['0', NULL],
      'zero decimal' => ['0.00', NULL],
      'negative' => ['-1', NULL],
      'three decimals' => ['1.005', NULL],
      'exponent' => ['1e2', NULL],
      'thousands separator' => ['1,000', NULL],
      'dotted thousands' => ['1.000', NULL],
      'decimal comma' => ['2,5', '2.5'],
      'Arabic-Indic digits' => ['١٢', '12'],
      'Persian digits' => ['۳', '3'],
      'Devanagari digits' => ['४', '4'],
      'full-width digits' => ['１０', '10'],
      'too large' => ['1000000', NULL],
      'largest' => ['999999', '999999'],
      'padded' => [' 4 ', '4'],
      'empty' => ['', NULL],
    ];
  }

  /**
   * Tests quantity validation.
   */
  #[DataProvider('providerQuantities')]
  public function testQuantities(string $typed, ?string $expected): void {
    $this->assertSame($expected, (new QuickOrderParser())->normalizeQuantity($typed));
  }

}
