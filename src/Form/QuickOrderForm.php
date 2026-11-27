<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\QuickOrder\PartNumberCartInterface;
use Drupal\commerce_customer_part_number\QuickOrder\QuickOrderParser;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Orders several products at once by pasting the customer's part numbers.
 *
 * All or nothing: if any line is wrong, nothing is added and every problem
 * is listed, so a buyer pasting a 60-line requisition fixes it once rather
 * than discovering half an order in the cart.
 */
class QuickOrderForm extends FormBase {

  /**
   * Constructs a QuickOrderForm.
   *
   * Services are protected, not readonly: cached forms are serialized.
   *
   * @param \Drupal\commerce_customer_part_number\QuickOrder\QuickOrderParser $parser
   *   The parser.
   * @param \Drupal\commerce_customer_part_number\QuickOrder\PartNumberCartInterface $partNumberCart
   *   The cart service.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  public function __construct(
    protected QuickOrderParser $parser,
    protected PartNumberCartInterface $partNumberCart,
    protected RendererInterface $renderer,
    ConfigFactoryInterface $config_factory,
  ) {
    $this->configFactory = $config_factory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(QuickOrderParser::class),
      $container->get(PartNumberCartInterface::class),
      $container->get('renderer'),
      $container->get('config.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'commerce_customer_part_number_quick_order';
  }

  /**
   * Gets the line limit.
   *
   * @return int
   *   The most lines one submission may order.
   */
  protected function getMaxLines(): int {
    return max(1, (int) $this->config('commerce_customer_part_number.settings')->get('quick_order_max_lines'));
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
    $form['lines'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Your part numbers and quantities'),
      '#description' => $this->t('One product per line: your part number, then a comma, semicolon or tab, then the quantity (1 if left out). You can paste two columns straight from a spreadsheet. A tab is used before a semicolon, and a semicolon before a comma, so part numbers can contain commas and quantities can use a decimal comma ("AB-1; 2,5"). Up to @max lines.', ['@max' => $this->getMaxLines()]),
      '#rows' => 10,
      '#required' => TRUE,
      '#attributes' => [
        'autocomplete' => 'off',
        'spellcheck' => 'false',
      ],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add to cart'),
      '#button_type' => 'primary',
    ];
    $form['#cache']['tags'][] = 'config:commerce_customer_part_number.settings';
    // Nothing here depends on the customer; opting in keeps core from
    // making the page uncacheable for every form with a CSRF token.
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
    $parsed = $this->parser->parse((string) $form_state->getValue('lines'), $this->getMaxLines());
    // Check every line that parsed, so one submission lists every problem.
    $prepared = $this->partNumberCart->prepare($parsed['lines']);
    $errors = array_merge($parsed['errors'], $prepared['errors']);
    if ($errors) {
      usort($errors, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
      $list = [
        '#theme' => 'item_list',
        '#title' => $this->formatPlural(count($errors), 'Nothing was added. Fix this line and try again:', 'Nothing was added. Fix these @count problems and try again:'),
        '#items' => array_map(fn (array $error) => $error['line'] > 0
          ? $this->t('Line @line: @message', ['@line' => $error['line'], '@message' => $error['message']])
          : $error['message'], $errors),
      ];
      $form_state->setErrorByName('lines', $this->renderer->renderInIsolation($list));
      return;
    }
    if (!$prepared['items']) {
      $form_state->setErrorByName('lines', $this->t('Enter at least one part number.'));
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
    $this->messenger()->addStatus($this->formatPlural(count($saved), 'Added 1 line to your cart. @link', 'Added @count lines to your cart. @link', [
      '@link' => Link::fromTextAndUrl($this->t('View cart'), Url::fromRoute('commerce_cart.page'))->toString(),
    ]));
  }

}
