<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Component\Utility\Environment;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\Csv\CsvEncoding;
use Drupal\commerce_customer_part_number\Import\ImportOptions;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\Transfer\TransferBatch;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Uploads a CSV file of part numbers and imports it in a batch.
 *
 * On /user/{user}/part-numbers/import every row belongs to that user's
 * owner and any customer column is ignored. On the admin page the customer
 * comes from the file, or from one customer chosen for the whole file.
 */
class ImportForm extends FormBase {

  /**
   * Extensions accepted for upload.
   */
  protected const EXTENSIONS = ['csv', 'txt', 'tsv'];

  /**
   * Constructs an ImportForm.
   *
   * Services are protected, not readonly: cached forms are serialized.
   *
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferBatch $transferBatch
   *   The batch service.
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferStorage $transferStorage
   *   The transfer storage.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   */
  public function __construct(
    protected TransferBatch $transferBatch,
    protected TransferStorage $transferStorage,
    protected ChainOwnerResolverInterface $ownerResolver,
    protected FileSystemInterface $fileSystem,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(TransferBatch::class),
      $container->get(TransferStorage::class),
      $container->get(ChainOwnerResolverInterface::class),
      $container->get('file_system'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'commerce_customer_part_number_import';
  }

  /**
   * Gets the user of a self-service route.
   *
   * @return \Drupal\user\UserInterface|null
   *   The user, or NULL on the admin route.
   */
  protected function getRouteUser(): ?UserInterface {
    $user = $this->getRouteMatch()->getParameter('user');
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Builds the form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $user = $this->getRouteUser();
    $admin = $user === NULL;
    $columns = $admin
      ? $this->t('<code>customer</code>, <code>part_number</code>, <code>sku</code> and optionally <code>description</code> and <code>customer_type</code>')
      : $this->t('<code>part_number</code>, <code>sku</code> and optionally <code>description</code>');

    $form['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The first row names the columns: @columns. Headings are not case sensitive and the order does not matter. An exported file can be edited and imported back.', ['@columns' => $columns]),
    ];
    $form['csv'] = [
      '#type' => 'file',
      '#title' => $this->t('CSV file'),
      '#description' => $this->t('Comma, semicolon, tab or vertical bar separated values. Allowed extensions: @extensions. Largest upload: @size.', [
        '@extensions' => implode(', ', static::EXTENSIONS),
        '@size' => ByteSizeMarkup::create(Environment::getUploadMaxSize()),
      ]),
      '#attributes' => ['accept' => '.csv,.txt,.tsv,text/csv,text/plain'],
    ];
    $form['delimiter'] = [
      '#type' => 'select',
      '#title' => $this->t('Separator'),
      '#options' => [
        'auto' => $this->t('Detect from the first row'),
        'comma' => $this->t('Comma (,)'),
        'semicolon' => $this->t('Semicolon (;)'),
        'tab' => $this->t('Tab'),
        'pipe' => $this->t('Vertical bar (|)'),
      ],
      '#default_value' => 'auto',
    ];
    $form['encoding'] = [
      '#type' => 'select',
      '#title' => $this->t('Character encoding'),
      '#description' => $this->t('UTF-8 and UTF-16 files are recognized by themselves. Choose the encoding for a file saved in an older format, such as "CSV (Comma delimited)" from Excel on Windows.'),
      '#options' => static::encodingOptions(),
      '#default_value' => 'auto',
    ];
    $form['mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Part numbers that already exist'),
      '#options' => [
        ImportOptions::MODE_UPSERT => $this->t('Update them from the file'),
        ImportOptions::MODE_CREATE => $this->t('Leave them as they are'),
      ],
      '#default_value' => ImportOptions::MODE_UPSERT,
    ];
    if ($admin) {
      $form['customer_identifier'] = [
        '#type' => 'radios',
        '#title' => $this->t('The customer column holds the user'),
        '#options' => [
          'id' => $this->t('ID'),
          'mail' => $this->t('Email address'),
          'name' => $this->t('Username'),
        ],
        '#default_value' => 'id',
      ];
      $form['owner'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Or import every row for this customer'),
        '#description' => $this->t('When set, the customer column is ignored.'),
        '#target_type' => 'user',
      ];
    }
    $form['dry_run'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Only check the file, save nothing'),
      '#description' => $this->t('Lists every problem without changing any part number.'),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * Validates the form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $file = $this->getUpload();
    if (!$file) {
      $form_state->setErrorByName('csv', $this->t('Choose a CSV file to import.'));
      return;
    }
    if (!$file->isValid()) {
      $form_state->setErrorByName('csv', $this->t('The file could not be uploaded: @error', ['@error' => $file->getErrorMessage()]));
      return;
    }
    if (!in_array(mb_strtolower($file->getClientOriginalExtension()), static::EXTENSIONS, TRUE)) {
      $form_state->setErrorByName('csv', $this->t('Only files with these extensions can be imported: @extensions.', ['@extensions' => implode(', ', static::EXTENSIONS)]));
      return;
    }
    if ($file->getSize() === 0) {
      $form_state->setErrorByName('csv', $this->t('The file is empty.'));
      return;
    }
    $user = $this->getRouteUser();
    if ($user && !$this->ownerResolver->resolveForAccount($user)) {
      $form_state->setErrorByName('csv', $this->t('This account cannot have part numbers.'));
    }
  }

  /**
   * Gets the uploaded file from the request.
   *
   * Read from the request each time rather than kept in the form state: the
   * Batch API serializes the form state, and an uploaded file cannot be.
   *
   * @return \Symfony\Component\HttpFoundation\File\UploadedFile|null
   *   The upload, if any.
   */
  protected function getUpload(): ?UploadedFile {
    $files = $this->getRequest()->files->get('files', []);
    $file = is_array($files) ? ($files['csv'] ?? NULL) : NULL;
    return $file instanceof UploadedFile ? $file : NULL;
  }

  /**
   * Submits the form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $file = $this->getUpload();
    if (!$file) {
      return;
    }
    try {
      $uri = $this->transferStorage->newFileUri('import');
    }
    catch (\RuntimeException) {
      $this->messenger()->addError($this->t('The file cannot be stored: the private or temporary directory is not writable. Ask the site administrator to check the file system settings.'));
      return;
    }
    if (!$this->fileSystem->moveUploadedFile($file->getRealPath(), $uri)) {
      $this->messenger()->addError($this->t('The uploaded file could not be stored. Try again.'));
      return;
    }

    $delimiters = ['auto' => '', 'comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'];
    $delimiter = $delimiters[(string) $form_state->getValue('delimiter')] ?? '';
    $encoding = (string) $form_state->getValue('encoding');
    $encoding = isset(static::encodingOptions()[$encoding]) ? $encoding : 'auto';
    $user = $this->getRouteUser();
    $admin = $this->currentUser()->hasPermission('administer commerce_customer_part_number');
    if ($user) {
      $owner = $this->ownerResolver->resolveForAccount($user);
      // Administrators importing for someone else see every product;
      // customers only those they could open.
      $account_id = $admin ? NULL : (int) $this->currentUser()->id();
      $identifier = 'id';
    }
    else {
      $owner_id = $form_state->getValue('owner');
      $owner = is_numeric($owner_id) ? new PartNumberOwner('user', (int) $owner_id) : NULL;
      $account_id = NULL;
      $identifier = (string) $form_state->getValue('customer_identifier');
    }
    $options = new ImportOptions(
      (string) $form_state->getValue('mode'),
      (bool) $form_state->getValue('dry_run'),
      $delimiter,
      $owner,
      $identifier,
      $account_id,
      $encoding,
    );
    $this->transferBatch->setImportBatch($uri, $options, $user ? (int) $user->id() : NULL);
  }

  /**
   * Lists the encodings offered, as far as this server can read them.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels keyed by encoding name, "auto" first.
   */
  public static function encodingOptions(): array {
    $candidates = [
      'UTF-8' => new TranslatableMarkup('Unicode (UTF-8)'),
      'Windows-1252' => new TranslatableMarkup('Western European (Windows-1252)'),
      'ISO-8859-15' => new TranslatableMarkup('Western European (ISO-8859-15)'),
      'ISO-8859-1' => new TranslatableMarkup('Western European (ISO-8859-1)'),
      'CP850' => new TranslatableMarkup('Western European (DOS, CP850)'),
      'Windows-1250' => new TranslatableMarkup('Central European (Windows-1250)'),
      'ISO-8859-2' => new TranslatableMarkup('Central European (ISO-8859-2)'),
      'Windows-1257' => new TranslatableMarkup('Baltic (Windows-1257)'),
      'Windows-1251' => new TranslatableMarkup('Cyrillic (Windows-1251)'),
      'KOI8-R' => new TranslatableMarkup('Cyrillic (KOI8-R)'),
      'KOI8-U' => new TranslatableMarkup('Cyrillic (KOI8-U)'),
      'Windows-1253' => new TranslatableMarkup('Greek (Windows-1253)'),
      'ISO-8859-7' => new TranslatableMarkup('Greek (ISO-8859-7)'),
      'Windows-1254' => new TranslatableMarkup('Turkish (Windows-1254)'),
      'Windows-1255' => new TranslatableMarkup('Hebrew (Windows-1255)'),
      'ISO-8859-8' => new TranslatableMarkup('Hebrew (ISO-8859-8)'),
      'Windows-1256' => new TranslatableMarkup('Arabic (Windows-1256)'),
      'ISO-8859-6' => new TranslatableMarkup('Arabic (ISO-8859-6)'),
      'Windows-1258' => new TranslatableMarkup('Vietnamese (Windows-1258)'),
      'Windows-874' => new TranslatableMarkup('Thai (Windows-874)'),
      'SJIS-win' => new TranslatableMarkup('Japanese (Shift_JIS)'),
      'EUC-JP' => new TranslatableMarkup('Japanese (EUC-JP)'),
      'GB18030' => new TranslatableMarkup('Chinese, Simplified (GB18030, GBK)'),
      'BIG-5' => new TranslatableMarkup('Chinese, Traditional (Big5)'),
      'UHC' => new TranslatableMarkup('Korean (CP949)'),
      'UTF-16LE' => new TranslatableMarkup('Unicode (UTF-16LE, without byte order mark)'),
      'UTF-16BE' => new TranslatableMarkup('Unicode (UTF-16BE, without byte order mark)'),
    ];
    $options = ['auto' => new TranslatableMarkup('Detect (UTF-8 or UTF-16)')];
    foreach ($candidates as $encoding => $label) {
      if (CsvEncoding::isSupported($encoding)) {
        $options[$encoding] = $label;
      }
    }
    return $options;
  }

}
