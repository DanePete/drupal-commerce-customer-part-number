<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Functional;

use Drupal\commerce_customer_part_number\Drush\Commands\CustomerPartNumberCommands;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands an ERP sync or a support engineer would run.
 */
#[CoversClass(CustomerPartNumberCommands::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class DrushCommandsTest extends CustomerPartNumberBrowserTestBase {

  use DrushTestTrait;

  /**
   * Tests import, lookup and export, with their exit codes.
   */
  public function testCommands(): void {
    $this->createProduct('Hinge', ['H-100', 'H-200']);
    $acme = $this->createCustomer();
    $directory = $this->siteDirectory . '/drush-test';
    mkdir($directory, 0775, TRUE);
    $file = $directory . '/parts.csv';
    file_put_contents($file, "customer,part_number,sku,description\r\n{$acme->getEmail()},AB-100,H-100,Left\r\n{$acme->getEmail()},AB-200,NOPE,\r\n");

    // A row error makes the command fail, after importing the good rows.
    $this->drush('commerce-customer-part-number:import', [$file], ['customer-identifier' => 'mail'], NULL, NULL, 1);
    $this->assertStringContainsString('Row 3 (AB-200, NOPE): There is no product with the SKU NOPE.', $this->getErrorOutput());
    $this->assertStringContainsString('Imported: 1 created, 0 updated, 0 unchanged, 0 skipped, 1 failed.', $this->getErrorOutput());
    $this->assertCount(1, CustomerPartNumber::loadMultiple());

    // A clean dry run succeeds and saves nothing.
    file_put_contents($file, "part_number,sku\r\nAB-300,H-200\r\n");
    $this->drush('ccpn-import', [$file], [
      'customer' => $acme->getEmail(),
      'customer-identifier' => 'mail',
      'dry-run' => NULL,
    ]);
    $this->assertStringContainsString('Checked (nothing saved): 1 created', $this->getErrorOutput());
    \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number')->resetCache();
    $this->assertCount(1, CustomerPartNumber::loadMultiple());

    // Bad options fail fast.
    $this->drush('ccpn-import', [$file], ['customer' => 'nobody@example.test', 'customer-identifier' => 'mail'], NULL, NULL, 1);
    $this->assertStringContainsString('No user matches nobody@example.test.', $this->getErrorOutput());
    $this->drush('ccpn-import', [$directory . '/missing.csv'], [], NULL, NULL, 1);
    $this->drush('ccpn-import', [$file], ['delimiter' => 'pipe'], NULL, NULL, 1);

    $this->drush('ccpn-lookup', [$acme->getAccountName(), 'ab-100'], [
      'customer-identifier' => 'name',
      'format' => 'json',
    ]);
    $this->assertSame([
      [
        'part_number' => 'AB-100',
        'sku' => 'H-100',
        'product' => 'Hinge H-100',
        'description' => 'Left',
      ],
    ], $this->getOutputFromJSON());
    $this->drush('ccpn-lookup', [(string) $acme->id(), 'AB-999'], [], NULL, NULL, 1);

    $export = $directory . '/export.csv';
    $this->drush('commerce-customer-part-number:export', [$export], ['customer-identifier' => 'mail']);
    $this->assertStringContainsString('Wrote 1 part number to', $this->getErrorOutput());
    $this->assertSame("\xEF\xBB\xBFcustomer_type,customer,part_number,sku,description\r\nuser,{$acme->getEmail()},AB-100,H-100,Left\r\n", file_get_contents($export));

    // The summary reaches the operator on Drush 13 and 14 alike; Drush 14's
    // logger refuses a "success" level and fails the command after the work.
    $this->drush('ccpn-rebuild-keys');
    $this->assertStringContainsString('Every part number follows the current matching rules.', $this->getErrorOutput());
  }

}
