<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Form\BaseFormIdInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\commerce_customer_part_number\QuickOrder\PartNumberCartInterface;
use Drupal\commerce_customer_part_number\QuickOrder\QuickOrderParser;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds one product to the cart by the customer's part number.
 *
 * By default it offers a part number field with autocomplete over the
 * customer's own numbers. With a fixed part number (as the search results
 * area sets), it shows just a quantity and the button.
 */
class AddByPartNumberForm extends FormBase implements BaseFormIdInterface {

  /**
   * The part number this instance orders, if fixed.
   */
  protected ?string $fixedPartNumber = NULL;

  /**
   * Constructs an AddByPartNumberForm.
   *
   * Services are protected, not readonly: cached forms are serialized.
   *
   * @param \Drupal\commerce_customer_part_number\QuickOrder\QuickOrderParser $parser
   *   The parser, for quantity validation.
   * @param \Drupal\commerce_customer_part_number\QuickOrder\PartNumberCartInterface $partNumberCart
   *   The cart service.
   */
  public function __construct(
    protected QuickOrderParser $parser,
    protected PartNumberCartInterface $partNumberCart,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(QuickOrderParser::class),
      $container->get(PartNumberCartInterface::class),
    );
  }

  /**
   * Fixes the part number, as the search results area does.
   *
   * Each fixed part number gets its own form ID, so the form can sit on a
   * page next to the free-text version (the block) without both processing
   * the same submission.
   *
   * @param string $part_number
   *   The part number.
   *
   * @return $this
   */
  public function setFixedPartNumber(string $part_number): static {
    $this->fixedPartNumber = $part_number;
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getBaseFormId() {
    return 'commerce_customer_part_number_add_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return $this->fixedPartNumber === NULL
      ? 'commerce_customer_part_number_add_form'
      : 'commerce_customer_part_number_add_form_' . hash('crc32b', $this->fixedPartNumber);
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
    $part_number = $this->fixedPartNumber;
    $form['#attributes']['class'][] = 'customer-part-number-add-form';
    if ($part_number !== NULL) {
      $form['part_number'] = [
        '#type' => 'value',
        '#value' => $part_number,
      ];
    }
    else {
      $form['part_number'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Your part number'),
        '#required' => TRUE,
        '#maxlength' => PartNumberNormalizerInterface::MAX_LENGTH,
        '#size' => 20,
        '#autocomplete_route_name' => 'commerce_customer_part_number.autocomplete',
        '#attributes' => ['spellcheck' => 'false'],
      ];
    }
    $form['quantity'] = [
      '#type' => 'number',
      '#title' => $this->t('Quantity'),
      '#default_value' => 1,
      '#min' => 0.01,
      '#max' => (float) QuickOrderParser::MAX_QUANTITY,
      '#step' => 'any',
      '#size' => 6,
      '#required' => TRUE,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add to cart'),
      '#button_type' => 'primary',
    ];
    if ($part_number !== NULL) {
      // The button sits beside a message, not beside a field that names the
      // product, so its accessible name carries the part number (WCAG 2.4.6).
      // The visible words come first so voice control still works
      // (WCAG 2.5.3).
      $form['actions']['submit']['#attributes']['aria-label'] = $this->t('Add to cart, part number @part_number', ['@part_number' => $part_number]);
    }
    // The markup depends on nothing but the fixed part number, which the
    // search area caches per owner. Without opting in, core makes every page
    // that shows this form (the block can be on all of them) uncacheable.
    $form['#cache']['max-age'] = Cache::PERMANENT;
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
    if ($form_state->hasAnyErrors()) {
      return;
    }
    $quantity = $this->parser->normalizeQuantity((string) $form_state->getValue('quantity'));
    if ($quantity === NULL) {
      $form_state->setErrorByName('quantity', $this->t('Enter a quantity greater than zero, with at most two decimals.'));
      return;
    }
    $prepared = $this->partNumberCart->prepare([
      [
        'line' => 1,
        'part_number' => trim((string) $form_state->getValue('part_number')),
        'quantity' => $quantity,
      ],
    ]);
    if ($prepared['errors']) {
      // The cart service phrases errors for pasted lines; one field needs
      // no line number.
      $form_state->setErrorByName('part_number', $prepared['errors'][0]['message']);
      return;
    }
    $form_state->setTemporaryValue('prepared_items', $prepared['items']);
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
    $items = $form_state->getTemporaryValue('prepared_items') ?: [];
    $saved = $this->partNumberCart->add($items);
    if ($saved) {
      $this->messenger()->addStatus($this->t('@product was added to your cart. @link', [
        '@product' => $saved[0]->label(),
        '@link' => Link::fromTextAndUrl($this->t('View cart'), Url::fromRoute('commerce_cart.page'))->toString(),
      ]));
    }
  }

}
