<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\Csv\CsvReader;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Export\ExportOptions;
use Drupal\commerce_customer_part_number\Export\PartNumberExporter;
use Drupal\commerce_customer_part_number\Export\PartNumberExporterInterface;
use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Import\PartNumberImporter;
use Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface;
use Drupal\commerce_customer_part_number\Import\SeenRows;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Drupal\commerce_customer_part_number_test\EventSubscriber\TestSubscriber;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests CSV import and export: validation report, chunking, safety.
 *
 * Made-up test data words, for the spell checker:
 * cspell:ignore CROU ÉCROU Écrou oreilles tsku
 * (that line lists them).
 */
#[CoversClass(PartNumberImporter::class)]
#[CoversClass(PartNumberExporter::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class ImportExportTest extends CustomerPartNumberKernelTestBase {

  /**
   * Modules to enable.
   *
   * @var string[]
   */
  protected static $modules = [
    'entity_test',
    'commerce_customer_part_number_test',
  ];

  /**
   * A customer.
   */
  protected UserInterface $acme;

  /**
   * Another customer.
   */
  protected UserInterface $northwind;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->acme = $this->createUser(['view commerce_product'], 'acme', FALSE, ['mail' => 'buyer@acme.example.test']);
    $this->northwind = $this->createUser(['view commerce_product'], 'northwind', FALSE, ['mail' => 'buyer@northwind.example.test']);
    foreach (['W-100', 'W-200', 'W-300', 'W-400'] as $sku) {
      $this->createVariation($sku);
    }
    $this->createVariation('HIDDEN-1', FALSE);
  }

  /**
   * Tests the rows remembered for duplicate detection: scoped and cleaned up.
   */
  public function testSeenRowsAreScopedAndPurged(): void {
    $seen = $this->container->get(SeenRows::class);
    $run = $seen->newRun();
    $other = $seen->newRun();
    $first = $seen->hash('user:1' . "\0n" . 'AB-100');
    $second = $seen->hash('user:1' . "\0v" . '5');
    $this->assertSame(32, strlen($first));
    $this->assertNotSame($first, $second);
    $this->assertSame([], $seen->find($run, [$first, $second]));
    $seen->add($run, [$first, $second], 7);
    $this->assertSame([$first => 7, $second => 7], $seen->find($run, [$first, $second]));
    $this->assertSame([$second => 7], $seen->find($run, [$second, $seen->hash('unrelated')]));
    // Another import run never sees this run's rows.
    $this->assertSame([], $seen->find($other, [$first, $second]));

    // Rows of an import that never finished go on cron; fresh ones stay.
    $seen->add($other, [$first], 3);
    \Drupal::database()->update(SeenRows::TABLE)->fields(['created' => 1])->condition('run_id', $run)->execute();
    $this->assertSame(2, $seen->purgeStale());
    $this->assertSame([], $seen->find($run, [$first, $second]));
    $this->assertSame([$first => 3], $seen->find($other, [$first]));
    $seen->purge($other);
    $this->assertSame([], $seen->find($other, [$first]));
  }

  /**
   * Tests a finished import leaves nothing in the table, even when it fails.
   */
  public function testImportLeavesNoSeenRows(): void {
    $importer = $this->container->get(PartNumberImporterInterface::class);
    $options = new ImportOptions(owner: $this->ownerOf($this->acme));
    $state = $importer->importFile($this->file("part_number,sku\r\nAB-1,W-100\r\nAB-2,W-200\r\nab-1,W-300\r\nAB-3,W-100\r\n"), $options);
    $this->assertSame(2, $state['counts']['created']);
    $this->assertSame(2, $state['counts']['failed']);
    $this->assertStringContainsString('appears more than once', (string) $state['errors'][0]['message']);
    $this->assertStringContainsString('(first on row 2)', (string) $state['errors'][0]['message']);
    $this->assertStringContainsString('(first on row 2)', (string) $state['errors'][1]['message']);
    $this->assertSame(0, (int) \Drupal::database()->select(SeenRows::TABLE)->countQuery()->execute()->fetchField());

    // A file refused for its header leaves nothing either.
    $importer->importFile($this->file("only,wrong\r\nx,y\r\n"), $options);
    $this->assertSame(0, (int) \Drupal::database()->select(SeenRows::TABLE)->countQuery()->execute()->fetchField());
  }

  /**
   * Writes a CSV file.
   *
   * @param string $contents
   *   The contents.
   *
   * @return string
   *   The file path.
   */
  protected function file(string $contents): string {
    $path = \Drupal::service('file_system')->getTempDirectory() . '/' . $this->randomMachineName() . '.csv';
    file_put_contents($path, $contents);
    return $path;
  }

  /**
   * Runs an import.
   *
   * @param string $contents
   *   The CSV.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   *
   * @return array<string, mixed>
   *   The final state.
   */
  protected function import(string $contents, ImportOptions $options): array {
    return $this->container->get(PartNumberImporterInterface::class)->importFile($this->file($contents), $options);
  }

  /**
   * Lists every stored part number as "owner|number|sku|description".
   *
   * @return string[]
   *   The rows, sorted.
   */
  protected function stored(): array {
    $rows = [];
    foreach (CustomerPartNumber::loadMultiple() as $mapping) {
      $rows[] = $mapping->getPartNumberOwner()->key() . '|' . $mapping->getPartNumber() . '|' . $mapping->getVariation()->getSku() . '|' . $mapping->getDescription();
    }
    sort($rows);
    return $rows;
  }

  /**
   * Tests an administrator import with customers named by email.
   */
  public function testAdminImportCreatesAndUpdates(): void {
    $csv = "Customer,Part Number,SKU,Description\r\n"
      . "buyer@acme.example.test,AB-100,W-100,Blue\r\n"
      . "buyer@northwind.example.test,NW-100,W-100,\"Comma, and \"\"quotes\"\"\"\r\n"
      . "buyer@acme.example.test,AB-200,W-200,\"Line one\nline two\"\r\n";
    $state = $this->import($csv, new ImportOptions(customerIdentifier: 'mail'));
    $this->assertNull($state['fatal']);
    $this->assertSame(['created' => 3, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0], $state['counts']);
    $a = 'user:' . $this->acme->id();
    $n = 'user:' . $this->northwind->id();
    $this->assertSame([
      "$a|AB-100|W-100|Blue",
      "$a|AB-200|W-200|Line one\nline two",
      "$n|NW-100|W-100|Comma, and \"quotes\"",
    ], $this->stored());

    // Same file again: nothing changes. Then an update moves AB-100.
    $state = $this->import($csv, new ImportOptions(customerIdentifier: 'mail'));
    $this->assertSame(3, $state['counts']['unchanged']);
    $state = $this->import("customer,part_number,sku\r\nbuyer@acme.example.test,ab-100,W-300\r\n", new ImportOptions(customerIdentifier: 'mail'));
    $this->assertSame(1, $state['counts']['updated']);
    // Without a description column the description is kept; the spelling
    // in the file wins.
    $this->assertContains("$a|ab-100|W-300|Blue", $this->stored());

    // "Leave existing" skips it instead.
    $state = $this->import("customer,part_number,sku,description\r\nbuyer@acme.example.test,AB-100,W-400,\r\n", new ImportOptions(mode: ImportOptions::MODE_CREATE, customerIdentifier: 'mail'));
    $this->assertSame(1, $state['counts']['skipped']);
    $this->assertContains("$a|ab-100|W-300|Blue", $this->stored());
  }

  /**
   * Tests that every kind of bad row is reported with its row number.
   */
  public function testValidationReport(): void {
    $this->createPartNumber($this->acme, $this->variationBySku('W-400'), 'AB-400');
    $csv = implode("\r\n", [
      'customer,part_number,sku',
      // Row 2: fine.
      'acme,AB-100,W-100',
      // Row 3: empty part number.
      'acme,,W-100',
      // Row 4: empty SKU.
      'acme,AB-101,',
      // Row 5: unknown SKU.
      'acme,AB-102,NO-SUCH',
      // Row 6: unknown customer.
      'nobody,AB-103,W-200',
      // Row 7: duplicate part number in the file.
      'acme,ab-100,W-200',
      // Row 8: duplicate SKU in the file.
      'acme,AB-104,W-100',
      // Row 9: the SKU already has another number in the store.
      'acme,AB-105,W-400',
      // Row 10: control character.
      "acme,\"AB\x07106\",W-300",
      // Row 11: empty customer.
      ',AB-107,W-300',
      // Row 12: unknown customer type.
      'acme,AB-108,W-300,',
    ]) . "\r\n";
    // Give row 12 a customer_type column value through a wider header.
    $csv = str_replace('customer,part_number,sku', 'customer,part_number,sku,customer_type', $csv);
    $csv = str_replace("acme,AB-108,W-300,\r\n", "acme,AB-108,W-300,widget\r\n", $csv);
    $state = $this->import($csv, new ImportOptions(customerIdentifier: 'name'));

    $this->assertSame(1, $state['counts']['created']);
    $this->assertSame(10, $state['counts']['failed']);
    $this->assertSame(10, $state['error_total']);
    $messages = [];
    foreach ($state['errors'] as $error) {
      $messages[$error['row']] = $error['message'];
    }
    $this->assertSame('The part number is empty.', $messages[3]);
    $this->assertSame('The SKU is empty.', $messages[4]);
    $this->assertSame('There is no product with the SKU NO-SUCH.', $messages[5]);
    $this->assertSame('There is no customer "nobody".', $messages[6]);
    $this->assertSame('The part number ab-100 appears more than once for this customer (first on row 2).', $messages[7]);
    $this->assertSame('The SKU W-100 appears more than once for this customer (first on row 2).', $messages[8]);
    $this->assertStringContainsString('already has the part number AB-400', $messages[9]);
    $this->assertSame('The part number contains control characters.', $messages[10]);
    $this->assertSame('The customer is empty.', $messages[11]);
    $this->assertSame('Unknown customer type "widget".', $messages[12]);
    $this->assertCount(2, CustomerPartNumber::loadMultiple());
  }

  /**
   * Tests files in other encodings and with other delimiters.
   */
  public function testEncodingsAndDelimiters(): void {
    // As saved by a spreadsheet in Western Europe: Windows-1252, semicolons.
    $csv = mb_convert_encoding("customer;part_number;sku;description\r\nacme;ÉCROU-1;W-100;Écrou à oreilles\r\n", 'Windows-1252', 'UTF-8');
    $state = $this->import($csv, new ImportOptions(customerIdentifier: 'name'));
    $this->assertStringContainsString('The file is not UTF-8 text.', (string) $state['fatal']);
    $this->assertSame([], $this->stored());
    $state = $this->import($csv, new ImportOptions(customerIdentifier: 'name', encoding: 'Windows-1252'));
    $this->assertNull($state['fatal']);
    $this->assertSame(';', $state['delimiter']);
    $this->assertSame(1, $state['counts']['created']);
    $this->assertSame(['user:' . $this->acme->id() . '|ÉCROU-1|W-100|Écrou à oreilles'], $this->stored());

    // Excel's "Unicode text": UTF-16LE with a byte order mark and tabs. The
    // byte order mark wins over an encoding chosen by mistake.
    $csv = "\xFF\xFE" . mb_convert_encoding("customer\tpart_number\tsku\r\nacme\t部品-1\tW-200\r\n", 'UTF-16LE', 'UTF-8');
    $state = $this->import($csv, new ImportOptions(customerIdentifier: 'name', encoding: 'Windows-1252'));
    $this->assertSame('UTF-16LE', $state['encoding']);
    $this->assertSame("\t", $state['delimiter']);
    $this->assertSame(1, $state['counts']['created']);

    // Vertical bars, detected; the comma stays part of the number.
    $state = $this->import("customer|part_number|sku\r\nacme|AB,7|W-300\r\n", new ImportOptions(customerIdentifier: 'name'));
    $this->assertSame('|', $state['delimiter']);
    $this->assertSame(1, $state['counts']['created']);
    $this->assertContains('user:' . $this->acme->id() . '|AB,7|W-300|', $this->stored());

    // A delimiter given explicitly is used as given.
    $state = $this->import("customer,part_number,sku\r\nacme,AB-8,W-400\r\n", new ImportOptions(customerIdentifier: 'name', delimiter: ';'));
    $this->assertStringContainsString('missing', (string) $state['fatal']);

    // Bytes that are not valid in the chosen encoding.
    $state = $this->import("customer,part_number,sku\r\nacme,AB-\x81,W-400\r\n", new ImportOptions(customerIdentifier: 'name', encoding: 'SJIS-win'));
    $this->assertSame('The file is not valid SJIS-win text. Choose its character encoding and import it again.', (string) $state['fatal']);

    // No converted copy is left behind.
    $directory = \Drupal::service('file_system')->realpath(\Drupal::service(TransferStorage::class)->getDirectory());
    $this->assertSame([], glob($directory . '/import-*') ?: []);
  }

  /**
   * Tests a dry run: everything checked, nothing saved.
   */
  public function testDryRun(): void {
    $csv = "customer,part_number,sku\r\n{$this->acme->id()},AB-100,W-100\r\n{$this->acme->id()},AB-100,W-200\r\n";
    $state = $this->import($csv, new ImportOptions(dryRun: TRUE));
    $this->assertSame(1, $state['counts']['created']);
    $this->assertSame(1, $state['counts']['failed']);
    $this->assertSame([], $this->stored());
  }

  /**
   * Tests file-level problems that stop an import before it writes.
   */
  public function testFatalProblems(): void {
    $importer = $this->container->get(PartNumberImporterInterface::class);
    $state = $importer->importFile($this->file(''), new ImportOptions());
    $this->assertSame('The file is empty.', $state['fatal']);

    $state = $this->import("part number,sku\r\nAB-1,W-100\r\n", new ImportOptions());
    $this->assertSame('The first row must name the columns; this column is missing: customer.', $state['fatal']);
    $state = $this->import("customer\r\n1\r\n", new ImportOptions());
    $this->assertSame('The first row must name the columns; these columns are missing: part_number, sku.', $state['fatal']);

    $this->config('commerce_customer_part_number.settings')->set('import_max_rows', 2)->save();
    $state = $this->import("customer,part_number,sku\r\n1,A,W-100\r\n1,B,W-200\r\n1,C,W-300\r\n", new ImportOptions());
    $this->assertStringContainsString('more than 2 rows', $state['fatal']);
    $this->assertSame([], $this->stored(), 'An oversized file writes nothing.');

    $state = $importer->importFile('/no/such/file.csv', new ImportOptions());
    $this->assertSame('The file could not be read.', $state['fatal']);
  }

  /**
   * Tests UTF-8 files: byte order mark, explicit delimiters, bad bytes.
   */
  public function testUtf8Files(): void {
    $owner = $this->ownerOf($this->acme);
    // UTF-8 byte order mark, semicolons, accented text.
    $state = $this->import("\xEF\xBB\xBFpart_number;sku;description\r\nÉCROU-1;W-100;Écrou à oreilles\r\n", new ImportOptions(delimiter: ';', owner: $owner));
    $this->assertSame(1, $state['counts']['created']);
    // Tabs.
    $state = $this->import("part_number\tsku\nAB-2\tW-200\n", new ImportOptions(delimiter: "\t", owner: $owner));
    $this->assertSame(1, $state['counts']['created']);
    // A file that is not UTF-8 is refused as a whole, before any row is
    // written, with advice.
    $state = $this->import("part_number,sku\r\n\xC9CROU-3,W-300\r\nAB-4,W-400\r\n", new ImportOptions(owner: $owner));
    $this->assertStringContainsString('Choose its character encoding', (string) $state['fatal']);
    $this->assertSame(0, $state['counts']['created']);
    // So is one declared UTF-8 that is not.
    $state = $this->import("part_number,sku\r\n\xC9CROU-3,W-300\r\n", new ImportOptions(owner: $owner, encoding: 'UTF-8'));
    $this->assertSame('The file is not valid UTF-8 text. Choose its character encoding and import it again.', (string) $state['fatal']);
    $this->assertContains('user:' . $this->acme->id() . '|ÉCROU-1|W-100|Écrou à oreilles', $this->stored());
    $this->assertCount(2, $this->stored());
  }

  /**
   * Tests processing in small chunks gives the same result as one pass.
   */
  public function testChunkedProcessing(): void {
    $importer = $this->container->get(PartNumberImporterInterface::class);
    $lines = ["customer,part_number,sku"];
    foreach (['W-100', 'W-200', 'W-300', 'W-400'] as $index => $sku) {
      $lines[] = $this->acme->id() . ",\"AB, $index\",$sku";
    }
    // A duplicate across chunk boundaries is still caught.
    $lines[] = $this->acme->id() . ',"ab,  0",W-100';
    $path = $this->file(implode("\r\n", $lines) . "\r\n");
    $options = new ImportOptions();
    $state = $importer->start($path, $options);
    $this->assertSame(5, $state['total']);
    $calls = 0;
    while (!$state['finished']) {
      $state = $importer->processChunk($path, $options, $state, 2);
      $calls++;
    }
    $this->assertSame(3, $calls);
    $this->assertSame(4, $state['counts']['created']);
    $this->assertSame(1, $state['counts']['failed']);
    $this->assertSame(6, $state['errors'][0]['row']);
    $this->assertStringContainsString('first on row 2', $state['errors'][0]['message']);
  }

  /**
   * Tests a customer's own import: owner fixed, hidden products unknown.
   */
  public function testSelfServiceImport(): void {
    $owner = $this->ownerOf($this->acme);
    $options = new ImportOptions(owner: $owner, accountId: (int) $this->acme->id());
    // The customer column cannot redirect rows to another customer.
    $csv = "customer,part_number,sku\r\n{$this->northwind->id()},AB-100,W-100\r\n{$this->northwind->id()},AB-101,HIDDEN-1\r\n";
    $state = $this->import($csv, $options);
    $this->assertSame(1, $state['counts']['created']);
    $this->assertSame(['user:' . $this->acme->id() . '|AB-100|W-100|'], $this->stored());
    // An unpublished product reads exactly like a missing one.
    $this->assertSame('There is no product with the SKU HIDDEN-1.', $state['errors'][0]['message']);

    // An administrator importing for the same customer may map it.
    $state = $this->import("part_number,sku\r\nAB-101,HIDDEN-1\r\n", new ImportOptions(owner: $owner));
    $this->assertSame(1, $state['counts']['created']);
  }

  /**
   * Tests CSV formula injection guards, out and back in.
   */
  public function testFormulaInjectionRoundTrip(): void {
    $this->createPartNumber($this->acme, $this->variationBySku('W-100'), '=HYPERLINK("http://example.test")', '+SUM(A1)');
    $this->createPartNumber($this->acme, $this->variationBySku('W-200'), '-12', '@cmd');
    $this->createPartNumber($this->acme, $this->variationBySku('W-300'), "'quoted", 'plain');
    $before = $this->stored();

    $path = \Drupal::service('file_system')->getTempDirectory() . '/export.csv';
    $state = $this->container->get(PartNumberExporterInterface::class)->exportFile($path, new ExportOptions(customerIdentifier: 'mail'));
    $this->assertSame(3, $state['written']);
    $contents = file_get_contents($path);
    $this->assertStringStartsWith("\xEF\xBB\xBFcustomer_type,customer,part_number,sku,description\r\n", $contents);
    $this->assertStringContainsString("user,buyer@acme.example.test,\"'=HYPERLINK(\"\"http://example.test\"\")\",W-100,'+SUM(A1)\r\n", $contents);
    $this->assertStringContainsString("user,buyer@acme.example.test,'-12,W-200,'@cmd\r\n", $contents);
    // A genuine leading apostrophe is left alone.
    $this->assertStringContainsString("user,buyer@acme.example.test,'quoted,W-300,plain\r\n", $contents);
    // No cell starts with a formula trigger.
    foreach (CsvReader::read($path, 0, 100)['records'] as $record) {
      foreach ($record as $cell) {
        $this->assertDoesNotMatchRegularExpression('/^[=+\-@\t\r]/', $cell);
      }
    }

    // Importing the export back changes nothing.
    foreach (CustomerPartNumber::loadMultiple() as $mapping) {
      $mapping->delete();
    }
    $state = $this->container->get(PartNumberImporterInterface::class)->importFile($path, new ImportOptions(customerIdentifier: 'mail'));
    $this->assertSame(3, $state['counts']['created'], print_r($state['errors'], TRUE));
    $this->assertSame($before, $this->stored());
  }

  /**
   * Tests a customer's own export and chunked exports.
   */
  public function testExportScopes(): void {
    foreach (['W-100', 'W-200', 'W-300'] as $index => $sku) {
      $this->createPartNumber($this->acme, $this->variationBySku($sku), "AB-$index");
    }
    $this->createPartNumber($this->northwind, $this->variationBySku('W-100'), 'NW-1');
    $exporter = $this->container->get(PartNumberExporterInterface::class);

    $path = \Drupal::service('file_system')->getTempDirectory() . '/own.csv';
    $options = new ExportOptions(owner: $this->ownerOf($this->acme), includeCustomer: FALSE, delimiter: ';');
    $state = $exporter->start($path, $options);
    $this->assertSame(3, $state['total']);
    $calls = 0;
    while (!$state['finished']) {
      $state = $exporter->processChunk($path, $options, $state, 2);
      $calls++;
    }
    $this->assertSame(2, $calls);
    $this->assertSame("\xEF\xBB\xBFpart_number;sku;description\r\nAB-0;W-100;\r\nAB-1;W-200;\r\nAB-2;W-300;\r\n", file_get_contents($path));

    // A part number whose variation was deleted outside the entity API (no
    // cleanup ran) is left out rather than exported half empty.
    \Drupal::database()->update('commerce_customer_part_number')->fields(['variation' => 99999])->condition('part_number', 'NW-1')->execute();
    \Drupal::entityTypeManager()->getStorage('commerce_customer_part_number')->resetCache();
    $state = $exporter->exportFile($path, new ExportOptions(owner: $this->ownerOf($this->northwind)));
    $this->assertSame(0, $state['written']);
  }

  /**
   * Tests the import events: mapping a heading, rewriting and rejecting.
   */
  public function testImportRowEvent(): void {
    \Drupal::state()->set(TestSubscriber::STATE, TRUE);
    $owner = $this->ownerOf($this->acme);
    $state = $this->import("buyer_item,sku\r\nERP:CP-1,W-100\r\nCP-2,REJECT-ME\r\n", new ImportOptions(owner: $owner));
    $this->assertSame(1, $state['counts']['created']);
    $this->assertSame('Rejected by the test subscriber.', $state['errors'][0]['message']);
    $this->assertNotNull($this->container->get(PartNumberLookupInterface::class)->findByPartNumber($owner, 'cp-1'));
  }

}
