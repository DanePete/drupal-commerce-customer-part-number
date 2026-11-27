<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\commerce_customer_part_number\Export\ExportOptions;
use Drupal\commerce_customer_part_number\Export\PartNumberExporterInterface;
use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for ERP syncs and support work.
 *
 * Import and export use the same services as the admin UI, so a nightly
 * sync from an ERP gets the same validation, duplicate detection and CSV
 * formula guards as a file uploaded by staff.
 */
final class CustomerPartNumberCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs CustomerPartNumberCommands.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface $importer
   *   The importer.
   * @param \Drupal\commerce_customer_part_number\Export\PartNumberExporterInterface $exporter
   *   The exporter.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   * @param \Drupal\commerce_customer_part_number\KeyRebuilderInterface $keyRebuilder
   *   The key rebuilder.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PartNumberImporterInterface $importer,
    protected PartNumberExporterInterface $exporter,
    protected PartNumberLookupInterface $lookup,
    protected KeyRebuilderInterface $keyRebuilder,
  ) {
    parent::__construct();
  }

  /**
   * Imports customer part numbers from a CSV file.
   *
   * Exits non-zero when any row failed, so a deploy or sync script notices.
   *
   * @param string $file
   *   The CSV file.
   * @param array<string, mixed> $options
   *   The options.
   *
   * @return int
   *   The exit code.
   */
  #[CLI\Command(name: 'commerce-customer-part-number:import', aliases: ['ccpn-import'])]
  #[CLI\Argument(name: 'file', description: 'Path to the CSV file. Columns: part_number, sku, description, customer, customer_type.')]
  #[CLI\Option(name: 'customer', description: 'Import every row for this user (ID, email or name, per --customer-identifier); the customer column is then ignored.')]
  #[CLI\Option(name: 'customer-identifier', description: 'How users are named in the customer column and --customer: id, mail or name.')]
  #[CLI\Option(name: 'mode', description: 'upsert (create and update) or create (leave existing part numbers alone).')]
  #[CLI\Option(name: 'delimiter', description: 'auto (detect from the header row), comma, semicolon, tab or pipe.')]
  #[CLI\Option(name: 'encoding', description: 'The file\'s character encoding, such as Windows-1252 or SJIS-win; auto reads UTF-8, or what a byte order mark announces.')]
  #[CLI\Option(name: 'dry-run', description: 'Validate every row and save nothing.')]
  #[CLI\Usage(name: 'drush ccpn-import parts.csv --customer-identifier=mail', description: 'Import a file whose customer column holds email addresses.')]
  #[CLI\Usage(name: 'drush ccpn-import parts.csv --customer=buyer@example.test --customer-identifier=mail --dry-run', description: "Check one customer's file without saving.")]
  public function import(
    string $file,
    array $options = [
      'customer' => self::REQ,
      'customer-identifier' => 'id',
      'mode' => 'upsert',
      'delimiter' => 'auto',
      'encoding' => 'auto',
      'dry-run' => FALSE,
    ],
  ): int {
    if (!is_file($file) || !is_readable($file)) {
      $this->logger()->error(dt('Cannot read @file.', ['@file' => $file]));
      return self::EXIT_FAILURE;
    }
    $identifier = (string) $options['customer-identifier'];
    $owner = NULL;
    if (!empty($options['customer'])) {
      $owner = $this->findUserOwner((string) $options['customer'], $identifier);
      if (!$owner) {
        $this->logger()->error(dt('No user matches @customer.', ['@customer' => $options['customer']]));
        return self::EXIT_FAILURE;
      }
    }
    try {
      $import_options = new ImportOptions((string) $options['mode'], (bool) $options['dry-run'], $this->delimiter((string) $options['delimiter'], TRUE), $owner, $identifier, NULL, (string) $options['encoding']);
    }
    catch (\InvalidArgumentException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }

    $state = $this->importer->importFile($file, $import_options);
    if (!empty($state['fatal'])) {
      $this->logger()->error((string) $state['fatal']);
      return self::EXIT_FAILURE;
    }
    foreach ($state['errors'] as $error) {
      $this->logger()->warning(dt('Row @row (@part_number, @sku): @message', [
        '@row' => $error['row'],
        '@part_number' => $error['part_number'],
        '@sku' => $error['sku'],
        '@message' => $error['message'],
      ]));
    }
    if ($state['error_total'] > count($state['errors'])) {
      $this->logger()->warning(dt('... and @count more rows with errors.', ['@count' => $state['error_total'] - count($state['errors'])]));
    }
    $counts = $state['counts'];
    // DrushStyle::success(), not the logger: Drush 14 has no "success" log
    // level, and its logger throws after the work is done. DrushStyle writes
    // to stderr on Drush 13 and 14 alike.
    $this->io()->success(dt('@verb: @created created, @updated updated, @unchanged unchanged, @skipped skipped, @failed failed.', [
      '@verb' => $import_options->dryRun ? dt('Checked (nothing saved)') : dt('Imported'),
      '@created' => $counts['created'],
      '@updated' => $counts['updated'],
      '@unchanged' => $counts['unchanged'],
      '@skipped' => $counts['skipped'],
      '@failed' => $counts['failed'],
    ]));
    return $counts['failed'] > 0 ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Exports customer part numbers to a CSV file.
   *
   * @param string $file
   *   The destination file; overwritten.
   * @param array<string, mixed> $options
   *   The options.
   *
   * @return int
   *   The exit code.
   */
  #[CLI\Command(name: 'commerce-customer-part-number:export', aliases: ['ccpn-export'])]
  #[CLI\Argument(name: 'file', description: 'Path of the CSV file to write.')]
  #[CLI\Option(name: 'customer', description: 'Only this user (ID, email or name, per --customer-identifier).')]
  #[CLI\Option(name: 'customer-identifier', description: 'How users are written in the customer column: id, mail or name.')]
  #[CLI\Option(name: 'delimiter', description: 'comma, semicolon, tab or pipe.')]
  #[CLI\Usage(name: 'drush ccpn-export /tmp/parts.csv --customer-identifier=mail', description: "Export every customer's part numbers.")]
  public function export(
    string $file,
    array $options = [
      'customer' => self::REQ,
      'customer-identifier' => 'id',
      'delimiter' => 'comma',
    ],
  ): int {
    $identifier = (string) $options['customer-identifier'];
    $owner = NULL;
    if (!empty($options['customer'])) {
      $owner = $this->findUserOwner((string) $options['customer'], $identifier);
      if (!$owner) {
        $this->logger()->error(dt('No user matches @customer.', ['@customer' => $options['customer']]));
        return self::EXIT_FAILURE;
      }
    }
    try {
      $export_options = new ExportOptions($owner, TRUE, $identifier, $this->delimiter((string) $options['delimiter']));
      $state = $this->exporter->exportFile($file, $export_options);
    }
    catch (\InvalidArgumentException | \RuntimeException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->io()->success($state['written'] === 1
      ? dt('Wrote 1 part number to @file.', ['@file' => $file])
      : dt('Wrote @count part numbers to @file.', ['@count' => $state['written'], '@file' => $file]));
    return self::EXIT_SUCCESS;
  }

  /**
   * Shows which product a customer's part number stands for.
   *
   * @param string $customer
   *   The user (ID, email or name).
   * @param string $part_number
   *   The part number.
   * @param array<string, mixed> $options
   *   The options.
   *
   * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields|int
   *   The match, or an exit code.
   */
  #[CLI\Command(name: 'commerce-customer-part-number:lookup', aliases: ['ccpn-lookup'])]
  #[CLI\Argument(name: 'customer', description: 'The user: ID, email or name, per --customer-identifier.')]
  #[CLI\Argument(name: 'part_number', description: 'The part number, as the customer writes it.')]
  #[CLI\Option(name: 'customer-identifier', description: 'id, mail or name.')]
  #[CLI\FieldLabels(labels: [
    'part_number' => 'Part number',
    'sku' => 'SKU',
    'product' => 'Product',
    'description' => 'Description',
  ])]
  #[CLI\Usage(name: 'drush ccpn-lookup buyer@example.test AB-100 --customer-identifier=mail', description: 'Find the product behind AB-100 for that customer.')]
  public function lookup(
    string $customer,
    string $part_number,
    array $options = [
      'customer-identifier' => 'id',
      'format' => 'table',
    ],
  ): RowsOfFields|int {
    $owner = $this->findUserOwner($customer, (string) $options['customer-identifier']);
    if (!$owner) {
      $this->logger()->error(dt('No user matches @customer.', ['@customer' => $customer]));
      return self::EXIT_FAILURE;
    }
    $mapping = $this->lookup->findByPartNumber($owner, $part_number);
    $variation = $mapping?->getVariation();
    if (!$mapping || !$variation) {
      $this->logger()->warning(dt('That customer has no part number @part_number.', ['@part_number' => $part_number]));
      return self::EXIT_FAILURE;
    }
    return new RowsOfFields([
      [
        'part_number' => $mapping->getPartNumber(),
        'sku' => (string) $variation->getSku(),
        'product' => (string) $variation->label(),
        'description' => $mapping->getDescription(),
      ],
    ]);
  }

  /**
   * Updates every stored part number for the current matching rules.
   *
   * Cron does this by itself after the matching settings change through a
   * config import; this does it at once, for deploy scripts.
   *
   * @return int
   *   The exit code: failure when part numbers conflict.
   */
  #[CLI\Command(name: 'commerce-customer-part-number:rebuild-keys', aliases: ['ccpn-rebuild-keys'])]
  #[CLI\Usage(name: 'drush ccpn-rebuild-keys', description: 'Run after importing changed matching settings.')]
  public function rebuildKeys(): int {
    $done = -1;
    $stalled = 0;
    while (!$this->keyRebuilder->rebuildStep()) {
      $now = $this->keyRebuilder->getProgress()['done'];
      if ($now > $done) {
        $done = $now;
        $stalled = 0;
        continue;
      }
      // No progress: cron or a batch holds the rebuild lock; wait for it.
      if (++$stalled > 300) {
        $this->logger()->error(dt('Another process has been rebuilding part number keys for five minutes; try again later.'));
        return self::EXIT_FAILURE;
      }
      sleep(1);
    }
    $conflicts = $this->keyRebuilder->getConflicts();
    if ($conflicts) {
      $this->logger()->warning(dt('These part numbers match another part number of the same customer under the current rules and keep their old key until one of each pair is changed or deleted (IDs): @ids', ['@ids' => implode(', ', $conflicts)]));
      return self::EXIT_FAILURE;
    }
    $this->io()->success(dt('Every part number follows the current matching rules.'));
    return self::EXIT_SUCCESS;
  }

  /**
   * Finds a user by ID, email address or name.
   *
   * @param string $value
   *   The value.
   * @param string $identifier
   *   How the value names the user: "id", "mail" or "name".
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null
   *   The owner, or NULL when no single user matches.
   */
  protected function findUserOwner(string $value, string $identifier): ?PartNumberOwner {
    $storage = $this->entityTypeManager->getStorage('user');
    if ($identifier === 'id') {
      $users = ctype_digit($value) ? array_filter([$storage->load((int) $value)]) : [];
    }
    elseif (in_array($identifier, ['mail', 'name'], TRUE)) {
      $users = $storage->loadByProperties([$identifier => $value]);
    }
    else {
      return NULL;
    }
    if (count($users) !== 1) {
      return NULL;
    }
    $user = reset($users);
    return (int) $user->id() > 0 ? PartNumberOwner::fromEntity($user) : NULL;
  }

  /**
   * Converts a delimiter name to the character.
   *
   * @param string $name
   *   The delimiter name: "comma", "semicolon", "tab", "pipe", or "auto"
   *   where detection is allowed.
   * @param bool $detect
   *   Whether "auto" is allowed.
   *
   * @return string
   *   The character; '' for "auto".
   *
   * @throws \InvalidArgumentException
   *   For an unknown name.
   */
  protected function delimiter(string $name, bool $detect = FALSE): string {
    return match (TRUE) {
      $detect && $name === 'auto' => '',
      in_array($name, ['comma', ','], TRUE) => ',',
      in_array($name, ['semicolon', ';'], TRUE) => ';',
      in_array($name, ['tab', "\t"], TRUE) => "\t",
      in_array($name, ['pipe', '|'], TRUE) => '|',
      default => throw new \InvalidArgumentException($detect ? dt('The delimiter must be auto, comma, semicolon, tab or pipe.') : dt('The delimiter must be comma, semicolon, tab or pipe.')),
    };
  }

}
