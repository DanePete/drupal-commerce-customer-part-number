<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\views\filter;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\FilterPluginBase;
use Drupal\views\Plugin\views\query\Sql;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filters product variations by the current customer's part numbers.
 *
 * Lets a site build "My catalogue" (variations I have a part number for) or
 * a part number search box on a variation view. The subquery is always
 * bound to the owner the viewer shops as, so the filter can never match on
 * another customer's numbers.
 */
#[ViewsFilter('commerce_customer_part_number_current')]
class CurrentCustomerPartNumber extends FilterPluginBase {

  /**
   * {@inheritdoc}
   */
  protected $alwaysMultiple = TRUE;

  /**
   * The database connection.
   */
  protected Connection $connection;

  /**
   * The owner resolver.
   */
  protected ChainOwnerResolverInterface $ownerResolver;

  /**
   * The normalizer.
   */
  protected PartNumberNormalizerInterface $normalizer;

  /**
   * The current user.
   */
  protected AccountInterface $currentUser;

  /**
   * Creates the plugin.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   *
   * @return static
   *   The plugin.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->connection = $container->get('database');
    $instance->ownerResolver = $container->get(ChainOwnerResolverInterface::class);
    $instance->normalizer = $container->get(PartNumberNormalizerInterface::class);
    $instance->currentUser = $container->get('current_user');
    return $instance;
  }

  /**
   * Gets the operators.
   *
   * @return array<string, array{title: \Drupal\Core\StringTranslation\TranslatableMarkup, values: int}>
   *   Operator definitions keyed by operator.
   */
  protected function operators(): array {
    return [
      'has' => ['title' => $this->t('Has a part number'), 'values' => 0],
      'not' => ['title' => $this->t('Has no part number'), 'values' => 0],
      '=' => ['title' => $this->t('Part number is'), 'values' => 1],
      'starts' => ['title' => $this->t('Part number starts with'), 'values' => 1],
      'contains' => ['title' => $this->t('Part number contains'), 'values' => 1],
    ];
  }

  /**
   * Defines the options.
   *
   * @return array<string, mixed>
   *   The option definitions.
   */
  protected function defineOptions(): array {
    $options = parent::defineOptions();
    $options['operator']['default'] = 'has';
    $options['value']['default'] = '';
    return $options;
  }

  /**
   * Lists the operators for the operator select.
   *
   * @param string $which
   *   Which operator property to list; only titles exist.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Operator titles keyed by operator.
   */
  public function operatorOptions($which = 'title'): array {
    $options = [];
    foreach ($this->operators() as $id => $info) {
      $options[$id] = $info['title'];
    }
    return $options;
  }

  /**
   * Builds the part number field.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function valueForm(&$form, FormStateInterface $form_state): void {
    $form['value'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Part number'),
      '#size' => 30,
      '#maxlength' => PartNumberNormalizerInterface::MAX_LENGTH,
      '#default_value' => is_string($this->value) ? $this->value : '',
    ];
    if (!$form_state->get('exposed')) {
      $form['value']['#states'] = [
        'invisible' => [
          ':input[name="options[operator]"]' => [['value' => 'has'], ['value' => 'not']],
        ],
      ];
    }
  }

  /**
   * Decides whether the exposed input applies the filter.
   *
   * @param array<string, mixed> $input
   *   The exposed input.
   *
   * @return bool
   *   TRUE to filter.
   */
  public function acceptExposedInput($input): bool {
    $accepted = parent::acceptExposedInput($input);
    // The value-less operators apply whether or not anything was typed.
    return $accepted || in_array($this->operator, ['has', 'not'], TRUE);
  }

  /**
   * Summarizes the filter in the Views UI.
   *
   * @return string|\Drupal\Core\StringTranslation\TranslatableMarkup
   *   The summary.
   */
  public function adminSummary(): string|TranslatableMarkup {
    if ($this->isAGroup()) {
      return $this->t('grouped');
    }
    if (!empty($this->options['exposed'])) {
      return $this->t('exposed');
    }
    $operators = $this->operatorOptions();
    $summary = (string) ($operators[$this->operator] ?? $this->operator);
    if ($this->operators()[$this->operator]['values'] ?? 0) {
      $summary .= ' ' . (is_string($this->value) ? $this->value : '');
    }
    return $summary;
  }

  /**
   * Adds the owner-scoped part number condition.
   */
  public function query(): void {
    $this->ensureMyTable();
    // Variation tables are SQL; the subquery below needs the SQL query plugin.
    assert($this->query instanceof Sql);
    $field = $this->tableAlias . '.' . $this->realField;
    $operator = isset($this->operators()[$this->operator]) ? $this->operator : 'has';
    $value = is_array($this->value) ? (string) reset($this->value) : (string) $this->value;
    $key = $this->normalizer->normalize($value);
    if ($key === '' && $this->operators()[$operator]['values']) {
      // Nothing typed: behave like "has a part number".
      $operator = 'has';
    }

    $owner = NULL;
    if ($this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::VIEW_OWN) || $this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
      $owner = $this->ownerResolver->resolveCurrent();
    }
    if (!$owner) {
      if ($operator !== 'not') {
        // No owner, no part numbers: nothing can match.
        $this->query->addWhereExpression($this->options['group'], '1 = 0');
      }
      return;
    }

    // A correlated IN () keeps the result one row per variation, however many
    // part numbers match; every value is a placeholder.
    $type = $this->placeholder();
    $id = $this->placeholder();
    $args = [$type => $owner->entityTypeId, $id => $owner->id];
    $snippet = "SELECT [ccpn].[variation] FROM {commerce_customer_part_number} [ccpn] WHERE [ccpn].[owner_type] = $type AND [ccpn].[owner_id] = $id";
    if (in_array($operator, ['=', 'starts', 'contains'], TRUE)) {
      $match = $this->placeholder();
      if ($operator === '=') {
        $snippet .= " AND [ccpn].[part_number_normalized] = $match";
      }
      else {
        // Drivers spell LIKE differently (SQLite needs an ESCAPE clause,
        // PostgreSQL uses ILIKE); ask the driver, as the query builder does.
        $like = $this->connection->mapConditionOperator('LIKE') ?? [];
        $snippet .= ' AND [ccpn].[part_number_normalized] ' . ($like['operator'] ?? 'LIKE') . ' ' . $match . ($like['postfix'] ?? '');
        // That LIKE ignores case on SQLite and PostgreSQL, while the keys
        // keep it when the matching rules make case significant. REPLACE()
        // is exact on every database: the key must occur in the stored key
        // as typed, and for "starts" right after a leading marker character
        // that no key contains.
        $column = '[ccpn].[part_number_normalized]';
        $exact = $this->placeholder();
        $args[$exact] = $key;
        if ($operator === 'starts') {
          [$m1, $m2, $m3] = [$this->placeholder(), $this->placeholder(), $this->placeholder()];
          $args += [$m1 => "\x01", $m2 => "\x01", $m3 => "\x01"];
          $snippet .= " AND REPLACE(CONCAT($m1, $column), CONCAT($m2, $exact), '') <> CONCAT($m3, $column)";
        }
        else {
          $snippet .= " AND REPLACE($column, $exact, '') <> $column";
        }
      }
      $args[$match] = match ($operator) {
        '=' => $key,
        'starts' => $this->connection->escapeLike($key) . '%',
        'contains' => '%' . $this->connection->escapeLike($key) . '%',
      };
    }
    $this->query->addWhereExpression($this->options['group'], $field . ($operator === 'not' ? ' NOT IN ' : ' IN ') . '(' . $snippet . ')', $args);
  }

  /**
   * Gets the cache contexts.
   *
   * @return string[]
   *   The contexts.
   */
  public function getCacheContexts(): array {
    return Cache::mergeContexts(parent::getCacheContexts(), [
      CustomerPartNumberAccessControlHandler::OWNER_CONTEXT,
      'user.permissions',
    ]);
  }

  /**
   * Gets the cache tags.
   *
   * @return string[]
   *   The tags.
   */
  public function getCacheTags(): array {
    return Cache::mergeTags(parent::getCacheTags(), ['commerce_customer_part_number_list']);
  }

}
