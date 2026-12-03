<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\commerce_customer_part_number\Controller\TransferController;
use Drupal\commerce_customer_part_number\CustomerPartNumberListBuilder;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number\Form\CustomerPartNumberForm;
use Drupal\commerce_customer_part_number\Form\ExportForm;
use Drupal\commerce_customer_part_number\Form\ImportForm;
use Drupal\commerce_customer_part_number\Form\SettingsForm;
use Drupal\commerce_customer_part_number\Transfer\TransferBatch;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Drupal\commerce_customer_part_number_test\Owner\GroupOwnerResolver;
use Drupal\entity_test\Entity\EntityTest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the staff screens: list, forms, bulk delete, import and export.
 */
#[CoversClass(CustomerPartNumberListBuilder::class)]
#[CoversClass(CustomerPartNumberForm::class)]
#[CoversClass(ImportForm::class)]
#[CoversClass(ExportForm::class)]
#[CoversClass(SettingsForm::class)]
#[CoversClass(TransferBatch::class)]
#[CoversClass(TransferController::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class AdminUiTest extends CustomerPartNumberBrowserTestBase {

  /**
   * Tests adding, editing, validating, listing and deleting.
   */
  public function testManagePartNumbers(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($northwind, 'H-100', 'NW_100');
    $this->drupalLogin($this->adminUser);

    $this->drupalGet('/admin/commerce/customer-part-numbers');
    $this->clickLink('Add customer part number');
    $this->assertSession()->fieldExists('Customer');
    $this->submitForm([
      'owner_user' => $acme->getAccountName() . ' (' . $acme->id() . ')',
      'part_number[0][value]' => ' ab-100 ',
      'variation[0][target_id]' => 'Hinge H-100 (' . $this->variation('H-100')->id() . ')',
      'description[0][value]' => 'Left',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the part number ab-100.');
    $this->assertSession()->addressEquals('/admin/commerce/customer-part-numbers');
    $this->assertSession()->elementsCount('css', 'table th.priority-medium', 1);
    $this->assertSession()->elementsCount('css', 'table th.priority-low', 2);
    $mapping = $this->loadPartNumber('ab-100');
    $this->assertSame('user:' . $acme->id(), $mapping->getPartNumberOwner()->key());

    // A duplicate for the same customer is refused with the existing SKU.
    $this->drupalGet('/admin/commerce/customer-part-numbers/add');
    $this->submitForm([
      'owner_user' => $acme->getAccountName() . ' (' . $acme->id() . ')',
      'part_number[0][value]' => 'AB-100',
      'variation[0][target_id]' => 'Hinge H-200 (' . $this->variation('H-200')->id() . ')',
    ], 'Save');
    $this->assertSession()->pageTextContains('The part number AB-100 is already assigned to H-100 (Hinge H-100).');
    // A missing customer is reported on the customer field.
    $this->submitForm(['owner_user' => ''], 'Save');
    $this->assertSession()->pageTextContains('Customer field is required.');

    // The list shows customers and products, and filters.
    $this->drupalGet('/admin/commerce/customer-part-numbers');
    $this->assertSession()->pageTextContains('ab-100');
    $this->assertSession()->pageTextContains('NW_100');
    $this->assertSession()->linkExists($acme->getAccountName());
    $this->submitForm(['part_number' => 'w_1'], 'Filter');
    $this->assertSession()->pageTextContains('NW_100');
    $this->assertSession()->pageTextNotContains('ab-100');
    // "_" is literal, not a wildcard.
    $this->drupalGet('/admin/commerce/customer-part-numbers', ['query' => ['part_number' => 'b_1']]);
    $this->assertSession()->pageTextContains('No part numbers match these filters.');
    $this->drupalGet('/admin/commerce/customer-part-numbers', ['query' => ['customer' => $acme->id()]]);
    $this->assertSession()->pageTextContains('ab-100');
    $this->assertSession()->pageTextNotContains('NW_100');
    $this->drupalGet('/admin/commerce/customer-part-numbers', ['query' => ['sku' => 'h-1']]);
    $this->assertSession()->pageTextContains('ab-100');
    $this->submitForm([], 'Reset');
    $this->assertSession()->addressEquals('/admin/commerce/customer-part-numbers');

    // Edit, moving the part number to another customer.
    $this->drupalGet('/admin/commerce/customer-part-numbers/' . $mapping->id() . '/edit');
    $this->submitForm([
      'owner_user' => $northwind->getAccountName() . ' (' . $northwind->id() . ')',
      'part_number[0][value]' => 'AB-100-B',
      'variation[0][target_id]' => 'Hinge H-200 (' . $this->variation('H-200')->id() . ')',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the part number AB-100-B.');
    \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number')->resetCache();
    $this->assertSame('user:' . $northwind->id(), CustomerPartNumber::load($mapping->id())->getPartNumberOwner()->key());

    // Delete.
    $this->drupalGet('/admin/commerce/customer-part-numbers/' . $mapping->id() . '/delete');
    $this->assertSession()->pageTextContains('Orders already placed keep showing this part number.');
    $this->submitForm([], 'Delete');
    $this->assertNull(CustomerPartNumber::load($mapping->id()));
  }

  /**
   * Tests picking an owner of another entity type, as on Commerce 4.
   */
  public function testOtherOwnerTypes(): void {
    $this->createProduct('Hinge', ['H-100']);
    $group = EntityTest::create(['name' => 'Northwind buying group']);
    $group->save();
    $buyer = $this->createCustomer();
    \Drupal::state()->set(GroupOwnerResolver::STATE, [(int) $buyer->id() => (int) $group->id()]);

    $this->drupalLogin($this->adminUser);
    $this->drupalGet('/admin/commerce/customer-part-numbers/add');
    $this->assertSession()->optionExists('Customer type', 'entity_test');
    $this->assertSession()->optionExists('Customer type', 'user');
    $this->submitForm([
      'owner_type' => 'entity_test',
      'owner_entity_test' => 'Northwind buying group (' . $group->id() . ')',
      'part_number[0][value]' => 'GRP-1',
      'variation[0][target_id]' => 'Hinge H-100 (' . $this->variation('H-100')->id() . ')',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the part number GRP-1.');
    $this->assertSame('entity_test:' . $group->id(), CustomerPartNumber::load(1)->getPartNumberOwner()->key());
    // The list names the group.
    $this->assertSession()->pageTextContains('Northwind buying group');

    // The group's member sees it on the product page.
    $this->drupalLogin($buyer);
    $this->drupalGet('/product/1');
    $this->assertSession()->elementTextEquals('css', '.customer-part-number__value', 'GRP-1');
  }

  /**
   * Tests the bulk delete form reached from a Views bulk operation.
   */
  public function testBulkDelete(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $acme = $this->createCustomer();
    $first = $this->createPartNumber($acme, 'H-100', 'AB-1');
    $second = $this->createPartNumber($acme, 'H-200', 'AB-2');
    $this->drupalLogin($this->adminUser);
    // The selection core's delete action stores; part numbers are not
    // translatable, so their language is "not specified".
    $selection = [];
    foreach ([$first, $second] as $mapping) {
      $langcode = $mapping->language()->getId();
      $selection[$mapping->id()] = [$langcode => $langcode];
    }
    \Drupal::service('tempstore.private')->get('entity_delete_multiple_confirm')->set($this->adminUser->id() . ':commerce_customer_part_number', $selection);
    $this->drupalGet('/admin/commerce/customer-part-numbers/delete');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([], 'Delete');
    $this->assertSession()->pageTextContains('Deleted 2 customer part numbers.');
    $this->assertSame([], CustomerPartNumber::loadMultiple());
  }

  /**
   * Tests import with a validation report, and export with its download.
   */
  public function testImportAndExport(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200', 'H-300']);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->drupalLogin($this->adminUser);

    $path = $this->tempFile(
      "customer,part_number,sku,description\r\n"
      . "{$acme->getEmail()},AB-100,H-100,=cmd\r\n"
      . "{$northwind->getEmail()},NW-100,H-100,\r\n"
      . "{$acme->getEmail()},AB-999,NOPE,\r\n"
      . "nobody@example.test,AB-998,H-200,\r\n"
    );
    $this->drupalGet('/admin/commerce/customer-part-numbers/import');
    $this->submitForm([
      'files[csv]' => $path,
      'customer_identifier' => 'mail',
    ], 'Import');
    // Staff stay on administration pages.
    $this->assertSession()->addressEquals('/admin/commerce/customer-part-numbers/import/report');
    $page = $this->getSession()->getPage();
    $this->assertStringEndsWith('/admin/commerce/customer-part-numbers/import', $page->findLink('Import another file')->getAttribute('href'));
    $this->assertStringEndsWith('/admin/commerce/customer-part-numbers', $page->findLink('Back to the part number list')->getAttribute('href'));
    $this->assertSession()->elementTextContains('css', 'table', 'Created');
    $summary = $this->getSession()->getPage()->find('css', 'table');
    $this->assertStringContainsString('Created 2', preg_replace('/\s+/', ' ', $summary->getText()));
    $this->assertStringContainsString('Errors 2', preg_replace('/\s+/', ' ', $summary->getText()));
    $this->assertSession()->pageTextContains('The file was read as UTF-8 text with columns separated by commas.');
    $this->assertSession()->pageTextContains('There is no product with the SKU NOPE.');
    $this->assertSession()->pageTextContains('There is no customer "nobody@example.test".');
    $this->assertCount(2, CustomerPartNumber::loadMultiple());
    // The uploaded file is gone once the import finished.
    $directory = \Drupal::service('file_system')->realpath(\Drupal::service(TransferStorage::class)->getDirectory());
    $this->assertStringStartsWith('private://', \Drupal::service(TransferStorage::class)->getDirectory());
    $this->assertSame([], glob($directory . '/import-*') ?: []);

    $this->clickLink('Download these errors as a CSV file');
    $this->assertSession()->responseHeaderContains('Content-Type', 'text/csv');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');
    // PHP quotes fields that contain spaces.
    // The driver's raw body: the page's getContent() trims the last line break.
    $this->assertStringContainsString("4,AB-999,NOPE,\"There is no product with the SKU NOPE.\"\r\n", $this->getSession()->getDriver()->getContent());

    // A wrong file type is refused before anything happens.
    $this->drupalGet('/admin/commerce/customer-part-numbers/import');
    $this->submitForm(['files[csv]' => $this->tempFile('x', 'xlsx')], 'Import');
    $this->assertSession()->pageTextContains('Only files with these extensions can be imported: csv, txt, tsv.');

    // Export everything, with formula cells escaped.
    $this->drupalGet('/admin/commerce/customer-part-numbers/export');
    $this->submitForm(['customer_identifier' => 'mail'], 'Export');
    $this->assertSession()->addressMatches('#^/admin/commerce/customer-part-numbers/export/[A-Za-z0-9_-]{32}$#');
    $this->assertSession()->pageTextContains('Your file with 2 part numbers is ready.');
    $download = $this->getSession()->getPage()->findLink('Download the CSV file')->getAttribute('href');
    $this->drupalGet($download);
    $this->assertSession()->responseHeaderContains('Content-Disposition', 'attachment; filename=customer-part-numbers-');
    $csv = $this->getSession()->getDriver()->getContent();
    $this->assertStringContainsString("user,{$acme->getEmail()},AB-100,H-100,'=cmd\r\n", $csv);
    $this->assertStringContainsString("user,{$northwind->getEmail()},NW-100,H-100,\r\n", $csv);
    // The link works once.
    $this->drupalGet($download);
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Tests the settings form validation.
   */
  public function testSettingsValidation(): void {
    $this->drupalLogin($this->adminUser);
    $this->drupalGet('/admin/commerce/config/customer-part-numbers');
    $this->submitForm(['label' => '', 'import_max_rows' => '0'], 'Save configuration');
    $this->assertSession()->pageTextContains('Label shown to customers field is required.');
    $this->submitForm(['label' => 'Ref', 'import_max_rows' => '0'], 'Save configuration');
    $this->assertSession()->pageTextNotContains('The configuration options have been saved.');
    $this->submitForm(['label' => 'Ref', 'import_max_rows' => '50000'], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame(50000, $this->config('commerce_customer_part_number.settings')->get('import_max_rows'));
    // Saving without changing the matching starts no rebuild.
    $this->assertSession()->pageTextNotContains('Every part number follows the new matching rules.');
  }

  /**
   * Tests that changing the matching rules updates every part number.
   */
  public function testMatchingRules(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $acme = $this->createCustomer();
    $this->createPartNumber($acme, 'H-100', 'AB-100');
    $this->createPartNumber($acme, 'H-200', 'AB100');
    $lookup = \Drupal::service(PartNumberLookupInterface::class);
    $owner = PartNumberOwner::fromEntity($acme);
    $this->assertNull($lookup->findByPartNumber($owner, 'AB.100'));

    $this->drupalLogin($this->adminUser);
    $this->drupalGet('/admin/commerce/config/customer-part-numbers');
    $this->submitForm(['ignored_characters' => "\x07"], 'Save configuration');
    $this->assertSession()->pageTextContains('Control characters cannot be ignored.');
    $this->submitForm(['ignored_characters' => '-.'], 'Save configuration');
    // The batch ran (its first page showed the "saved" message) and reports
    // the pair that now matches.
    $this->assertSession()->addressEquals('/admin/commerce/config/customer-part-numbers');
    $text = (string) preg_replace('/\s+/', ' ', $this->getSession()->getPage()->getText());
    $this->assertStringContainsString('1 part number now matches another part number of the same customer. The status report lists it.', $text, $text);
    $this->assertSame('-.', $this->config('commerce_customer_part_number.settings')->get('matching.ignored_characters'));
    \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number')->resetCache();
    // "AB.100" now means both "AB-100" (H-100) and "AB100" (H-200); it finds
    // neither until the conflict is settled, rather than ordering H-200 for
    // a buyer whose H-100 page shows "AB-100".
    $lookup = \Drupal::service(PartNumberLookupInterface::class);
    $this->assertNull($lookup->findByPartNumber($owner, 'AB.100'));
    $this->assertNull($lookup->findByPartNumber($owner, 'AB-100'));

    $this->drupalLogin($this->drupalCreateUser(['administer site configuration']));
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->pageTextContains('1 part number matches another part number of the same customer under the current matching rules.');
  }

  /**
   * Writes a temporary upload file.
   *
   * @param string $contents
   *   The contents.
   * @param string $extension
   *   The extension.
   *
   * @return string
   *   The path.
   */
  protected function tempFile(string $contents, string $extension = 'csv'): string {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.' . $extension;
    file_put_contents($path, $contents);
    return $path;
  }

}
