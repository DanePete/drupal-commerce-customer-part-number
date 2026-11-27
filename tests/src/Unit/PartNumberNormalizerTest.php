<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Unit;

use Drupal\commerce_customer_part_number\PartNumberNormalizer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how typed part numbers become comparable keys.
 *
 * Made-up test data words, for the spell checker:
 * cspell:ignore CROU écrou ÉCROU деталь ДЕТАЛЬ قطعة
 * (that line lists them).
 */
#[CoversClass(PartNumberNormalizer::class)]
#[Group('commerce_customer_part_number')]
class PartNumberNormalizerTest extends UnitTestCase {

  /**
   * The matching rules installed by default.
   */
  protected const DEFAULTS = [
    'case_sensitive' => FALSE,
    'ignore_spaces' => FALSE,
    'ignored_characters' => '',
    'unicode_compatibility' => TRUE,
    'unicode_nfkc' => FALSE,
  ];

  /**
   * Builds a normalizer with matching rules.
   *
   * @param array<string, mixed> $rules
   *   Rules overriding the defaults.
   * @param bool $intl
   *   Whether the intl extension counts as present.
   *
   * @return \Drupal\commerce_customer_part_number\PartNumberNormalizer
   *   The normalizer.
   */
  protected function normalizer(array $rules = [], bool $intl = TRUE): PartNumberNormalizer {
    $config_factory = $this->getConfigFactoryStub([
      'commerce_customer_part_number.settings' => ['matching' => $rules + self::DEFAULTS],
    ]);
    $normalizer = new class($config_factory) extends PartNumberNormalizer {

      /**
       * Whether the intl extension counts as present.
       */
      public bool $intl = TRUE;

      /**
       * {@inheritdoc}
       */
      protected function hasIntl(): bool {
        return $this->intl && parent::hasIntl();
      }

    };
    $normalizer->intl = $intl;
    return $normalizer;
  }

  /**
   * Provides typed values, their tidy spelling and their key.
   *
   * @return array<string, array{string, string, string}>
   *   The cases.
   */
  public static function providerValues(): array {
    return [
      'plain' => ['AB-100', 'AB-100', 'AB-100'],
      'lower case' => ['ab-100', 'ab-100', 'AB-100'],
      'outer spaces' => ["  AB-100 \t", 'AB-100', 'AB-100'],
      'inner runs collapse' => ["AB   100\t\tX", 'AB 100 X', 'AB 100 X'],
      'no-break space' => ["AB\u{00A0}100", 'AB 100', 'AB 100'],
      'ideographic space' => ["AB\u{3000}100", 'AB 100', 'AB 100'],
      'byte order mark' => ["\u{FEFF}AB-100", 'AB-100', 'AB-100'],
      'zero-width space' => ["AB\u{200B}-100", 'AB-100', 'AB-100'],
      'soft hyphen' => ["AB\u{00AD}100", 'AB100', 'AB100'],
      'bidirectional marks' => ["\u{200F}\u{2067}AB-100\u{2069}\u{200E}", 'AB-100', 'AB-100'],
      'zero-width non-joiner kept' => [
        "\u{0645}\u{06CC}\u{200C}\u{0634}",
        "\u{0645}\u{06CC}\u{200C}\u{0634}",
        "\u{0645}\u{06CC}\u{200C}\u{0634}",
      ],
      'line break' => ["AB\r\n100", 'AB 100', 'AB 100'],
      'punctuation kept' => ['ab.100/x_y', 'ab.100/x_y', 'AB.100/X_Y'],
      'accents' => ['écrou-5', 'écrou-5', 'ÉCROU-5'],
      'decomposed accents stay apart' => ["e\u{0301}crou-5", "e\u{0301}crou-5", "E\u{0301}CROU-5"],
      'superscript stays apart' => ['AB²', 'AB²', 'AB²'],
      'Roman numeral character stays apart' => ['Ⅷ-1', 'Ⅷ-1', 'Ⅷ-1'],
      'sharp s expands' => ['maß', 'maß', 'MASS'],
      'full-width' => ['ＡＢ－１００', 'ＡＢ－１００', 'AB-100'],
      'ligature' => ["\u{FB01}x-1", "\u{FB01}x-1", 'FIX-1'],
      'Cyrillic case' => ['деталь-5', 'деталь-5', 'ДЕТАЛЬ-5'],
      'Arabic' => ['قطعة-١٢', 'قطعة-١٢', 'قطعة-١٢'],
      'empty' => ['', '', ''],
      'only spaces' => ["  \t ", '', ''],
      'invalid UTF-8' => ["\xC9CROU", '', ''],
    ];
  }

  /**
   * Tests clean() and normalize() with the default rules.
   */
  #[DataProvider('providerValues')]
  public function testValues(string $typed, string $clean, string $key): void {
    $normalizer = $this->normalizer();
    $this->assertSame($clean, $normalizer->clean($typed));
    $this->assertSame($key, $normalizer->normalize($typed));
    // Normalizing is idempotent.
    $this->assertSame($key, $normalizer->normalize($normalizer->normalize($typed)));
  }

  /**
   * Provides matching rules, typed values and keys.
   *
   * @return array<string, array{array<string, mixed>, string, string}>
   *   The cases.
   */
  public static function providerRules(): array {
    return [
      'case sensitive' => [['case_sensitive' => TRUE], 'ab-100', 'ab-100'],
      'spaces ignored' => [['ignore_spaces' => TRUE], ' AB 1 00 ', 'AB100'],
      'hyphens ignored' => [['ignored_characters' => '-'], 'AB-1-00', 'AB100'],
      'several ignored' => [['ignored_characters' => '-./'], 'ab-1.0/0', 'AB100'],
      'ignored letter, any case' => [['ignored_characters' => 'x'], 'XaxB', 'AB'],
      'ignored letter, case sensitive' => [['ignored_characters' => 'x', 'case_sensitive' => TRUE], 'XaxB', 'XaB'],
      'spaces in the ignored list do nothing' => [['ignored_characters' => ' - '], 'AB 1-0', 'AB 10'],
      'full-width ignored character' => [['ignored_characters' => '-'], 'AB－100', 'AB100'],
      'no compatibility folding' => [['unicode_compatibility' => FALSE], 'ＡＢ１', 'ＡＢ１'],
      'NFKC joins decomposed accents' => [['unicode_nfkc' => TRUE], "e\u{0301}crou-5", 'ÉCROU-5'],
      'NFKC joins superscripts' => [['unicode_nfkc' => TRUE], 'AB²', 'AB2'],
      'NFKC joins Roman numeral characters' => [['unicode_nfkc' => TRUE], 'Ⅷ-1', 'VIII-1'],
      'NFKC joins units' => [['unicode_nfkc' => TRUE], '100㎜', '100MM'],
      'nothing left' => [['ignored_characters' => '-'], '---', ''],
    ];
  }

  /**
   * Tests that the configured rules decide the key.
   *
   * @param array<string, mixed> $rules
   *   The rules.
   * @param string $typed
   *   The typed value.
   * @param string $key
   *   The expected key.
   */
  #[DataProvider('providerRules')]
  public function testRules(array $rules, string $typed, string $key): void {
    $normalizer = $this->normalizer($rules);
    $this->assertSame($key, $normalizer->normalize($typed));
    $this->assertSame($key, $normalizer->normalize($normalizer->normalize($typed)));
  }

  /**
   * Tests that every rule change changes the fingerprint.
   */
  public function testFingerprint(): void {
    $fingerprints = [
      $this->normalizer()->getRulesFingerprint(),
      $this->normalizer(['case_sensitive' => TRUE])->getRulesFingerprint(),
      $this->normalizer(['ignore_spaces' => TRUE])->getRulesFingerprint(),
      $this->normalizer(['ignored_characters' => '-'])->getRulesFingerprint(),
      $this->normalizer(['unicode_compatibility' => FALSE])->getRulesFingerprint(),
      $this->normalizer(['unicode_nfkc' => TRUE])->getRulesFingerprint(),
      // The fallback without intl is a different rule.
      $this->normalizer(['unicode_nfkc' => TRUE], FALSE)->getRulesFingerprint(),
    ];
    $this->assertCount(7, array_unique($fingerprints));
    $this->assertSame($this->normalizer()->getRulesFingerprint(), $this->normalizer()->getRulesFingerprint());
    // Without NFKC, intl makes no difference.
    $this->assertSame($this->normalizer()->getRulesFingerprint(), $this->normalizer([], FALSE)->getRulesFingerprint());
  }

  /**
   * Tests the narrower folding used without the intl extension.
   */
  public function testWithoutIntl(): void {
    $normalizer = $this->normalizer(['unicode_nfkc' => TRUE], FALSE);
    $this->assertSame('AB-100', $normalizer->normalize('ＡＢ－１００'));
    // Decomposed accents stay apart without intl.
    $this->assertNotSame($normalizer->normalize('écrou'), $normalizer->normalize("e\u{0301}crou"));
  }

}
