<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\ConfigTarget;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\RedundantEditableConfigNamesTrait;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configures matching, where part numbers are shown, and the limits.
 */
class SettingsForm extends ConfigFormBase {

  use RedundantEditableConfigNamesTrait;

  /**
   * Constructs a SettingsForm.
   *
   * Services are protected, not readonly: cached forms are serialized.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\KeyRebuilderInterface $keyRebuilder
   *   The key rebuilder.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeyRebuilderInterface $keyRebuilder,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('entity_type.manager'),
      $container->get(KeyRebuilderInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'commerce_customer_part_number_settings';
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
    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label shown to customers'),
      '#description' => $this->t('Used on product pages, in the cart, on orders and in the order receipt.'),
      '#config_target' => 'commerce_customer_part_number.settings:label',
      '#required' => TRUE,
      '#maxlength' => 64,
    ];

    $form['matching'] = [
      '#type' => 'details',
      '#title' => $this->t('Matching'),
      '#description' => $this->t('Which differences between two spellings still count as the same part number, for uniqueness, search, autocomplete, the quick order and imports. Customers always see their own spelling. Changing these rules updates every stored part number; two part numbers of one customer that become the same are listed in the status report.'),
      '#open' => TRUE,
    ];
    $form['matching']['case_sensitive'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Upper and lower case letters are different'),
      '#description' => $this->t('Unchecked, "ab-100" finds "AB-100".'),
      '#config_target' => 'commerce_customer_part_number.settings:matching.case_sensitive',
    ];
    $form['matching']['ignore_spaces'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ignore spaces'),
      '#description' => $this->t('Checked, "AB 100" finds "AB100". Spaces at either end and repeated spaces never count.'),
      '#config_target' => 'commerce_customer_part_number.settings:matching.ignore_spaces',
    ];
    $form['matching']['ignored_characters'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Characters to ignore'),
      '#description' => $this->t('Type each character once, with nothing between them. For example <code>-./</code> makes "AB-100", "AB.100" and "AB100" the same part number. Leave empty when punctuation tells parts apart.'),
      '#maxlength' => 32,
      '#size' => 16,
      '#config_target' => 'commerce_customer_part_number.settings:matching.ignored_characters',
    ];
    $form['matching']['unicode_compatibility'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Treat full-width and half-width forms as the same'),
      '#description' => $this->t('Full-width Latin letters, digits and punctuation, as East Asian input methods type them, match their normal forms (Ａ and A).'),
      '#config_target' => 'commerce_customer_part_number.settings:matching.unicode_compatibility',
    ];
    $form['matching']['unicode_nfkc'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Treat all Unicode variants of a character as the same'),
      '#description' => class_exists(\Normalizer::class)
        ? $this->t('Also accents typed as one or two characters, ligatures, superscripts and Roman numeral characters (Unicode NFKC). Be careful: "AB²" becomes the same part as "AB2", and "Ⅷ" the same as "VIII".')
        : $this->t('Needs the PHP intl extension, which is missing; only the full-width forms above are matched until it is installed.'),
      '#config_target' => 'commerce_customer_part_number.settings:matching.unicode_nfkc',
    ];

    $options = [];
    $configured = (array) $this->config('commerce_customer_part_number.settings')->get('order_item_views');
    foreach ($this->entityTypeManager->getStorage('view')->loadMultiple() as $view) {
      // Views already chosen stay listed, so saving never drops them.
      if ($this->listsOrderItems($view) || in_array($view->id(), $configured, TRUE)) {
        $options[$view->id()] = $this->t('@label (@id)', ['@label' => $view->label(), '@id' => $view->id()]);
      }
    }
    ksort($options);
    $form['order_item_views'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Add a part number column to these cart, checkout and order item views'),
      '#description' => $this->t('The column comes after the product and disappears when no line has a part number. Clear a view to place the "Customer part number" field yourself in Views.'),
      '#options' => $options,
      '#config_target' => new ConfigTarget(
        'commerce_customer_part_number.settings',
        'order_item_views',
        // A named method, not a closure: the form is serialized when the
        // matching change starts a batch.
        toConfig: [static::class, 'viewIdsToConfig'],
      ),
    ];
    $form['receipt'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show part numbers in the order receipt email'),
      '#description' => $this->t("Applies while the theme uses Commerce's own receipt template. A theme with its own receipt template prints the customer_part_numbers variable instead."),
      '#config_target' => 'commerce_customer_part_number.settings:receipt',
    ];
    $form['quick_order_max_lines'] = [
      '#type' => 'number',
      '#title' => $this->t('Most lines in one quick order'),
      '#min' => 1,
      '#max' => 500,
      '#config_target' => 'commerce_customer_part_number.settings:quick_order_max_lines',
    ];
    $form['import_max_rows'] = [
      '#type' => 'number',
      '#title' => $this->t('Most rows in one CSV import'),
      '#description' => $this->t('Larger files are refused before anything is written. Duplicate detection keeps one small database row per file row while the import runs.'),
      '#min' => 1,
      '#max' => 1000000,
      '#config_target' => 'commerce_customer_part_number.settings:import_max_rows',
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * Submits the form, then updates stored keys if the matching changed.
   *
   * @param mixed[] $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    parent::submitForm($form, $form_state);
    if (!$this->keyRebuilder->isCurrent()) {
      $this->keyRebuilder->setBatch();
    }
  }

  /**
   * Checks whether a view lists order items the column can be added to.
   *
   * Order item views qualify, and order views with an order items
   * relationship, which is how Commerce's cart and checkout views list
   * their lines.
   *
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $view
   *   The view config entity.
   *
   * @return bool
   *   TRUE when the column can be added.
   */
  protected function listsOrderItems(ConfigEntityInterface $view): bool {
    $base_table = $view->get('base_table');
    if ($base_table === 'commerce_order_item') {
      return TRUE;
    }
    if ($base_table !== 'commerce_order') {
      return FALSE;
    }
    foreach ((array) $view->get('display') as $display) {
      foreach ((array) ($display['display_options']['relationships'] ?? []) as $relationship) {
        if (is_array($relationship) && ($relationship['table'] ?? '') === 'commerce_order__order_items') {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Turns the checkboxes' value into the configured list of view IDs.
   *
   * @param array<string, string|int> $value
   *   Checkboxes submit [id => id] for checked boxes and [id => 0] for the
   *   rest.
   *
   * @return string[]
   *   The checked view IDs, sorted.
   */
  public static function viewIdsToConfig(array $value): array {
    $ids = array_values(array_filter($value, 'is_string'));
    sort($ids);
    return $ids;
  }

}
