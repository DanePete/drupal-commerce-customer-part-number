<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;

/**
 * Default part number lookup, backed by indexed entity queries.
 *
 * Queries match the stored normalized key exactly (a binary column), so a
 * lookup costs one index probe on the owner/part number unique key.
 */
class PartNumberLookup implements PartNumberLookupInterface {

  /**
   * Constructs a PartNumberLookup.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\PartNumberNormalizerInterface $normalizer
   *   The normalizer.
   * @param \Drupal\Core\Database\Connection $database
   *   The database, for the prefix search.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PartNumberNormalizerInterface $normalizer,
    protected Connection $database,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function findByPartNumber(PartNumberOwner $owner, string $part_number): ?CustomerPartNumberInterface {
    $key = $this->normalizer->normalize($part_number);
    if ($key === '') {
      return NULL;
    }
    $ids = $this->ownerQuery($owner)
      ->condition('part_number_normalized', $key)
      ->range(0, 1)
      ->execute();
    return $ids ? $this->loadOne((int) reset($ids)) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function findByVariation(PartNumberOwner $owner, int $variation_id): ?CustomerPartNumberInterface {
    return $this->findByVariations($owner, [$variation_id])[$variation_id] ?? NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function findByVariations(PartNumberOwner $owner, array $variation_ids): array {
    $variation_ids = array_values(array_unique(array_filter(array_map('intval', $variation_ids))));
    if (!$variation_ids) {
      return [];
    }
    $mappings = [];
    // Chunked so a large order or listing never builds an unbounded IN().
    foreach (array_chunk($variation_ids, 500) as $chunk) {
      $ids = $this->ownerQuery($owner)
        ->condition('variation', $chunk, 'IN')
        ->execute();
      foreach ($this->getStorage()->loadMultiple($ids) as $mapping) {
        if ($mapping instanceof CustomerPartNumberInterface && ($variation_id = $mapping->getVariationId())) {
          $mappings[$variation_id] = $mapping;
        }
      }
    }
    return $mappings;
  }

  /**
   * {@inheritdoc}
   */
  public function matchPrefix(PartNumberOwner $owner, string $prefix, int $limit = 10): array {
    $key = $this->normalizer->normalize($prefix);
    if ($key === '' || $limit < 1) {
      return [];
    }
    // A plain LIKE through the database layer, not the entity query's
    // STARTS_WITH: on a case-sensitive column that becomes "LIKE BINARY",
    // which SQLite emulates without honoring escaped "_" and "%". LIKE is
    // exact on MySQL's binary collation and ignores case on PostgreSQL and
    // SQLite, so it may return more rows; the check below keeps only real
    // prefixes, whatever the matching rules say about case.
    $ids = $this->database->select('commerce_customer_part_number', 'cpn')
      ->fields('cpn', ['id'])
      ->condition('cpn.owner_type', $owner->entityTypeId)
      ->condition('cpn.owner_id', $owner->id)
      ->condition('cpn.part_number_normalized', $this->database->escapeLike($key) . '%', 'LIKE')
      ->orderBy('cpn.part_number_normalized')
      ->range(0, $limit)
      ->execute()
      ->fetchCol();
    $mappings = [];
    $loaded = $this->getStorage()->loadMultiple($ids);
    // loadMultiple() keeps the order of the IDs given.
    foreach ($loaded as $mapping) {
      // LIKE on PostgreSQL ignores case; the key comparison here does not.
      if ($mapping instanceof CustomerPartNumberInterface && str_starts_with($mapping->getNormalizedPartNumber(), $key)) {
        $mappings[] = $mapping;
      }
    }
    return $mappings;
  }

  /**
   * {@inheritdoc}
   */
  public function getIdsAfter(?PartNumberOwner $owner, int $after_id, int $limit): array {
    $query = $owner ? $this->ownerQuery($owner) : $this->getStorage()->getQuery()->accessCheck(FALSE);
    $ids = $query
      ->condition('id', $after_id, '>')
      ->sort('id')
      ->range(0, max(1, $limit))
      ->execute();
    return array_map('intval', array_values($ids));
  }

  /**
   * {@inheritdoc}
   */
  public function count(?PartNumberOwner $owner): int {
    $query = $owner ? $this->ownerQuery($owner) : $this->getStorage()->getQuery()->accessCheck(FALSE);
    return (int) $query->count()->execute();
  }

  /**
   * Starts a query scoped to one owner.
   *
   * Access checking is off because the owner condition is the access rule;
   * the query access handler would otherwise re-scope it to the current
   * user, which is wrong for orders placed by someone else or for cron.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   *
   * @return \Drupal\Core\Entity\Query\QueryInterface
   *   The query.
   */
  protected function ownerQuery(PartNumberOwner $owner): QueryInterface {
    return $this->getStorage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('owner_type', $owner->entityTypeId)
      ->condition('owner_id', $owner->id);
  }

  /**
   * Loads one mapping.
   *
   * @param int $id
   *   The ID.
   *
   * @return \Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface|null
   *   The mapping.
   */
  protected function loadOne(int $id): ?CustomerPartNumberInterface {
    $mapping = $this->getStorage()->load($id);
    return $mapping instanceof CustomerPartNumberInterface ? $mapping : NULL;
  }

  /**
   * Gets the storage.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage.
   */
  protected function getStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('commerce_customer_part_number');
  }

}
