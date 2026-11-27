<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\PartNumberLazyBuilders;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a translated label and right-to-left isolation of part numbers.
 *
 * Made-up test data words, for the spell checker:
 * cspell:ignore Ihre Teilenummer رقم القطعة الخاص بك
 * (that line lists them).
 */
#[CoversClass(PartNumberLazyBuilders::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class LanguageTest extends CustomerPartNumberKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'language',
  ];

  /**
   * Tests the label in two languages and the isolated part number.
   */
  public function testTranslatedLabel(): void {
    $this->installConfig(['language']);
    foreach (['de', 'ar'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }
    $overrides = $this->container->get('language_manager');
    assert($overrides instanceof ConfigurableLanguageManagerInterface);
    $overrides->getLanguageConfigOverride('de', 'commerce_customer_part_number.settings')->set('label', 'Ihre Teilenummer')->save();
    $overrides->getLanguageConfigOverride('ar', 'commerce_customer_part_number.settings')->set('label', 'رقم القطعة الخاص بك')->save();

    $customer = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $this->createPartNumber($customer, $variation, 'AB-100');
    $this->setCurrentUser($customer);

    $expected = [
      'en' => 'Your part number:',
      'de' => 'Ihre Teilenummer:',
      'ar' => 'رقم القطعة الخاص بك:',
    ];
    foreach ($expected as $langcode => $label) {
      $this->container->get('language.config_factory_override')->setLanguage(ConfigurableLanguage::load($langcode));
      $this->container->get('config.factory')->reset();
      $build = $this->container->get('commerce_customer_part_number.lazy_builders')->variationPartNumber((int) $variation->id());
      // The label varies by interface language, so caches keep one copy per
      // language.
      $this->assertContains('languages:language_interface', $build['#cache']['contexts'], $langcode);
      $html = (string) $this->container->get('renderer')->renderInIsolation($build);
      $this->assertStringContainsString($label, $html, $langcode);
      // The number keeps its own direction inside right-to-left text.
      $this->assertStringContainsString('<bdi class="customer-part-number__value">AB-100</bdi>', $html, $langcode);
    }
  }

}
