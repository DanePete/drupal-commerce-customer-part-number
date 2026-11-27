<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Adds the database keys that enforce one-to-one mapping per owner.
 *
 * The validation constraint gives editors a readable message; these unique
 * keys are what hold when two imports or two browser tabs save the same
 * mapping at the same moment.
 */
class CustomerPartNumberStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * Columns that take part in the unique keys and must never be NULL.
   */
  protected const KEY_COLUMNS = [
    'owner_type',
    'owner_id',
    'part_number_normalized',
    'variation',
  ];

  /**
   * Gets the entity schema, with the unique keys added.
   *
   * @param \Drupal\Core\Entity\ContentEntityTypeInterface $entity_type
   *   The entity type.
   * @param bool $reset
   *   Whether to rebuild the schema.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $base_table = $this->storage->getBaseTable();
    $schema[$base_table]['unique keys'] += [
      'commerce_cpn__owner_part_number' => ['owner_type', 'owner_id', 'part_number_normalized'],
      'commerce_cpn__owner_variation' => ['owner_type', 'owner_id', 'variation'],
    ];
    return $schema;
  }

  /**
   * Gets a field's schema, making key columns NOT NULL.
   *
   * @param \Drupal\Core\Field\FieldStorageDefinitionInterface $storage_definition
   *   The field storage.
   * @param string $table_name
   *   The table.
   * @param array<string, string> $column_mapping
   *   The column mapping.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);
    $field_name = $storage_definition->getName();
    if ($table_name === $this->storage->getBaseTable() && in_array($field_name, static::KEY_COLUMNS, TRUE)) {
      foreach ($column_mapping as $column_name) {
        if (isset($schema['fields'][$column_name])) {
          $schema['fields'][$column_name]['not null'] = TRUE;
        }
      }
    }
    return $schema;
  }

}
