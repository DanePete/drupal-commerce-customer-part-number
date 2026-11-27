<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Default normalizer, following the matching rules in the module settings.
 *
 * Out of the box, keys ignore case and runs of spaces, and keep punctuation:
 * "AB-12" and "AB12" can be different parts in a buyer's catalog, and
 * merging them would leave one of the two impossible to order. Sites whose
 * buyers write the same part both ways can list the characters to ignore.
 */
class PartNumberNormalizer implements PartNumberNormalizerInterface {

  /**
   * Invisible characters removed from every part number.
   *
   * Byte order mark, zero-width space, word joiner, soft hyphen and the
   * bidirectional marks, embeddings and isolates that copying from
   * right-to-left text adds. Zero-width joiners and non-joiners stay: they
   * change how Persian, Indic and emoji text is written.
   */
  protected const INVISIBLE = '/[\x{FEFF}\x{200B}\x{2060}\x{00AD}\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

  /**
   * Constructs a PartNumberNormalizer.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function clean(string $part_number): string {
    if (!mb_check_encoding($part_number, 'UTF-8')) {
      return '';
    }
    $cleaned = (string) preg_replace(static::INVISIBLE, '', $part_number);
    // \p{Z} adds the no-break, ideographic and other Unicode spaces that
    // spreadsheets and other scripts paste in; \s covers tabs and breaks.
    $cleaned = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $cleaned);
    return trim($cleaned, ' ');
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(string $part_number): string {
    $rules = $this->getRules();
    $key = $this->clean($part_number);
    if ($rules['unicode_nfkc'] || $rules['unicode_compatibility']) {
      $key = $this->foldCompatibility($key, $rules['unicode_nfkc']);
    }
    if (!$rules['case_sensitive']) {
      $key = mb_strtoupper($key, 'UTF-8');
    }
    $ignored = $rules['ignore_spaces'] ? [' '] : [];
    foreach (mb_str_split($rules['ignored_characters'], 1, 'UTF-8') as $character) {
      $ignored[] = $character;
      if (!$rules['case_sensitive']) {
        $ignored[] = mb_strtoupper($character, 'UTF-8');
      }
    }
    if ($ignored) {
      $key = str_replace(array_unique($ignored), '', $key);
    }
    return trim($key, ' ');
  }

  /**
   * {@inheritdoc}
   */
  public function getRulesFingerprint(): string {
    $rules = $this->getRules();
    // Without intl, NFKC falls back to the full-width fold, so the
    // extension's presence is part of the rules.
    $rules['intl'] = $rules['unicode_nfkc'] && $this->hasIntl();
    return hash('xxh64', static::class . serialize($rules));
  }

  /**
   * Returns the configured matching rules.
   *
   * @return array{case_sensitive: bool, ignore_spaces: bool, ignored_characters: string, unicode_compatibility: bool, unicode_nfkc: bool}
   *   The rules.
   */
  public function getRules(): array {
    $matching = $this->configFactory->get('commerce_customer_part_number.settings')->get('matching');
    $matching = is_array($matching) ? $matching : [];
    $ignored = $this->clean((string) ($matching['ignored_characters'] ?? ''));
    return [
      'case_sensitive' => !empty($matching['case_sensitive']),
      'ignore_spaces' => !empty($matching['ignore_spaces']),
      'ignored_characters' => str_replace(' ', '', $ignored),
      'unicode_compatibility' => !empty($matching['unicode_compatibility']),
      'unicode_nfkc' => !empty($matching['unicode_nfkc']),
    ];
  }

  /**
   * Folds Unicode variants of a character together.
   *
   * The default fold is narrow: full-width ASCII letters, digits and
   * punctuation, which East Asian input methods produce, become their normal
   * forms. Full NFKC (with the intl extension, when asked for) goes further:
   * composed and decomposed accents, ligatures, superscripts and Roman
   * numeral characters become one spelling. That is the surprising part, so
   * it stays off unless a site wants it: "AB²" and "AB2" can be two parts.
   *
   * @param string $value
   *   A cleaned part number.
   * @param bool $nfkc
   *   TRUE to apply NFKC when the intl extension is available.
   *
   * @return string
   *   The folded value.
   */
  protected function foldCompatibility(string $value, bool $nfkc): string {
    if ($nfkc && $this->hasIntl()) {
      $folded = \Normalizer::normalize($value, \Normalizer::FORM_KC);
      // NFKC can turn compatibility spaces into plain ones; collapse again.
      return is_string($folded) ? $this->clean($folded) : $value;
    }
    return (string) preg_replace_callback('/[\x{FF01}-\x{FF5E}]/u', static fn (array $match): string => mb_chr(mb_ord($match[0], 'UTF-8') - 0xFEE0, 'UTF-8'), $value);
  }

  /**
   * Checks for the intl extension's Normalizer.
   *
   * @return bool
   *   TRUE when full Unicode normalization is available.
   */
  protected function hasIntl(): bool {
    return class_exists(\Normalizer::class);
  }

}
