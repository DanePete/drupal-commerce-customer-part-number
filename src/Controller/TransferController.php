<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\Csv\CsvCell;
use Drupal\commerce_customer_part_number\Transfer\TransferBatch;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Import reports and export downloads.
 *
 * Both read the current user's private tempstore, so a report or a file is
 * only ever available to the user who ran the import or export; a token
 * from someone else's session finds nothing.
 */
class TransferController extends ControllerBase {

  /**
   * Constructs a TransferController.
   *
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferStorage $transferStorage
   *   The transfer storage.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   */
  public function __construct(
    protected TransferStorage $transferStorage,
    protected FileSystemInterface $fileSystem,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(TransferStorage::class),
      $container->get('file_system'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Shows the current user's last import report.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function importReport(): array {
    $build = ['#cache' => ['max-age' => 0]];
    $report = $this->transferStorage->getTempStore()->get(TransferBatch::REPORT_KEY);
    if (!is_array($report)) {
      $build['empty'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('You have not imported any part numbers recently.'),
      ];
      return $build;
    }

    $dry_run = !empty($report['dry_run']);
    if (!empty($report['fatal'])) {
      $build['fatal'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Nothing was imported: @reason', ['@reason' => $report['fatal']]),
        '#attributes' => ['class' => ['messages', 'messages--error'], 'role' => 'alert'],
      ];
    }
    $counts = (array) ($report['counts'] ?? []) + [
      'created' => 0,
      'updated' => 0,
      'unchanged' => 0,
      'skipped' => 0,
      'failed' => 0,
    ];
    $build['summary'] = [
      '#type' => 'table',
      '#caption' => $dry_run ? $this->t('Check of the file (nothing was saved)') : $this->t('Import summary'),
      '#header' => [$this->t('Outcome'), $this->t('Rows')],
      '#rows' => [
        [$dry_run ? $this->t('Would be created') : $this->t('Created'), $counts['created']],
        [$dry_run ? $this->t('Would be updated') : $this->t('Updated'), $counts['updated']],
        [$this->t('Already up to date'), $counts['unchanged']],
        [$this->t('Skipped (already existed)'), $counts['skipped']],
        [$this->t('Errors'), $counts['failed']],
      ],
    ];
    if (!empty($report['finished_time'])) {
      $build['time'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Finished @time.', ['@time' => $this->dateFormatter->format((int) $report['finished_time'], 'short')]),
      ];
    }

    $separators = [
      ',' => $this->t('commas'),
      ';' => $this->t('semicolons'),
      "\t" => $this->t('tabs'),
      '|' => $this->t('vertical bars'),
    ];
    if (!empty($report['encoding']) && isset($separators[$report['delimiter'] ?? NULL])) {
      // Says how the file was understood, so a wrong guess is easy to spot.
      $build['format'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The file was read as @encoding text with columns separated by @separator.', [
          '@encoding' => $report['encoding'],
          '@separator' => $separators[$report['delimiter']],
        ]),
      ];
    }

    $errors = (array) ($report['errors'] ?? []);
    if ($errors) {
      $rows = [];
      foreach ($errors as $error) {
        $rows[] = [
          $error['row'] ?? '',
          $error['part_number'] ?? '',
          $error['sku'] ?? '',
          $error['message'] ?? '',
        ];
      }
      $total = (int) ($report['error_total'] ?? count($errors));
      $build['errors'] = [
        '#type' => 'table',
        '#caption' => $total > count($errors)
          ? $this->t('Rows with errors (the first @shown of @total)', ['@shown' => count($errors), '@total' => $total])
          : $this->t('Rows with errors'),
        '#header' => [$this->t('Row'), $this->t('Part number'), $this->t('SKU'), $this->t('Problem')],
        '#rows' => $rows,
      ];
      $build['download'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        'link' => Link::fromTextAndUrl($this->t('Download these errors as a CSV file'), Url::fromRoute('commerce_customer_part_number.import_report_errors'))->toRenderable(),
      ];
    }
    $build['actions'] = $this->listLinks($report['list_user'] ?? NULL, TRUE);
    return $build;
  }

  /**
   * Downloads the errors of the current user's last import as CSV.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The CSV.
   */
  public function importReportErrors(): Response {
    $report = $this->transferStorage->getTempStore()->get(TransferBatch::REPORT_KEY);
    if (!is_array($report) || empty($report['errors'])) {
      throw new NotFoundHttpException();
    }
    $handle = fopen('php://temp', 'w+b');
    if ($handle === FALSE) {
      throw new \RuntimeException('Cannot build the CSV.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, ['row', 'part_number', 'sku', 'problem'], ',', '"', '', "\r\n");
    foreach ((array) $report['errors'] as $error) {
      fputcsv($handle, array_map(static fn ($cell): string => CsvCell::escape((string) $cell), [
        $error['row'] ?? '',
        $error['part_number'] ?? '',
        $error['sku'] ?? '',
        $error['message'] ?? '',
      ]), ',', '"', '', "\r\n");
    }
    rewind($handle);
    $csv = (string) stream_get_contents($handle);
    fclose($handle);
    return $this->csvResponse(new Response($csv), 'part-number-import-errors.csv');
  }

  /**
   * Shows a finished export with its download link.
   *
   * @param string $token
   *   The export token.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function exportReady(string $token): array {
    $record = $this->transferStorage->getTempStore()->get('export:' . $token);
    if (!is_array($record)) {
      throw new NotFoundHttpException();
    }
    return [
      '#cache' => ['max-age' => 0],
      'message' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->formatPlural((int) ($record['written'] ?? 0), 'Your file with 1 part number is ready.', 'Your file with @count part numbers is ready.'),
      ],
      'download' => [
        '#type' => 'link',
        '#title' => $this->t('Download the CSV file'),
        '#url' => Url::fromRoute('commerce_customer_part_number.export_download', ['token' => $token]),
        '#attributes' => ['class' => ['button', 'button--primary']],
      ],
      'note' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The link works once and only for you. Run the export again to get a new one.'),
      ],
      'actions' => $this->listLinks($record['list_user'] ?? NULL, FALSE),
    ];
  }

  /**
   * Builds the links back to the list a transfer was started from.
   *
   * @param mixed $list_user
   *   The user whose part number pages started the transfer, or NULL for the
   *   staff pages.
   * @param bool $import
   *   Whether to offer another import.
   *
   * @return array<string, mixed>
   *   A render array; links the current user cannot follow are left out.
   */
  protected function listLinks(mixed $list_user, bool $import): array {
    if (is_numeric($list_user)) {
      $parameters = ['user' => (int) $list_user];
      $list = Url::fromRoute('commerce_customer_part_number.user_list', $parameters);
      $again = Url::fromRoute('commerce_customer_part_number.user_import', $parameters);
    }
    else {
      $list = Url::fromRoute('entity.commerce_customer_part_number.collection');
      $again = Url::fromRoute('commerce_customer_part_number.import');
    }
    $build = ['#type' => 'actions'];
    if ($import && $again->access()) {
      $build['again'] = [
        '#type' => 'link',
        '#title' => $this->t('Import another file'),
        '#url' => $again,
        '#attributes' => ['class' => ['button']],
      ];
    }
    if ($list->access()) {
      $build['list'] = [
        '#type' => 'link',
        '#title' => $this->t('Back to the part number list'),
        '#url' => $list,
      ];
    }
    return $build;
  }

  /**
   * Sends a finished export, then deletes it.
   *
   * @param string $token
   *   The export token.
   *
   * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
   *   The file.
   */
  public function exportDownload(string $token): BinaryFileResponse {
    $store = $this->transferStorage->getTempStore();
    $record = $store->get('export:' . $token);
    $uri = is_array($record) ? (string) ($record['uri'] ?? '') : '';
    if ($uri === '' || !$this->transferStorage->isTransferFile($uri) || !file_exists($uri)) {
      throw new NotFoundHttpException();
    }
    $store->delete('export:' . $token);
    $path = $this->fileSystem->realpath($uri);
    if ($path === FALSE) {
      throw new NotFoundHttpException();
    }
    $response = new BinaryFileResponse($path);
    // The file holds customer data: send it once, then remove it.
    $response->deleteFileAfterSend(TRUE);
    return $this->csvResponse($response, 'customer-part-numbers-' . date('Y-m-d') . '.csv');
  }

  /**
   * Adds the headers every CSV download gets.
   *
   * @param \Symfony\Component\HttpFoundation\Response $response
   *   The response.
   * @param string $filename
   *   The download file name.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The same response.
   *
   * @template T of \Symfony\Component\HttpFoundation\Response
   * @phpstan-param T $response
   * @phpstan-return T
   */
  protected function csvResponse(Response $response, string $filename): Response {
    $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
    $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

}
