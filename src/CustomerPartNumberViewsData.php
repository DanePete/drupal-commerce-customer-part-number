<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\views\EntityViewsData;

/**
 * Views data for customer part numbers.
 *
 * Deliberately extends core's EntityViewsData, not the entity module's: the
 * latter adds reverse relationships (variation to part number) that would
 * let a view based on variations list every customer's part numbers, since
 * the owner filter only applies when part numbers are the base table.
 */
class CustomerPartNumberViewsData extends EntityViewsData {

  /**
   * Gets the Views data.
   *
   * @return array<string, mixed>
   *   The data.
   */
  public function getViewsData(): array {
    $data = parent::getViewsData();
    $table = $this->entityType->getBaseTable();

    // Owners are generic (type and ID); relating to users needs the type.
    $data[$table]['owner_user'] = [
      'title' => $this->t('Customer (user)'),
      'help' => $this->t('The user who owns the part number, when the owner is a user.'),
      'relationship' => [
        'id' => 'standard',
        'base' => 'users_field_data',
        'base field' => 'uid',
        'field' => 'owner_id',
        'label' => $this->t('Customer'),
        'extra' => [
          [
            'left_field' => 'owner_type',
            'value' => 'user',
          ],
        ],
      ],
    ];
    return $data;
  }

}
