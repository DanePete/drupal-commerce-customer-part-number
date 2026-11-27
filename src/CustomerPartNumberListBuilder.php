<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Form\PartNumberFilterForm;
use Drupal\commerce_customer_part_number\Hook\QueryHooks;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Lists part numbers for administrators, or one customer's own.
 *
 * The query is access-checked (so the query access handler scopes it to the
 * viewer's owner for anyone but an administrator) and, on the self-service
 * page, additionally pinned to the page's owner.
 */
class CustomerPartNumberListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected $limit = 50;

  /**
   * The owner the list is pinned to, on the self-service page.
   */
  protected ?PartNumberOwner $owner = NULL;

  /**
   * The user whose page this is, on the self-service page.
   */
  protected ?UserInterface $routeUser = NULL;

  /**
   * Constructs a CustomerPartNumberListBuilder.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type.
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The storage.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\Core\Form\FormBuilderInterface $formBuilder
   *   The form builder.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   * @param \Drupal\commerce_customer_part_number\PartNumberNormalizerInterface $normalizer
   *   The normalizer.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    EntityStorageInterface $storage,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected DateFormatterInterface $dateFormatter,
    protected FormBuilderInterface $formBuilder,
    protected RequestStack $requestStack,
    protected AccountInterface $currentUser,
    protected PartNumberNormalizerInterface $normalizer,
  ) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type) {
    return new static(
      $entity_type,
      $container->get('entity_type.manager')->getStorage($entity_type->id()),
      $container->get('entity_type.manager'),
      $container->get('date.formatter'),
      $container->get('form_builder'),
      $container->get('request_stack'),
      $container->get('current_user'),
      $container->get(PartNumberNormalizerInterface::class),
    );
  }

  /**
   * Pins the list to one customer's own page.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user whose page this is.
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner|null $owner
   *   The owner that user shops as; NULL lists nothing.
   *
   * @return $this
   */
  public function setSelfService(UserInterface $user, ?PartNumberOwner $owner): static {
    $this->routeUser = $user;
    $this->owner = $owner;
    return $this;
  }

  /**
   * Loads the IDs for the current page, filtered.
   *
   * @return int[]|string[]
   *   The IDs.
   */
  protected function getEntityIds(): array {
    if ($this->routeUser && !$this->owner) {
      return [];
    }
    $query = $this->getStorage()->getQuery()
      ->accessCheck(TRUE)
      ->sort('part_number_normalized')
      ->sort('id')
      ->pager($this->limit);
    if ($this->owner) {
      $query->condition('owner_type', $this->owner->entityTypeId)
        ->condition('owner_id', $this->owner->id);
    }
    $request = $this->requestStack->getCurrentRequest();
    $part_number = $request ? trim((string) $request->query->get('part_number', '')) : '';
    $sku = $request ? trim((string) $request->query->get('sku', '')) : '';
    $customer = $request ? (string) $request->query->get('customer', '') : '';
    if ($part_number !== '') {
      // Not CONTAINS: on this case-sensitive column the entity query uses
      // "LIKE BINARY", which SQLite emulates without honoring escaped "_" and
      // "%". QueryHooks adds a plain LIKE on the normalized key instead.
      $query->addTag(QueryHooks::CONTAINS_TAG)
        ->addMetaData(QueryHooks::CONTAINS_TAG, $this->normalizer->normalize($part_number));
    }
    if ($sku !== '') {
      $query->condition('variation.entity:commerce_product_variation.sku', $sku, 'CONTAINS');
    }
    if (!$this->routeUser && ctype_digit($customer)) {
      $query->condition('owner_type', 'user')->condition('owner_id', (int) $customer);
    }
    return $query->execute();
  }

  /**
   * Class for cells that show an identifier, which must not be hyphenated.
   */
  protected const ID_CLASS = 'commerce-customer-part-number-id';

  /**
   * Builds the table header.
   *
   * @return array<string, mixed>
   *   The header.
   */
  public function buildHeader(): array {
    // Core's responsive tables hide low-priority columns on narrow screens,
    // so a phone shows the part number, product and operations.
    $header = [];
    if (!$this->routeUser) {
      $header['customer'] = ['data' => $this->t('Customer'), 'class' => ['priority-medium']];
    }
    $header['part_number'] = $this->t('Part number');
    $header['product'] = $this->t('Product');
    $header['description'] = ['data' => $this->t('Description'), 'class' => ['priority-low']];
    $header['changed'] = ['data' => $this->t('Updated'), 'class' => ['priority-low']];
    return $header + parent::buildHeader();
  }

  /**
   * Builds a table row.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The part number.
   *
   * @return array<string, mixed>
   *   The row.
   */
  public function buildRow(EntityInterface $entity): array {
    assert($entity instanceof CustomerPartNumberInterface);
    $row = [];
    if (!$this->routeUser) {
      $row['customer'] = ['data' => $this->ownerLabel($entity), 'class' => [self::ID_CLASS]];
    }
    $row['part_number'] = ['data' => $entity->getPartNumber(), 'class' => [self::ID_CLASS]];
    $variation = $entity->getVariation();
    if ($variation) {
      $label = $this->t('@sku: @title', ['@sku' => $variation->getSku(), '@title' => $variation->label()]);
      $row['product'] = $variation->access('view') ? Link::fromTextAndUrl($label, $variation->toUrl())->toString() : $label;
    }
    else {
      $row['product'] = $this->t('Deleted product');
    }
    $row['description'] = $entity->getDescription();
    $row['changed'] = $this->dateFormatter->format($entity->getChangedTime(), 'short');
    return $row + parent::buildRow($entity);
  }

  /**
   * Describes the owner of a part number.
   *
   * @param \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface $entity
   *   The part number.
   *
   * @return mixed
   *   A link, a label or a placeholder.
   */
  protected function ownerLabel(CustomerPartNumberInterface $entity): mixed {
    $owner = $entity->getPartNumberOwner();
    if (!$owner || !$this->entityTypeManager->hasDefinition($owner->entityTypeId)) {
      return $this->t('Unknown');
    }
    $owner_entity = $this->entityTypeManager->getStorage($owner->entityTypeId)->load($owner->id);
    if (!$owner_entity) {
      return $this->t('Deleted customer');
    }
    return $owner_entity->hasLinkTemplate('canonical') ? $owner_entity->toLink()->toString() : $owner_entity->label();
  }

  /**
   * Gets the operations, kept on the self-service pages when listed there.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The part number.
   * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
   *   Collects the cacheability of the access checks.
   *
   * @return array<string, array<string, mixed>>
   *   The operations.
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = parent::getDefaultOperations($entity, $cacheability);
    if ($this->routeUser) {
      // Self-service operations stay on the customer's own pages.
      $parameters = ['user' => $this->routeUser->id(), 'commerce_customer_part_number' => $entity->id()];
      if (isset($operations['edit'])) {
        $operations['edit']['url'] = Url::fromRoute('commerce_customer_part_number.user_edit', $parameters);
      }
      if (isset($operations['delete'])) {
        $operations['delete']['url'] = Url::fromRoute('commerce_customer_part_number.user_delete', $parameters);
      }
    }
    return $operations;
  }

  /**
   * Renders the filters and the table.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function render(): array {
    $build['filters'] = $this->formBuilder->getForm(PartNumberFilterForm::class, $this->routeUser === NULL);
    $build += parent::render();
    $build['table']['#caption'] = $this->routeUser ? $this->t('Your part numbers') : $this->t('Customer part numbers');
    $build['#attached']['library'][] = 'commerce_customer_part_number/part_numbers';
    $query = $this->requestStack->getCurrentRequest()?->query;
    $filtered = $query && ($query->get('part_number', '') !== '' || $query->get('sku', '') !== '' || $query->get('customer', '') !== '');
    if ($filtered) {
      $build['table']['#empty'] = $this->t('No part numbers match these filters.');
    }
    else {
      $build['table']['#empty'] = $this->routeUser
        ? $this->t('You have no part numbers yet.')
        : $this->t('There are no customer part numbers yet.');
    }
    $build['#cache']['contexts'][] = 'url.query_args';
    $build['#cache']['contexts'][] = CustomerPartNumberAccessControlHandler::OWNER_CONTEXT;
    if ($this->owner) {
      $build['#cache']['tags'][] = CustomerPartNumber::ownerCacheTag($this->owner);
    }
    return $build;
  }

}
