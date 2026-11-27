<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filters a part number list by part number, SKU and (for staff) customer.
 *
 * Submitting redirects to the same list with the filters in the query
 * string, so filtered lists can be bookmarked and the list itself is a
 * plain GET page.
 */
class PartNumberFilterForm extends FormBase {

  /**
   * Constructs a PartNumberFilterForm.
   *
   * Services are protected, not readonly: cached forms are serialized.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'commerce_customer_part_number_filter';
  }

  /**
   * Builds the form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param bool $show_customer
   *   TRUE to offer the customer filter (administrators only).
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, bool $show_customer = FALSE): array {
    $query = $this->getRequest()->query;
    $form['#attributes']['class'][] = 'form--inline';
    $form['filters'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline', 'clearfix']],
    ];
    $form['filters']['part_number'] = [
      '#type' => 'search',
      '#title' => $this->t('Part number contains'),
      '#default_value' => (string) $query->get('part_number', ''),
      '#size' => 20,
      '#maxlength' => PartNumberNormalizerInterface::MAX_LENGTH,
    ];
    $form['filters']['sku'] = [
      '#type' => 'search',
      '#title' => $this->t('SKU contains'),
      '#default_value' => (string) $query->get('sku', ''),
      '#size' => 20,
      '#maxlength' => 255,
    ];
    if ($show_customer) {
      $customer = $query->get('customer');
      $form['filters']['customer'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Customer'),
        '#target_type' => 'user',
        '#default_value' => is_numeric($customer) ? $this->entityTypeManager->getStorage('user')->load((int) $customer) : NULL,
        '#size' => 30,
      ];
    }
    $form['filters']['actions'] = ['#type' => 'actions'];
    $form['filters']['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Filter'),
    ];
    if ($query->has('part_number') || $query->has('sku') || $query->has('customer')) {
      $form['filters']['actions']['reset'] = [
        '#type' => 'submit',
        '#value' => $this->t('Reset'),
        '#submit' => ['::resetForm'],
        '#limit_validation_errors' => [],
      ];
    }
    return $form;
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
    $query = array_filter([
      'part_number' => trim((string) $form_state->getValue('part_number')),
      'sku' => trim((string) $form_state->getValue('sku')),
      'customer' => (string) $form_state->getValue('customer'),
    ], static fn (string $value): bool => $value !== '');
    $form_state->setRedirectUrl(Url::fromRouteMatch($this->getRouteMatch())->setOption('query', $query));
  }

  /**
   * Clears the filters.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function resetForm(array &$form, FormStateInterface $form_state): void {
    $form_state->setRedirectUrl(Url::fromRouteMatch($this->getRouteMatch()));
  }

}
