<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Attribute\HasNamedArguments;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Keeps part numbers one-to-one per owner, and the owner real.
 *
 * Messages only ever mention the same owner's data: uniqueness is per owner,
 * so a customer can never learn from a validation error that another
 * customer uses some part number.
 */
#[Constraint(
  id: 'CustomerPartNumberUnique',
  label: new TranslatableMarkup('Unique customer part number', [], ['context' => 'Validation']),
  type: ['entity'],
)]
class CustomerPartNumberUniqueConstraint extends SymfonyConstraint {

  /**
   * Constructs the constraint.
   */
  #[HasNamedArguments]
  public function __construct(
    mixed $options = NULL,
    public string $duplicatePartNumberMessage = 'The part number %part_number is already assigned to %product.',
    public string $duplicateVariationMessage = '%product already has the part number %part_number.',
    public string $tooLongMessage = 'The part number %part_number is too long.',
    public string $missingOwnerMessage = 'The customer does not exist.',
    public string $nothingToMatchMessage = 'The part number %part_number consists only of characters that are ignored when part numbers are compared.',
    ?array $groups = NULL,
    mixed $payload = NULL,
  ) {
    parent::__construct($options, $groups, $payload);
  }

}
