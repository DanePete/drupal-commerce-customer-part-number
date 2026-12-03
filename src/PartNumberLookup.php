<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\State\StateInterface;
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
   * @param \Drupal\Core\State\StateInterface $state
   *   The state, where the key rebuilder lists conflicting part numbers.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PartNumberNormalizerInterface $normalizer,
    protected Connection $database,
    protected StateInterface $state,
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
    if (!$ids || $this->isContested($owner, $key)) {
      return NULL;
    }
    return $this->loadOne((int) reset($ids));
  }

  /**
   * Checks whether another of the owner's part numbers also means a key.
   *
   * When new matching rules make two of an owner's part numbers the same,
   * the key rebuilder leaves the second with its old key and lists it as a
   * conflict. Its product page still shows its own spelling, and that
   * spelling now finds the other row: answering would order a product
   * other than the one the page shows. Until staff change one of the two,
   * the key finds nothing.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   * @param string $key
   *   The normalized part number.
   *
   * @return bool
   *   TRUE when a conflicting part number of the owner has this key under
   *   the current rules.
   */
  protected function isContested(PartNumberOwner $owner, string $key): bool {
    return isset($this->getContested($owner)['keys'][$key]);
  }

  /**
   * Lists the owner's conflicting part numbers and the keys they contest.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   *
   * @return array{ids: array<int, true>, keys: array<string, true>}
   *   The IDs of the owner's rows still holding an old key, and the keys
   *   those rows have under the current rules, both as sets.
   */
  protected function getContested(PartNumberOwner $owner): array {
    $contested = ['ids' => [], 'keys' => []];
    $conflicts = $this->state->get(KeyRebuilder::STATE_CONFLICTS, []);
    if (!is_array($conflicts) || !$conflicts) {
      return $contested;
    }
    $rows = $this->database->select('commerce_customer_part_number', 'cpn')
      ->fields('cpn', ['id', 'part_number', 'part_number_normalized'])
      ->condition('cpn.id', array_map('intval', $conflicts), 'IN')
      ->condition('cpn.owner_type', $owner->entityTypeId)
      ->condition('cpn.owner_id', $owner->id)
      ->execute();
    foreach ($rows as $row) {
      $current = $this->normalizer->normalize((string) $row->part_number);
      if ((string) $row->part_number_normalized !== $current) {
        $contested['ids'][(int) $row->id] = TRUE;
        $contested['keys'][$current] = TRUE;
      }
    }
    return $contested;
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
    // prefixes, whatever the matching rules say about case. When case is
    // significant those extra rows can fill a whole page, so pages are read
    // until enough real prefixes are found.
    $query = $this->database->select('commerce_customer_part_number', 'cpn')
      ->fields('cpn', ['id', 'part_number_normalized'])
      ->condition('cpn.owner_type', $owner->entityTypeId)
      ->condition('cpn.owner_id', $owner->id)
      ->condition('cpn.part_number_normalized', $this->database->escapeLike($key) . '%', 'LIKE')
      ->orderBy('cpn.part_number_normalized')
      ->orderBy('cpn.id');
    $page = max($limit, 50);
    // A number in a conflict cannot be ordered (see isContested()), so it is
    // not suggested either.
    $contested = $this->getContested($owner);
    $ids = [];
    for ($offset = 0; count($ids) < $limit; $offset += $page) {
      $rows = (clone $query)->range($offset, $page)->execute()->fetchAllKeyed();
      foreach ($rows as $id => $stored_key) {
        if (str_starts_with((string) $stored_key, $key) && !isset($contested['ids'][(int) $id]) && !isset($contested['keys'][(string) $stored_key])) {
          $ids[] = $id;
        }
      }
      if (count($rows) < $page) {
        break;
      }
    }
    $mappings = [];
    // loadMultiple() keeps the order of the IDs given.
    foreach ($this->getStorage()->loadMultiple(array_slice($ids, 0, $limit)) as $mapping) {
      if ($mapping instanceof CustomerPartNumberInterface) {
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
