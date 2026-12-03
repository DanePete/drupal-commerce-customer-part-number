<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\commerce_customer_part_number\Controller\PartNumberController;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Form\CustomerPartNumberDeleteForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests customers managing their own part numbers, and nobody else's.
 */
#[CoversClass(PartNumberController::class)]
#[CoversClass(CustomerPartNumberDeleteForm::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class SelfServiceTest extends CustomerPartNumberBrowserTestBase {

  /**
   * Tests the own list, adding, editing and deleting.
   */
  public function testManageOwn(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $this->createProduct('Secret', ['S-100'], FALSE);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $northwind_part = $this->createPartNumber($northwind, 'H-100', 'NW-100', 'Northwind only');

    $this->drupalLogin($acme);
    $this->drupalGet('/user/' . $acme->id());
    $this->clickLink('Part numbers');
    $this->assertSession()->pageTextContains('You have no part numbers yet.');
    $this->assertSession()->pageTextNotContains('NW-100');

    $this->clickLink('Add a part number');
    $this->assertSession()->fieldNotExists('Customer');
    // Commerce hides base field descriptions on its entity types unless they
    // opt in; these fields do.
    $this->assertSession()->pageTextContains('Start typing the SKU or the product name.');
    $this->assertSession()->pageTextContains('Case and extra spaces do not matter; punctuation does.');
    $this->submitForm([
      'part_number[0][value]' => 'AB-100',
      'variation[0][target_id]' => 'Hinge H-100 (' . $this->variation('H-100')->id() . ')',
      'description[0][value]' => 'Left hinge',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the part number AB-100.');
    $this->assertSession()->addressEquals('/user/' . $acme->id() . '/part-numbers');
    $this->assertSession()->elementTextContains('css', 'table', 'AB-100');
    $this->assertSession()->elementTextContains('css', 'table', 'Left hinge');
    $this->assertSession()->pageTextNotContains('NW-100');
    // On a phone the table keeps the part number, product and operations.
    $this->assertSession()->elementsCount('css', 'table th.priority-low', 2);
    $this->assertSession()->elementsCount('css', 'table th.priority-medium', 0);
    $mine = $this->loadPartNumber('AB-100');
    $this->assertSame('user:' . $acme->id(), $mine->getPartNumberOwner()->key());

    // Northwind's number for the same product is no conflict for Acme, and
    // Acme's own duplicate is refused without naming anyone else.
    $this->drupalGet('/user/' . $acme->id() . '/part-numbers/add');
    $this->submitForm([
      'part_number[0][value]' => 'NW-100',
      'variation[0][target_id]' => 'Hinge H-200 (' . $this->variation('H-200')->id() . ')',
    ], 'Save');
    $this->assertSession()->pageTextContains('Saved the part number NW-100.');
    $this->drupalGet('/user/' . $acme->id() . '/part-numbers/add');
    $this->submitForm([
      'part_number[0][value]' => 'ab-100',
      'variation[0][target_id]' => 'Hinge H-200 (' . $this->variation('H-200')->id() . ')',
    ], 'Save');
    $this->assertSession()->pageTextContains('The part number ab-100 is already assigned to H-100 (Hinge H-100).');
    $this->assertSession()->pageTextNotContains('Northwind only');

    // An unpublished product typed by ID is refused, and its name never
    // appears.
    $this->submitForm([
      'part_number[0][value]' => 'AB-SECRET',
      'variation[0][target_id]' => 'anything (' . $this->variation('S-100')->id() . ')',
    ], 'Save');
    $this->assertSession()->pageTextContains('Choose a product from the list.');
    $this->assertSession()->pageTextNotContains('Secret S-100');
    $this->assertNull(\Drupal::service('commerce_customer_part_number.lookup')->findByPartNumber($mine->getPartNumberOwner(), 'AB-SECRET'));

    // The product autocomplete never offers it either.
    $path = $this->getSession()->getPage()->findField('variation[0][target_id]')->getAttribute('data-autocomplete-path');
    $this->drupalGet($path, ['query' => ['q' => 'S-1']]);
    $this->assertSame([], Json::decode($this->getSession()->getPage()->getContent()));
    $this->drupalGet($path, ['query' => ['q' => 'H-1']]);
    $this->assertStringContainsString('H-100', $this->getSession()->getPage()->getContent());

    // Edit and delete from the own list.
    $this->drupalGet('/user/' . $acme->id() . '/part-numbers');
    // The operation in the table, not the account's own "Edit" tab.
    $this->getSession()->getPage()->find('css', 'table')->clickLink('Edit');
    $this->assertSession()->addressEquals('/user/' . $acme->id() . '/part-numbers/' . $mine->id() . '/edit');
    $this->submitForm(['part_number[0][value]' => 'AB-100-B'], 'Save');
    $this->assertSession()->elementTextContains('css', 'table', 'AB-100-B');
    $this->drupalGet('/user/' . $acme->id() . '/part-numbers/' . $mine->id() . '/delete');
    $this->submitForm([], 'Delete');
    $this->assertSession()->addressEquals('/user/' . $acme->id() . '/part-numbers');
    // The confirmation message names it; the list no longer does.
    $this->assertSession()->elementTextNotContains('css', 'table', 'AB-100-B');
    $this->assertNotNull(CustomerPartNumber::load($northwind_part->id()), "Northwind's part number is untouched.");
  }

  /**
   * Tests a customer on the entity's own add, edit and delete pages.
   *
   * Customers who manage their own part numbers may use these pages (a
   * site's View can link to them), but the staff list they used to return
   * to answers "Access denied"; they return to their own list instead.
   */
  public function testEntityPagesReturnToOwnList(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $acme = $this->createCustomer();
    $mine = $this->createPartNumber($acme, 'H-100', 'AB-100');
    $own_list = '/user/' . $acme->id() . '/part-numbers';
    $this->drupalLogin($acme);

    $this->drupalGet('/admin/commerce/customer-part-numbers/add');
    $this->submitForm([
      'part_number[0][value]' => 'AB-200',
      'variation[0][target_id]' => 'Hinge H-200 (' . $this->variation('H-200')->id() . ')',
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals($own_list);
    $this->assertSession()->elementTextContains('css', 'table', 'AB-200');
    $this->assertSame('user:' . $acme->id(), $this->loadPartNumber('AB-200')->getPartNumberOwner()->key());

    $this->drupalGet('/admin/commerce/customer-part-numbers/' . $mine->id() . '/edit');
    $this->submitForm(['part_number[0][value]' => 'AB-100-B'], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals($own_list);

    $this->drupalGet('/admin/commerce/customer-part-numbers/' . $mine->id() . '/delete');
    $this->assertStringEndsWith($own_list, $this->getSession()->getPage()->findLink('Cancel')->getAttribute('href'));
    $this->submitForm([], 'Delete');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals($own_list);
    $this->assertSession()->elementTextNotContains('css', 'table', 'AB-100-B');
  }

  /**
   * Tests a customer's own import and export.
   */
  public function testOwnImportAndExport(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $this->createProduct('Secret', ['S-100'], FALSE);
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $this->createPartNumber($northwind, 'H-100', 'NW-100');
    $this->drupalLogin($acme);

    $path = \Drupal::service('file_system')->getTempDirectory() . '/own.csv';
    file_put_contents($path, "customer,part_number,sku\r\n{$northwind->id()},AB-100,H-100\r\n{$northwind->id()},AB-200,S-100\r\n");
    $this->drupalGet('/user/' . $acme->id() . '/part-numbers/import');
    $this->assertSession()->fieldNotExists('customer_identifier');
    $this->submitForm(['files[csv]' => $path], 'Import');
    $this->assertSession()->addressEquals('/part-numbers/import-report');
    $this->assertSession()->pageTextContains('There is no product with the SKU S-100.');
    $page = $this->getSession()->getPage();
    $this->assertStringEndsWith('/user/' . $acme->id() . '/part-numbers/import', $page->findLink('Import another file')->getAttribute('href'));
    $this->assertStringEndsWith('/user/' . $acme->id() . '/part-numbers', $page->findLink('Back to the part number list')->getAttribute('href'));
    $owners = [];
    foreach (CustomerPartNumber::loadMultiple() as $mapping) {
      $owners[$mapping->getPartNumber()] = $mapping->getPartNumberOwner()->key();
    }
    // The customer column was ignored: the row went to Acme.
    $this->assertSame(['NW-100' => 'user:' . $northwind->id(), 'AB-100' => 'user:' . $acme->id()], $owners);

    $this->drupalGet('/user/' . $acme->id() . '/part-numbers/export');
    $this->submitForm(['delimiter' => 'semicolon'], 'Export');
    $this->assertSession()->addressMatches('#^/part-numbers/export/[A-Za-z0-9_-]{32}$#');
    $this->assertSession()->pageTextContains('Your file with 1 part number is ready.');
    $download = $this->getSession()->getPage()->findLink('Download the CSV file')->getAttribute('href');
    $this->clickLink('Back to the part number list');
    $this->assertSession()->addressEquals('/user/' . $acme->id() . '/part-numbers');

    // The download link is useless to anyone else.
    $this->drupalLogin($northwind);
    $this->drupalGet($download);
    $this->assertSession()->statusCodeEquals(404);

    $this->drupalLogin($acme);
    // Logging in again starts a new session; the export belongs to the user,
    // so it is still there.
    $this->drupalGet($download);
    $this->assertSession()->statusCodeEquals(200);
    // The driver's raw body: the page's getContent() trims the last line break.
    $this->assertSame("\xEF\xBB\xBFpart_number;sku;description\r\nAB-100;H-100;\r\n", $this->getSession()->getDriver()->getContent());
  }

}
