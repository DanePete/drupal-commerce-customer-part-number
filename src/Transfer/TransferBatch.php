<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Transfer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\Export\ExportOptions;
use Drupal\commerce_customer_part_number\Export\PartNumberExporterInterface;
use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Batch operations for CSV import and export.
 *
 * Each request handles one chunk, so a file of tens of thousands of rows
 * never runs into the PHP time or memory limit.
 */
class TransferBatch {

  use StringTranslationTrait;

  /**
   * The tempstore key of the current user's last import report.
   */
  public const REPORT_KEY = 'import_report';

  /**
   * Rows imported per batch request.
   */
  public const IMPORT_CHUNK = 100;

  /**
   * Part numbers exported per batch request.
   */
  public const EXPORT_CHUNK = 500;

  /**
   * Constructs TransferBatch.
   *
   * @param \Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface $importer
   *   The importer.
   * @param \Drupal\commerce_customer_part_number\Export\PartNumberExporterInterface $exporter
   *   The exporter.
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferStorage $storage
   *   The transfer storage.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected PartNumberImporterInterface $importer,
    protected PartNumberExporterInterface $exporter,
    protected TransferStorage $storage,
    protected ChainOwnerResolverInterface $ownerResolver,
    protected AccountInterface $currentUser,
    protected MessengerInterface $messenger,
    protected TimeInterface $time,
  ) {}

  /**
   * Sets up an import batch.
   *
   * @param string $uri
   *   The uploaded file, already moved to the transfer directory.
   * @param \Drupal\commerce_customer_part_number\Import\ImportOptions $options
   *   The options.
   * @param int|null $listUserId
   *   The user whose part number pages the import was started from, or NULL
   *   for the staff pages. It decides where the report is shown (staff stay
   *   in the administration theme) and which list it links back to.
   */
  public function setImportBatch(string $uri, ImportOptions $options, ?int $listUserId = NULL): void {
    $batch = (new BatchBuilder())
      ->setTitle($options->dryRun ? $this->t('Checking customer part numbers') : $this->t('Importing customer part numbers'))
      ->setInitMessage($this->t('Reading the file.'))
      ->setProgressMessage('')
      ->setErrorMessage($this->t('The import stopped with an error. The rows processed so far were saved.'))
      ->addOperation('commerce_customer_part_number.transfer_batch:importStep', [$uri, $options->toArray(), $listUserId])
      ->setFinishCallback('commerce_customer_part_number.transfer_batch:importFinished');
    batch_set($batch->toArray());
  }

  /**
   * Batch operation: imports one chunk.
   *
   * @param string $uri
   *   The file.
   * @param array<string, mixed> $options
   *   ImportOptions::toArray().
   * @param int|null $list_user_id
   *   See setImportBatch().
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public function importStep(string $uri, array $options, ?int $list_user_id, array|\ArrayAccess &$context): void {
    $import_options = ImportOptions::fromArray($options);
    $context['results']['uri'] = $uri;
    $context['results']['list_user'] = $list_user_id;
    $context['results']['dry_run'] = $import_options->dryRun;
    $state = $context['sandbox']['state'] ?? $this->importer->start($uri, $import_options);

    // A customer's import runs as that customer for every chunk; if the
    // session changed hands (or the owner did, by an organization switch),
    // stop rather than write into someone else's part numbers.
    if ($import_options->isSelfService()) {
      $current_owner = $this->ownerResolver->resolveCurrent();
      if ((int) $this->currentUser->id() !== $import_options->accountId || !$import_options->owner?->equals($current_owner)) {
        $state['finished'] = TRUE;
        $state['fatal'] = (string) $this->t('The import was stopped because you are no longer signed in as the customer who started it.');
      }
    }

    $state = $this->importer->processChunk($uri, $import_options, $state, self::IMPORT_CHUNK);
    $context['sandbox']['state'] = $state;
    $total = max(1, (int) $state['total']);
    $done = max(0, (int) $state['row'] - 1);
    $context['finished'] = !empty($state['finished']) ? 1 : min(0.99, $done / $total);
    $context['message'] = $this->t('Processed @done of @total rows.', [
      '@done' => $done,
      '@total' => (int) $state['total'],
    ]);
    if (!empty($state['finished'])) {
      // The report does not need the column map.
      unset($state['columns']);
      $context['results']['state'] = $state;
    }
  }

  /**
   * Batch finished callback for imports.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, mixed> $results
   *   The results.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   *   A redirect to the report.
   */
  public function importFinished(bool $success, array $results): RedirectResponse {
    if (!empty($results['uri'])) {
      $this->storage->deleteFile((string) $results['uri']);
    }
    $state = $results['state'] ?? NULL;
    if (!$success || !is_array($state)) {
      $state = [
        'fatal' => (string) $this->t('The import stopped with an error before it finished. Rows processed before the error were saved.'),
        'counts' => [],
        'errors' => [],
        'error_total' => 0,
        'total' => 0,
        'dry_run' => !empty($results['dry_run']),
      ];
    }
    $state['finished_time'] = $this->time->getCurrentTime();
    $state['list_user'] = $this->listUser($results);
    $this->storage->getTempStore()->set(self::REPORT_KEY, $state);
    $route = $state['list_user'] === NULL ? 'commerce_customer_part_number.admin_import_report' : 'commerce_customer_part_number.import_report';
    return new RedirectResponse(Url::fromRoute($route)->setAbsolute()->toString());
  }

  /**
   * Returns the user whose part number pages started a transfer.
   *
   * @param array<string, mixed> $results
   *   The batch results.
   *
   * @return int|null
   *   The user ID, or NULL for the staff pages.
   */
  protected function listUser(array $results): ?int {
    if (array_key_exists('list_user', $results)) {
      return is_numeric($results['list_user']) ? (int) $results['list_user'] : NULL;
    }
    // The batch failed before its first step recorded where it came from:
    // send staff to the staff pages and customers to their own.
    return $this->currentUser->hasPermission('administer commerce_customer_part_number') ? NULL : (int) $this->currentUser->id();
  }

  /**
   * Sets up an export batch.
   *
   * @param \Drupal\commerce_customer_part_number\Export\ExportOptions $options
   *   The options.
   * @param int|null $listUserId
   *   The user whose part number pages the export was started from, or NULL
   *   for the staff pages.
   */
  public function setExportBatch(ExportOptions $options, ?int $listUserId = NULL): void {
    $uri = $this->storage->newFileUri('export');
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Exporting customer part numbers'))
      ->setInitMessage($this->t('Starting the export.'))
      ->setProgressMessage('')
      ->setErrorMessage($this->t('The export stopped with an error.'))
      ->addOperation('commerce_customer_part_number.transfer_batch:exportStep', [$uri, $options->toArray(), $listUserId])
      ->setFinishCallback('commerce_customer_part_number.transfer_batch:exportFinished');
    batch_set($batch->toArray());
  }

  /**
   * Batch operation: exports one chunk.
   *
   * @param string $uri
   *   The destination file.
   * @param array<string, mixed> $options
   *   ExportOptions::toArray().
   * @param int|null $list_user_id
   *   See setExportBatch().
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public function exportStep(string $uri, array $options, ?int $list_user_id, array|\ArrayAccess &$context): void {
    $export_options = ExportOptions::fromArray($options);
    $state = $context['sandbox']['state'] ?? $this->exporter->start($uri, $export_options);
    $state = $this->exporter->processChunk($uri, $export_options, $state, self::EXPORT_CHUNK);
    $context['sandbox']['state'] = $state;
    $total = max(1, (int) $state['total']);
    $context['finished'] = !empty($state['finished']) ? 1 : min(0.99, (int) $state['written'] / $total);
    $context['message'] = $this->t('Exported @done of @total part numbers.', [
      '@done' => (int) $state['written'],
      '@total' => (int) $state['total'],
    ]);
    $context['results']['uri'] = $uri;
    $context['results']['list_user'] = $list_user_id;
    $context['results']['written'] = (int) $state['written'];
  }

  /**
   * Batch finished callback for exports.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, mixed> $results
   *   The results.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse|null
   *   A redirect to the download page, or NULL to return to the form.
   */
  public function exportFinished(bool $success, array $results): ?RedirectResponse {
    $uri = (string) ($results['uri'] ?? '');
    if (!$success || $uri === '' || !file_exists($uri)) {
      if ($uri !== '') {
        $this->storage->deleteFile($uri);
      }
      $this->messenger->addError($this->t('The export could not be completed.'));
      return NULL;
    }
    $token = $this->storage->newToken();
    $list_user = $this->listUser($results);
    $this->storage->getTempStore()->set('export:' . $token, [
      'uri' => $uri,
      'written' => (int) ($results['written'] ?? 0),
      'created' => $this->time->getCurrentTime(),
      'list_user' => $list_user,
    ]);
    $route = $list_user === NULL ? 'commerce_customer_part_number.admin_export_ready' : 'commerce_customer_part_number.export_ready';
    return new RedirectResponse(Url::fromRoute($route, ['token' => $token])->setAbsolute()->toString());
  }

}
