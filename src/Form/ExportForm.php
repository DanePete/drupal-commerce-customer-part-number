<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\commerce_customer_part_number\Export\ExportOptions;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\Transfer\TransferBatch;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Exports part numbers to a CSV file in a batch.
 *
 * Customers export their own (part number, SKU, description); staff export
 * everyone's or one customer's, with the customer columns the importer
 * reads back.
 */
class ExportForm extends FormBase {

  /**
   * Constructs an ExportForm.
   *
   * Services are protected, not readonly: cached forms are serialized.
   *
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferBatch $transferBatch
   *   The batch service.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   */
  public function __construct(
    protected TransferBatch $transferBatch,
    protected ChainOwnerResolverInterface $ownerResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(TransferBatch::class),
      $container->get(ChainOwnerResolverInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'commerce_customer_part_number_export';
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
    $admin = $this->getRouteUser() === NULL;
    $form['help'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $admin
        ? $this->t('The file has the columns customer_type, customer, part_number, sku and description, and can be imported back after editing.')
        : $this->t('The file has the columns part_number, sku and description, and can be imported back after editing.'),
    ];
    if ($admin) {
      $form['owner'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Only this customer'),
        '#description' => $this->t('Leave empty to export every customer.'),
        '#target_type' => 'user',
      ];
      $form['customer_identifier'] = [
        '#type' => 'radios',
        '#title' => $this->t('Write users in the customer column as'),
        '#options' => [
          'id' => $this->t('ID'),
          'mail' => $this->t('Email address'),
          'name' => $this->t('Username'),
        ],
        '#default_value' => 'id',
      ];
    }
    $form['delimiter'] = [
      '#type' => 'select',
      '#title' => $this->t('Separator'),
      '#options' => [
        'comma' => $this->t('Comma (,)'),
        'semicolon' => $this->t('Semicolon (;)'),
        'tab' => $this->t('Tab'),
        'pipe' => $this->t('Vertical bar (|)'),
      ],
      '#description' => $this->t('The file is UTF-8 with a byte order mark, which spreadsheets in every language open correctly. Spreadsheets set to a language that writes decimals with a comma usually expect semicolons.'),
      '#default_value' => 'comma',
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Export'),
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
    $user = $this->getRouteUser();
    if ($user && !$this->ownerResolver->resolveForAccount($user)) {
      $form_state->setErrorByName('delimiter', $this->t('This account cannot have part numbers.'));
    }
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
    $delimiters = ['comma' => ',', 'semicolon' => ';', 'tab' => "\t", 'pipe' => '|'];
    $delimiter = $delimiters[(string) $form_state->getValue('delimiter')] ?? ',';
    $user = $this->getRouteUser();
    if ($user) {
      $options = new ExportOptions($this->ownerResolver->resolveForAccount($user), FALSE, 'id', $delimiter);
    }
    else {
      $owner_id = $form_state->getValue('owner');
      $owner = is_numeric($owner_id) ? new PartNumberOwner('user', (int) $owner_id) : NULL;
      $options = new ExportOptions($owner, TRUE, (string) $form_state->getValue('customer_identifier'), $delimiter);
    }
    try {
      $this->transferBatch->setExportBatch($options, $user ? (int) $user->id() : NULL);
    }
    catch (\RuntimeException) {
      $this->messenger()->addError($this->t('The export cannot be written: the private or temporary directory is not writable. Ask the site administrator to check the file system settings.'));
    }
  }

}
