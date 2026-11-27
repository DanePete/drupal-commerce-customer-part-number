<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Import;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\Csv\CsvCell;
use Drupal\commerce_customer_part_number\Csv\CsvEncoding;
use Drupal\commerce_customer_part_number\Csv\CsvReader;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Event\CustomerPartNumberEvents;
use Drupal\commerce_customer_part_number\Event\ImportHeaderEvent;
use Drupal\commerce_customer_part_number\Event\ImportRowEvent;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Drupal\Core\File\FileSystemInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\ProductVariationStorageInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Default CSV importer.
 *
 * Rows are validated through the entity's own constraints, so an import can
 * never store what the edit form would refuse. Duplicates inside one file
 * are caught with hashes kept in a table (see SeenRows), so the batch state
 * stays small even for the largest file the row limit allows.
 */
class PartNumberImporter implements PartNumberImporterInterface {

  use StringTranslationTrait;

  /**
   * Accepted headings for each column, after normalization.
   */
  protected const COLUMN_ALIASES = [
    'part_number' => ['part_number', 'customer_part_number', 'cpn'],
    'sku' => ['sku', 'product_sku', 'variation_sku'],
    'description' => ['description', 'part_number_description'],
    'customer' => ['customer'],
    'customer_type' => ['customer_type'],
  ];

  /**
   * Owners found by the "customer" column, keyed by type, identifier, value.
   *
   * @var array<string, \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|\Drupal\Core\StringTranslation\TranslatableMarkup>
   */
  protected array $ownerCache = [];

  /**
   * The importing account of a self-service import.
   */
  protected ?UserInterface $account = NULL;

  /**
   * Constructs a PartNumberImporter.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   * @param \Drupal\commerce_customer_part_number\PartNumberNormalizerInterface $normalizer
   *   The normalizer.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferStorage $transferStorage
   *   Where files converted to UTF-8 are kept while importing.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   * @param \Drupal\commerce_customer_part_number\Import\SeenRows $seenRows
   *   Where duplicates inside one file are tracked.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ChainOwnerResolverInterface $ownerResolver,
    protected PartNumberLookupInterface $lookup,
    protected PartNumberNormalizerInterface $normalizer,
    protected EventDispatcherInterface $eventDispatcher,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
    protected TransferStorage $transferStorage,
    protected FileSystemInterface $fileSystem,
    protected SeenRows $seenRows,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function start(string $uri, ImportOptions $options): array {
    $state = [
      'offset' => 0,
      // A UTF-8 copy of the file, when it had to be converted.
      'uri' => NULL,
      'encoding' => NULL,
      'delimiter' => $options->delimiter,
      'row' => 0,
      'total' => 0,
      'columns' => NULL,
      'counts' => [
        'created' => 0,
        'updated' => 0,
        'unchanged' => 0,
        'skipped' => 0,
        'failed' => 0,
      ],
      'errors' => [],
      'error_total' => 0,
      // Rows already seen live in a table, keyed by this ID (see SeenRows).
      'run' => $this->seenRows->newRun(),
      'dry_run' => $options->dryRun,
      'finished' => FALSE,
      'fatal' => NULL,
    ];
    if (!is_file($uri) || !is_readable($uri)) {
      return ['finished' => TRUE, 'fatal' => (string) $this->t('The file could not be read.')] + $state;
    }
    $fatal = $this->prepareFile($uri, $options, $state);
    if ($fatal !== NULL) {
      $this->finishFile($state);
      return ['finished' => TRUE, 'fatal' => (string) $fatal] + $state;
    }
    $file = $state['uri'] ?? $uri;
    $state['delimiter'] = $options->delimiter !== '' ? $options->delimiter : $this->detectDelimiter($file);
    $max = max(1, (int) $this->configFactory->get('commerce_customer_part_number.settings')->get('import_max_rows'));
    // Counting first means an oversized file is refused before anything is
    // written, rather than half imported.
    $records = CsvReader::count($file, $max + 2, $state['delimiter']);
    if ($records === 0) {
      $this->finishFile($state);
      return ['finished' => TRUE, 'fatal' => (string) $this->t('The file is empty.')] + $state;
    }
    $state['total'] = $records - 1;
    if ($state['total'] > $max) {
      $state['finished'] = TRUE;
      $state['fatal'] = (string) $this->t('The file has more than @max rows, the most one import accepts. Split it into smaller files.', ['@max' => $max]);
      $this->finishFile($state);
    }
    return $state;
  }

  /**
   * Makes sure the file to read is UTF-8, converting it when needed.
   *
   * @param string $uri
   *   The uploaded file.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   * @param array<string, mixed> $state
   *   The state; gets "uri" when a converted copy is read instead, and
   *   "encoding".
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   Why the file cannot be imported, or NULL.
   */
  protected function prepareFile(string $uri, ImportOptions $options, array &$state): ?TranslatableMarkup {
    $bom = CsvEncoding::detectBom($uri);
    $encoding = $bom['encoding'] ?? ($options->encoding === 'auto' ? 'UTF-8' : $options->encoding);
    $state['encoding'] = $encoding;
    if (strtoupper($encoding) === 'UTF-8') {
      // The reader skips a UTF-8 byte order mark itself.
      if (!CsvEncoding::isUtf8($uri, $bom['length'] ?? 0)) {
        return $options->encoding === 'auto'
          ? $this->t('The file is not UTF-8 text. Choose its character encoding and import it again; a CSV file saved by Excel on Windows is often Windows-1252.')
          : $this->t('The file is not valid UTF-8 text. Choose its character encoding and import it again.');
      }
      return NULL;
    }
    try {
      $converted = $this->transferStorage->newFileUri('import');
      $state['uri'] = $converted;
      CsvEncoding::convert($uri, $converted, $encoding, $bom['length'] ?? 0);
    }
    catch (\UnexpectedValueException) {
      return $this->t('The file is not valid @encoding text. Choose its character encoding and import it again.', ['@encoding' => $encoding]);
    }
    catch (\RuntimeException) {
      return $this->t('The file could not be converted to UTF-8: the private or temporary directory is not writable.');
    }
    return NULL;
  }

  /**
   * Ends a run.
   *
   * Deletes the converted copy of a file, if one was made, and the rows
   * remembered for duplicate detection.
   *
   * @param array<string, mixed> $state
   *   The state.
   */
  protected function finishFile(array &$state): void {
    if (!empty($state['run'])) {
      $this->seenRows->purge((string) $state['run']);
    }
    if (!empty($state['uri'])) {
      $this->fileSystem->delete((string) $state['uri']);
      $state['uri'] = NULL;
    }
  }

  /**
   * Detects the delimiter from the header row.
   *
   * Picks the delimiter that splits the header into the most known column
   * names, then the one that splits it into the most columns.
   *
   * @param string $uri
   *   The UTF-8 file.
   *
   * @return string
   *   The delimiter.
   */
  protected function detectDelimiter(string $uri): string {
    $best = ',';
    $best_score = [-1, -1];
    foreach ([',', ';', "\t", '|'] as $delimiter) {
      $header = CsvReader::read($uri, 0, 1, $delimiter)['records'][0] ?? [];
      $known = array_intersect_key($this->mapHeader($header), static::COLUMN_ALIASES);
      $score = [count($known), count($header)];
      if ($score > $best_score) {
        $best = $delimiter;
        $best_score = $score;
      }
    }
    return $best;
  }

  /**
   * {@inheritdoc}
   */
  public function processChunk(string $uri, ImportOptions $options, array $state, int $limit = 100): array {
    if (!empty($state['finished'])) {
      // Stopped from outside (see TransferBatch); drop the converted copy.
      $this->finishFile($state);
      return $state;
    }
    $read = CsvReader::read((string) ($state['uri'] ?? $uri), (int) $state['offset'], max(1, $limit) + ($state['columns'] === NULL ? 1 : 0), (string) ($state['delimiter'] ?? $options->delimiter));
    $records = $read['records'];
    if ($state['columns'] === NULL) {
      $header = array_shift($records);
      $state['row'] = 1;
      $columns = $header === NULL ? [] : $this->mapHeader($header);
      $event = new ImportHeaderEvent($columns, $header ?? [], $options);
      $this->eventDispatcher->dispatch($event, CustomerPartNumberEvents::IMPORT_HEADER);
      $columns = $event->getColumns();
      $required = ['part_number', 'sku'];
      if ($options->owner === NULL) {
        $required[] = 'customer';
      }
      $missing = array_diff($required, array_keys($columns));
      if ($missing) {
        $state['finished'] = TRUE;
        $state['fatal'] = (string) $this->formatPlural(count($missing), 'The first row must name the columns; this column is missing: @columns.', 'The first row must name the columns; these columns are missing: @columns.', ['@columns' => implode(', ', $missing)]);
        $this->finishFile($state);
        return $state;
      }
      $state['columns'] = $columns;
    }
    foreach ($records as $record) {
      $state['row']++;
      $this->processRecord($record, $options, $state);
    }
    $state['offset'] = $read['offset'];
    if ($read['eof']) {
      $state['finished'] = TRUE;
      $this->finishFile($state);
      $this->logger->info('Customer part number import @mode finished: @created created, @updated updated, @unchanged unchanged, @skipped skipped, @failed failed.', [
        '@mode' => $options->dryRun ? 'validation' : 'run',
        '@created' => $state['counts']['created'],
        '@updated' => $state['counts']['updated'],
        '@unchanged' => $state['counts']['unchanged'],
        '@skipped' => $state['counts']['skipped'],
        '@failed' => $state['counts']['failed'],
      ]);
    }
    return $state;
  }

  /**
   * {@inheritdoc}
   */
  public function importFile(string $uri, ImportOptions $options): array {
    $state = $this->start($uri, $options);
    while (empty($state['finished'])) {
      $state = $this->processChunk($uri, $options, $state);
    }
    return $state;
  }

  /**
   * Maps normalized headings to column indexes.
   *
   * @param list<string> $header
   *   The header record.
   *
   * @return array<string, int>
   *   Column indexes keyed by canonical name; unknown columns keep their
   *   normalized heading so event subscribers can use them.
   */
  protected function mapHeader(array $header): array {
    $columns = [];
    foreach ($header as $index => $heading) {
      // Letters of any script survive, so a subscriber to IMPORT_HEADER can
      // map headings written in the buyer's language.
      $normalized = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', mb_strtolower(trim($heading))), '_');
      if ($normalized === '') {
        continue;
      }
      $name = $normalized;
      foreach (static::COLUMN_ALIASES as $canonical => $aliases) {
        if (in_array($normalized, $aliases, TRUE)) {
          $name = $canonical;
          break;
        }
      }
      // The first column with a given name wins.
      $columns[$name] ??= $index;
    }
    return $columns;
  }

  /**
   * Imports one record.
   *
   * @param list<string> $record
   *   The record.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   * @param array<string, mixed> $state
   *   The state, updated in place.
   */
  protected function processRecord(array $record, ImportOptions $options, array &$state): void {
    $row_number = (int) $state['row'];
    $row = [];
    foreach ($state['columns'] as $name => $index) {
      $row[$name] = $record[$index] ?? '';
    }
    foreach ($row as $value) {
      if (!mb_check_encoding($value, 'UTF-8')) {
        $this->addError($state, $row_number, '', '', $this->t('This row is not valid text in the encoding chosen for the file.'));
        return;
      }
    }
    $row = array_map(CsvCell::unescape(...), $row);

    $event = new ImportRowEvent($row, $row_number, $options);
    $this->eventDispatcher->dispatch($event, CustomerPartNumberEvents::IMPORT_ROW);
    $row = array_map('strval', $event->getRow());
    $part_number = $this->normalizer->clean($row['part_number'] ?? '');
    $sku = trim($row['sku'] ?? '');
    if ($event->getError() !== NULL) {
      $this->addError($state, $row_number, $part_number, $sku, $event->getError());
      return;
    }
    if ($part_number === '') {
      $this->addError($state, $row_number, $part_number, $sku, $this->t('The part number is empty.'));
      return;
    }
    if ($sku === '') {
      $this->addError($state, $row_number, $part_number, $sku, $this->t('The SKU is empty.'));
      return;
    }

    $owner = $options->owner ?? $this->ownerFromRow($row, $options);
    if (!$owner instanceof PartNumberOwner) {
      $this->addError($state, $row_number, $part_number, $sku, $owner);
      return;
    }

    $variation = $this->loadVariation($sku, $options);
    if (!$variation) {
      // Hidden products read as unknown, so a customer's import cannot be
      // used to probe for unpublished SKUs.
      $this->addError($state, $row_number, $part_number, $sku, $this->t('There is no product with the SKU @sku.', ['@sku' => $sku]));
      return;
    }

    $number_hash = $this->seenRows->hash($owner->key() . "\0n" . $this->normalizer->normalize($part_number));
    $variation_hash = $this->seenRows->hash($owner->key() . "\0v" . $variation->id());
    $seen = $this->seenRows->find($state['run'], [$number_hash, $variation_hash]);
    if (isset($seen[$number_hash])) {
      $this->addError($state, $row_number, $part_number, $sku, $this->t('The part number @part_number appears more than once for this customer (first on row @row).', [
        '@part_number' => $part_number,
        '@row' => $seen[$number_hash],
      ]));
      return;
    }
    if (isset($seen[$variation_hash])) {
      $this->addError($state, $row_number, $part_number, $sku, $this->t('The SKU @sku appears more than once for this customer (first on row @row).', [
        '@sku' => $sku,
        '@row' => $seen[$variation_hash],
      ]));
      return;
    }
    $this->seenRows->add($state['run'], [$number_hash, $variation_hash], $row_number);

    $has_description = array_key_exists('description', $row);
    $description = trim($row['description'] ?? '');
    $existing = $this->lookup->findByPartNumber($owner, $part_number);
    if ($existing) {
      if ($options->mode === ImportOptions::MODE_CREATE) {
        $state['counts']['skipped']++;
        return;
      }
      // Work on a copy: a row that fails validation (or a dry run) must not
      // leave a modified entity in the static cache for later rows.
      $entity = clone $existing;
      $changed = FALSE;
      if ($entity->getVariationId() !== (int) $variation->id()) {
        $entity->setVariation($variation);
        $changed = TRUE;
      }
      if ($entity->getPartNumber() !== $part_number) {
        $entity->setPartNumber($part_number);
        $changed = TRUE;
      }
      if ($has_description && $entity->getDescription() !== $description) {
        $entity->setDescription($description);
        $changed = TRUE;
      }
      if (!$changed) {
        $state['counts']['unchanged']++;
        return;
      }
      $outcome = 'updated';
    }
    else {
      $entity = $this->entityTypeManager->getStorage('commerce_customer_part_number')->create([
        'part_number' => $part_number,
        'variation' => $variation->id(),
        'description' => $description,
      ]);
      assert($entity instanceof CustomerPartNumberInterface);
      $entity->setPartNumberOwner($owner);
      $outcome = 'created';
    }

    $violations = $entity->validate();
    if ($violations->count()) {
      $messages = [];
      foreach ($violations as $violation) {
        $messages[] = strip_tags((string) $violation->getMessage());
      }
      $this->addError($state, $row_number, $part_number, $sku, implode(' ', array_unique($messages)));
      return;
    }
    if (!$options->dryRun) {
      try {
        $entity->save();
      }
      catch (EntityStorageException) {
        // The unique keys caught a concurrent write the validation could not
        // see. The row is reported; the rest of the file carries on.
        $this->addError($state, $row_number, $part_number, $sku, $this->t('This row could not be saved because the same part number was changed at the same moment. Import the file again.'));
        return;
      }
    }
    $state['counts'][$outcome]++;
  }

  /**
   * Finds the owner named by a row's customer columns.
   *
   * @param array<string, string> $row
   *   The row.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   *
   * @return \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The owner, or the reason none was found.
   */
  protected function ownerFromRow(array $row, ImportOptions $options): PartNumberOwner|TranslatableMarkup {
    $type = trim($row['customer_type'] ?? '') ?: 'user';
    $value = trim($row['customer'] ?? '');
    $cache_key = $type . "\0" . $options->customerIdentifier . "\0" . $value;
    if (isset($this->ownerCache[$cache_key])) {
      return $this->ownerCache[$cache_key];
    }
    if (!in_array($type, $this->ownerResolver->getOwnerEntityTypeIds(), TRUE)) {
      return $this->ownerCache[$cache_key] = $this->t('Unknown customer type "@type".', ['@type' => $type]);
    }
    if ($value === '') {
      return $this->ownerCache[$cache_key] = $this->t('The customer is empty.');
    }
    $storage = $this->entityTypeManager->getStorage($type);
    $identifier = $type === 'user' ? $options->customerIdentifier : 'id';
    $entities = [];
    if ($identifier === 'id') {
      if (ctype_digit($value) && ($entity = $storage->load((int) $value))) {
        $entities[] = $entity;
      }
    }
    else {
      $entities = array_values($storage->loadByProperties([$identifier => $value]));
    }
    if (count($entities) > 1) {
      return $this->ownerCache[$cache_key] = $this->t('More than one customer matches "@customer".', ['@customer' => $value]);
    }
    $entity = $entities[0] ?? NULL;
    if (!$entity instanceof ContentEntityInterface || ($type === 'user' && (int) $entity->id() === 0)) {
      return $this->ownerCache[$cache_key] = $this->t('There is no customer "@customer".', ['@customer' => $value]);
    }
    try {
      return $this->ownerCache[$cache_key] = PartNumberOwner::fromEntity($entity);
    }
    catch (\InvalidArgumentException) {
      return $this->ownerCache[$cache_key] = $this->t('The customer "@customer" cannot own part numbers.', ['@customer' => $value]);
    }
  }

  /**
   * Loads a variation by SKU, as the importing customer would see it.
   *
   * @param string $sku
   *   The SKU.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   *
   * @return \Drupal\commerce_product\Entity\ProductVariationInterface|null
   *   The variation, or NULL if it does not exist or the customer may not
   *   see it.
   */
  protected function loadVariation(string $sku, ImportOptions $options): ?ProductVariationInterface {
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    assert($storage instanceof ProductVariationStorageInterface);
    $variation = $storage->loadBySku($sku);
    if (!$variation instanceof ProductVariationInterface) {
      return NULL;
    }
    if ($options->isSelfService()) {
      if (!$this->account || (int) $this->account->id() !== $options->accountId) {
        $account = $this->entityTypeManager->getStorage('user')->load($options->accountId);
        $this->account = $account instanceof UserInterface ? $account : NULL;
      }
      if (!$this->account || !$variation->access('view', $this->account)) {
        return NULL;
      }
    }
    return $variation;
  }

  /**
   * Records a row error, keeping at most MAX_REPORTED_ERRORS of them.
   *
   * @param array<string, mixed> $state
   *   The state.
   * @param int $row
   *   The row number.
   * @param string $part_number
   *   The part number, for the report.
   * @param string $sku
   *   The SKU, for the report.
   * @param \Stringable|string $message
   *   The message.
   */
  protected function addError(array &$state, int $row, string $part_number, string $sku, \Stringable|string $message): void {
    $state['counts']['failed']++;
    $state['error_total']++;
    if (count($state['errors']) < static::MAX_REPORTED_ERRORS) {
      $state['errors'][] = [
        'row' => $row,
        'part_number' => $part_number,
        'sku' => $sku,
        'message' => (string) $message,
      ];
    }
  }

}
