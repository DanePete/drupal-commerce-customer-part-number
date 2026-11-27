<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\views\area;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Form\AddByPartNumberForm;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\views\Attribute\ViewsArea;
use Drupal\views\Plugin\views\area\AreaPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Surfaces the product behind a customer's own part number in search results.
 *
 * Works on any view with a text exposed filter, Search API or not, because
 * it reads the typed keywords rather than changing the query: the shared
 * index never learns anyone's part numbers. The match is looked up for the
 * current owner only and is cached per owner.
 */
#[ViewsArea('commerce_customer_part_number_match')]
class PartNumberMatch extends AreaPluginBase implements CacheableDependencyInterface {

  /**
   * The owner resolver.
   */
  protected ChainOwnerResolverInterface $ownerResolver;

  /**
   * The lookup.
   */
  protected PartNumberLookupInterface $lookup;

  /**
   * The form builder.
   */
  protected FormBuilderInterface $formBuilder;

  /**
   * The current user.
   */
  protected AccountInterface $currentUser;

  /**
   * The class resolver.
   */
  protected ClassResolverInterface $classResolver;

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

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
    $instance->ownerResolver = $container->get(ChainOwnerResolverInterface::class);
    $instance->lookup = $container->get(PartNumberLookupInterface::class);
    $instance->formBuilder = $container->get('form_builder');
    $instance->currentUser = $container->get('current_user');
    $instance->requestStack = $container->get('request_stack');
    $instance->classResolver = $container->get('class_resolver');
    return $instance;
  }

  /**
   * Defines the options.
   *
   * @return array<string, mixed>
   *   The option definitions.
   */
  protected function defineOptions(): array {
    $options = parent::defineOptions();
    $options['identifier'] = ['default' => 'keys'];
    $options['add_to_cart'] = ['default' => TRUE];
    return $options;
  }

  /**
   * Builds the options form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function buildOptionsForm(&$form, FormStateInterface $form_state): void {
    parent::buildOptionsForm($form, $form_state);
    $form['identifier'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Keywords query parameter'),
      '#description' => $this->t('The URL query parameter that holds the search keywords, usually the identifier of the full-text exposed filter (for example "keys" or "search_api_fulltext").'),
      '#default_value' => $this->options['identifier'],
      '#required' => TRUE,
      '#pattern' => '[A-Za-z0-9_\-\[\]]+',
    ];
    $form['add_to_cart'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show an add to cart button'),
      '#default_value' => $this->options['add_to_cart'],
    ];
  }

  /**
   * Renders the area.
   *
   * @param bool $empty
   *   Whether the view has no results.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render($empty = FALSE): array {
    $cacheability = CacheableMetadata::createFromObject($this);
    $build = [];
    if (!$empty || !empty($this->options['empty'])) {
      $build = $this->buildMatch($cacheability);
    }
    $cacheability->applyTo($build);
    return $build;
  }

  /**
   * Builds the match for the current keywords and owner.
   *
   * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
   *   Collects the cacheability of the result.
   *
   * @return array<string, mixed>
   *   The render array, or an empty array.
   */
  protected function buildMatch(CacheableMetadata $cacheability): array {
    if (!$this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::VIEW_OWN) && !$this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
      return [];
    }
    $owner = $this->ownerResolver->resolveCurrent();
    if (!$owner) {
      return [];
    }
    $cacheability->addCacheTags([CustomerPartNumber::ownerCacheTag($owner)]);

    $identifier = (string) $this->options['identifier'];
    $input = $this->view->getExposedInput()[$identifier] ?? $this->requestStack->getCurrentRequest()?->query->all()[$identifier] ?? '';
    if (!is_string($input)) {
      return [];
    }
    $keys = trim($input);
    if ($keys === '' || mb_strlen($keys) > 128) {
      return [];
    }
    $mapping = $this->lookup->findByPartNumber($owner, $keys);
    $variation = $mapping?->getVariation();
    if (!$mapping || !$variation) {
      return [];
    }
    $access = $variation->access('view', $this->currentUser, TRUE);
    $cacheability->addCacheableDependency($access)->addCacheableDependency($mapping)->addCacheableDependency($variation);
    if (!$access->isAllowed()) {
      return [];
    }

    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['customer-part-number-match']],
      'message' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('Your part number %part_number is <a href=":url">@product</a> (SKU @sku).', [
          '%part_number' => $mapping->getPartNumber(),
          ':url' => $variation->toUrl()->toString(),
          '@product' => $variation->label(),
          '@sku' => $variation->getSku(),
        ]),
      ],
    ];
    if ($this->options['add_to_cart']) {
      $form = $this->classResolver->getInstanceFromDefinition(AddByPartNumberForm::class);
      $build['form'] = $this->formBuilder->getForm($form->setFixedPartNumber($mapping->getPartNumber()));
    }
    return $build;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return [
      'url.query_args:' . $this->options['identifier'],
      CustomerPartNumberAccessControlHandler::OWNER_CONTEXT,
      'user.permissions',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    // Views output caches only know tags declared here, so any part number
    // change has to invalidate them; render-time tags are per owner.
    return ['commerce_customer_part_number_list'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge() {
    return Cache::PERMANENT;
  }

  /**
   * Summarizes the area in the Views UI.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The summary.
   */
  public function adminSummary(): TranslatableMarkup {
    return new TranslatableMarkup('Part number match on "@identifier"', ['@identifier' => $this->options['identifier']]);
  }

}
