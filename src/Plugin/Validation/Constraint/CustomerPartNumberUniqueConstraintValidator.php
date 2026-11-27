<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates CustomerPartNumberUniqueConstraint.
 */
class CustomerPartNumberUniqueConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * Constructs the validator.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\PartNumberNormalizerInterface $normalizer
   *   The normalizer.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PartNumberNormalizerInterface $normalizer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get(PartNumberNormalizerInterface::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof CustomerPartNumberInterface || !$constraint instanceof CustomerPartNumberUniqueConstraint) {
      return;
    }
    $owner = $value->getPartNumberOwner();
    if ($owner === NULL) {
      // The required-field constraints report the missing owner.
      return;
    }
    if (!$this->entityTypeManager->hasDefinition($owner->entityTypeId) || !$this->entityTypeManager->getStorage($owner->entityTypeId)->load($owner->id)) {
      $this->context->buildViolation($constraint->missingOwnerMessage)
        ->atPath('owner_id')
        ->addViolation();
      return;
    }

    $part_number = $this->normalizer->clean($value->getPartNumber());
    $key = $this->normalizer->normalize($part_number);
    if ($key === '') {
      if ($part_number !== '') {
        // Say, "--" while hyphens are ignored: it would match every other
        // such number.
        $this->context->buildViolation($constraint->nothingToMatchMessage, ['%part_number' => $part_number])
          ->atPath('part_number')
          ->addViolation();
      }
      return;
    }
    if (mb_strlen($key) > 255) {
      $this->context->buildViolation($constraint->tooLongMessage, ['%part_number' => $part_number])
        ->atPath('part_number')
        ->addViolation();
      return;
    }

    $storage = $this->entityTypeManager->getStorage('commerce_customer_part_number');
    // Access checks are off on purpose: uniqueness must hold across every
    // row of this owner, not just the rows the current user may see.
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner_type', $owner->entityTypeId)
      ->condition('owner_id', $owner->id)
      ->condition('part_number_normalized', $key)
      ->range(0, 1);
    if (!$value->isNew()) {
      $query->condition('id', $value->id(), '<>');
    }
    $ids = $query->execute();
    if ($ids) {
      $existing = $storage->load(reset($ids));
      $variation = $existing instanceof CustomerPartNumberInterface ? $existing->getVariation() : NULL;
      $this->context->buildViolation($constraint->duplicatePartNumberMessage, [
        '%part_number' => $part_number,
        '%product' => $this->describe($variation),
      ])
        ->atPath('part_number')
        ->addViolation();
    }

    $variation_id = $value->getVariationId();
    if ($variation_id === NULL) {
      return;
    }
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner_type', $owner->entityTypeId)
      ->condition('owner_id', $owner->id)
      ->condition('variation', $variation_id)
      ->range(0, 1);
    if (!$value->isNew()) {
      $query->condition('id', $value->id(), '<>');
    }
    $ids = $query->execute();
    if ($ids) {
      $existing = $storage->load(reset($ids));
      $this->context->buildViolation($constraint->duplicateVariationMessage, [
        '%part_number' => $existing instanceof CustomerPartNumberInterface ? $existing->getPartNumber() : '',
        '%product' => $this->describe($value->getVariation()),
      ])
        ->atPath('variation')
        ->addViolation();
    }
  }

  /**
   * Describes a variation for a message.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface|null $variation
   *   The variation.
   *
   * @return string
   *   "SKU (title)", or a placeholder for a deleted variation.
   */
  protected function describe(?ProductVariationInterface $variation): string {
    if ($variation === NULL) {
      return (string) $this->t('a deleted product');
    }
    return sprintf('%s (%s)', $variation->getSku(), $variation->label());
  }

}
