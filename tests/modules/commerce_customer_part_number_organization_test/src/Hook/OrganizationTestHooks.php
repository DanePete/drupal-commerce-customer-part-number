<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number_organization_test\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Adds the "organization_id" order field that Commerce 4 defines.
 */
class OrganizationTestHooks {

  /**
   * Implements hook_entity_base_field_info().
   *
   * @return \Drupal\Core\Field\BaseFieldDefinition[]
   *   The field definitions.
   */
  #[Hook('entity_base_field_info')]
  public function entityBaseFieldInfo(EntityTypeInterface $entity_type): array {
    if ($entity_type->id() !== 'commerce_order') {
      return [];
    }
    return [
      'organization_id' => BaseFieldDefinition::create('entity_reference')
        ->setLabel(new TranslatableMarkup('Organization'))
        ->setSetting('target_type', 'entity_test'),
    ];
  }

}
