<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\SearchApi;

use Drupal\search_api\Plugin\search_api\processor\ReverseEntityReferences;

/**
 * Search API's reverse references, minus customer part numbers.
 *
 * Without this, a site builder could index "Customer part numbers using
 * Product variation" on a variation index. A search index is shared by every
 * visitor, so every customer's part numbers would become searchable by every
 * other customer. Swapped in by
 * \Drupal\commerce_customer_part_number\EventSubscriber\SearchApiSubscriber.
 */
class ReverseEntityReferencesWithoutPartNumbers extends ReverseEntityReferences {

  /**
   * Gets the reverse references, without part numbers.
   *
   * @return array<string, array<string, array<string, mixed>>>
   *   References keyed by target type, then by property.
   */
  public function getEntityReferences(): array {
    $references = parent::getEntityReferences();
    foreach ($references as $target_type => $list) {
      foreach ($list as $key => $info) {
        if (($info['entity_type'] ?? NULL) === 'commerce_customer_part_number') {
          unset($references[$target_type][$key]);
        }
      }
      if (empty($references[$target_type])) {
        unset($references[$target_type]);
      }
    }
    return $references;
  }

}
