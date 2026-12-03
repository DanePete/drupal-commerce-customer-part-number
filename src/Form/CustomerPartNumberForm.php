<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Entity\ContentEntityForm;
use Drupal\Core\Entity\EntityConstraintViolationListInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Adds and edits a customer part number.
 *
 * Two modes. Under /user/{user}/part-numbers the owner is whoever that user
 * shops as and cannot be changed. Under /admin, an administrator picks the
 * customer. In both, the product picker only lists products the current
 * user may view, and the choice is re-checked on submit, because an
 * autocomplete value can be typed by hand.
 */
class CustomerPartNumberForm extends ContentEntityForm {

  /**
   * The owner resolver.
   *
   * Protected and not readonly: cached forms are serialized on AJAX.
   */
  protected ChainOwnerResolverInterface $ownerResolver;

  /**
   * Constructs a CustomerPartNumberForm.
   *
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entity_repository
   *   The entity repository.
   * @param \Drupal\Core\Entity\EntityTypeBundleInfoInterface $entity_type_bundle_info
   *   The bundle info.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $owner_resolver
   *   The owner resolver.
   */
  public function __construct(EntityRepositoryInterface $entity_repository, EntityTypeBundleInfoInterface $entity_type_bundle_info, TimeInterface $time, ChainOwnerResolverInterface $owner_resolver) {
    parent::__construct($entity_repository, $entity_type_bundle_info, $time);
    $this->ownerResolver = $owner_resolver;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity.repository'),
      $container->get('entity_type.bundle.info'),
      $container->get('datetime.time'),
      $container->get(ChainOwnerResolverInterface::class),
    );
  }

  /**
   * Gets the user from a self-service route, if this is one.
   *
   * @return \Drupal\user\UserInterface|null
   *   The user whose part numbers are being managed.
   */
  protected function getRouteUser(): ?UserInterface {
    $user = $this->getRouteMatch()->getParameter('user');
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Checks whether the administrator customer picker is shown.
   *
   * @return bool
   *   TRUE on the admin routes for users who may administer part numbers.
   */
  protected function isAdminMode(): bool {
    return $this->getRouteUser() === NULL && $this->currentUser()->hasPermission('administer commerce_customer_part_number');
  }

  /**
   * {@inheritdoc}
   */
  public function getEntityFromRouteMatch(RouteMatchInterface $route_match, $entity_type_id) {
    $entity = parent::getEntityFromRouteMatch($route_match, $entity_type_id);
    if (!$entity instanceof CustomerPartNumberInterface || !$entity->isNew()) {
      return $entity;
    }
    $user = $route_match->getParameter('user');
    $owner = NULL;
    if ($user instanceof UserInterface) {
      $owner = $this->ownerResolver->resolveForAccount($user);
    }
    elseif (!$this->currentUser()->hasPermission('administer commerce_customer_part_number')) {
      // A customer who reaches the generic add form can only ever add to
      // their own part numbers.
      $owner = $this->ownerResolver->resolveCurrent();
    }
    if ($owner) {
      $entity->setPartNumberOwner($owner);
    }
    // "Add your part number" on a product page names the variation; only a
    // product the user can open is taken.
    $variation_id = $this->getRequest()->query->get('variation');
    if (is_numeric($variation_id)) {
      $variation = $this->entityTypeManager->getStorage('commerce_product_variation')->load((int) $variation_id);
      if ($variation instanceof ProductVariationInterface && $variation->access('view', $this->currentUser())) {
        $entity->setVariation($variation);
      }
    }
    return $entity;
  }

  /**
   * Builds the entity form.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function form(array $form, FormStateInterface $form_state): array {
    $form = parent::form($form, $form_state);
    $entity = $this->getEntity();
    assert($entity instanceof CustomerPartNumberInterface);

    if ($this->isAdminMode()) {
      $owner = $entity->getPartNumberOwner();
      $types = $this->ownerResolver->getOwnerEntityTypeIds();
      $type = $owner->entityTypeId ?? (reset($types) ?: 'user');
      $default = $owner ? $this->entityTypeManager->getStorage($owner->entityTypeId)->load($owner->id) : NULL;
      if (count($types) > 1) {
        $options = [];
        foreach ($types as $type_id) {
          $options[$type_id] = $this->entityTypeManager->getDefinition($type_id)->getLabel();
        }
        $form['owner_type'] = [
          '#type' => 'select',
          '#title' => $this->t('Customer type'),
          '#options' => $options,
          '#default_value' => $type,
          '#weight' => -20,
        ];
      }
      foreach ($types as $type_id) {
        $form['owner_' . $type_id] = [
          '#type' => 'entity_autocomplete',
          '#title' => $this->t('Customer'),
          '#description' => $this->t('The customer this part number belongs to.'),
          '#target_type' => $type_id,
          '#default_value' => $default && $default->getEntityTypeId() === $type_id ? $default : NULL,
          '#required' => count($types) === 1,
          '#weight' => -19,
        ];
        if (count($types) > 1) {
          $form['owner_' . $type_id]['#states'] = [
            'visible' => [':input[name="owner_type"]' => ['value' => $type_id]],
          ];
        }
      }
    }
    elseif (!$entity->getPartNumberOwner()) {
      // A self-service route for a user who resolves to no owner (for
      // example a site resolver that only knows organization members).
      $form['#access'] = FALSE;
      $this->messenger()->addError($this->t('This account cannot have part numbers.'));
    }
    return $form;
  }

  /**
   * Copies the submitted values, and the chosen customer, to the entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state): void {
    parent::copyFormValuesToEntity($entity, $form, $form_state);
    assert($entity instanceof CustomerPartNumberInterface);
    if (!$this->isAdminMode()) {
      return;
    }
    $types = $this->ownerResolver->getOwnerEntityTypeIds();
    $type = count($types) > 1 ? (string) $form_state->getValue('owner_type') : (string) reset($types);
    $id = $form_state->getValue('owner_' . $type);
    if (is_numeric($id) && (int) $id > 0) {
      $entity->setPartNumberOwner(new PartNumberOwner($type, (int) $id));
    }
    else {
      $entity->set('owner_id', NULL);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditedFieldNames(FormStateInterface $form_state) {
    $names = parent::getEditedFieldNames($form_state);
    if ($this->isAdminMode()) {
      $names[] = 'owner_type';
      $names[] = 'owner_id';
    }
    return $names;
  }

  /**
   * Flags violations, sending owner errors to the customer field.
   *
   * @param \Drupal\Core\Entity\EntityConstraintViolationListInterface $violations
   *   The violations.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function flagViolations(EntityConstraintViolationListInterface $violations, array $form, FormStateInterface $form_state): void {
    if ($this->isAdminMode()) {
      $types = $this->ownerResolver->getOwnerEntityTypeIds();
      $type = count($types) > 1 ? (string) $form_state->getValue('owner_type') : (string) reset($types);
      foreach (['owner_type', 'owner_id'] as $field_name) {
        foreach ($violations->getByField($field_name) as $violation) {
          $form_state->setErrorByName('owner_' . $type, $violation->getMessage());
        }
      }
    }
    parent::flagViolations($violations, $form, $form_state);
  }

  /**
   * Validates the entity, and that the product is one the user may see.
   *
   * @param mixed[] $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   *   The built entity.
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $entity = parent::validateForm($form, $form_state);
    // The autocomplete only offers viewable products, but its value can be
    // typed as "anything (ID)". Without this check a customer could map a
    // part number to an unpublished product and read its name back.
    if ($entity instanceof CustomerPartNumberInterface && !$this->currentUser()->hasPermission('administer commerce_customer_part_number')) {
      $variation = $entity->getVariation();
      if ($variation instanceof ProductVariationInterface && !$variation->access('view', $this->currentUser())) {
        $form_state->setErrorByName('variation', $this->t('Choose a product from the list.'));
      }
    }
    return $entity;
  }

  /**
   * Saves the part number and returns to its list.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return int
   *   SAVED_NEW or SAVED_UPDATED.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $entity = $this->getEntity();
    assert($entity instanceof CustomerPartNumberInterface);
    $status = parent::save($form, $form_state);
    $this->messenger()->addStatus($this->t('Saved the part number %part_number.', ['%part_number' => $entity->getPartNumber()]));
    $form_state->setRedirectUrl($this->getListUrl());
    return $status;
  }

  /**
   * Gets the list to return to.
   *
   * A customer may reach the entity's own add and edit pages too (a site's
   * View can link to them), but not the staff list behind them, so a
   * customer always goes back to their own list.
   *
   * @return \Drupal\Core\Url
   *   The self-service list or the admin collection.
   */
  protected function getListUrl(): Url {
    $user = $this->getRouteUser();
    if (!$user && !$this->currentUser()->hasPermission('administer commerce_customer_part_number')) {
      return Url::fromRoute('commerce_customer_part_number.user_list', ['user' => $this->currentUser()->id()]);
    }
    return $user
      ? Url::fromRoute('commerce_customer_part_number.user_list', ['user' => $user->id()])
      : Url::fromRoute('entity.commerce_customer_part_number.collection');
  }

  /**
   * Builds the actions, pointing delete at the self-service route.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The actions.
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $actions = parent::actions($form, $form_state);
    $user = $this->getRouteUser();
    $entity = $this->getEntity();
    if ($user && isset($actions['delete']) && !$entity->isNew()) {
      $actions['delete']['#url'] = Url::fromRoute('commerce_customer_part_number.user_delete', [
        'user' => $user->id(),
        'commerce_customer_part_number' => $entity->id(),
      ]);
    }
    return $actions;
  }

}
