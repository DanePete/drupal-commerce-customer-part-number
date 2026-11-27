<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Hook;

use Drupal\Core\Database\Query\AlterableInterface;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Adds a "part number contains" condition to tagged entity queries.
 */
class QueryHooks {

  /**
   * The query tag, and the metadata key holding the normalized text.
   */
  public const CONTAINS_TAG = 'commerce_customer_part_number_contains';

  /**
   * Implements hook_query_TAG_alter().
   *
   * A plain LIKE through the database layer: its escaping works on every
   * driver, unlike the "LIKE BINARY" an entity query uses on this
   * case-sensitive column. With the default matching rules keys are
   * upper-cased, so a LIKE that ignores case (PostgreSQL, SQLite) loses
   * nothing; where case is made significant, this staff filter is lenient
   * about it on those databases.
   */
  #[Hook('query_' . self::CONTAINS_TAG . '_alter')]
  public function queryContainsAlter(AlterableInterface $query): void {
    $text = $query->getMetaData(self::CONTAINS_TAG);
    if (!$query instanceof SelectInterface || !is_string($text) || $text === '') {
      return;
    }
    $query->condition('base_table.part_number_normalized', '%' . $query->escapeLike($text) . '%', 'LIKE');
  }

}
