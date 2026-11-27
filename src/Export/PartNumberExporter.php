<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Export;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\commerce_customer_part_number\Csv\CsvWriter;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumberInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\user\UserInterface;

/**
 * Default CSV exporter.
 *
 * Part numbers whose variation or owner was deleted (and are waiting for the
 * cleanup queue) are left out, since they could not be re-imported.
 */
class PartNumberExporter implements PartNumberExporterInterface {

  /**
   * Constructs a PartNumberExporter.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PartNumberLookupInterface $lookup,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function start(string $uri, ExportOptions $options): array {
    $header = $options->includeCustomer
      ? ['customer_type', 'customer', 'part_number', 'sku', 'description']
      : ['part_number', 'sku', 'description'];
    CsvWriter::start($uri, $header, $options->delimiter);
    return [
      'last_id' => 0,
      'written' => 0,
      'total' => $this->lookup->count($options->owner),
      'finished' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processChunk(string $uri, ExportOptions $options, array $state, int $limit = 200): array {
    if (!empty($state['finished'])) {
      return $state;
    }
    $limit = max(1, $limit);
    $ids = $this->lookup->getIdsAfter($options->owner, (int) $state['last_id'], $limit);
    if (!$ids) {
      $state['finished'] = TRUE;
      return $state;
    }
    $mappings = array_filter(
      $this->entityTypeManager->getStorage('commerce_customer_part_number')->loadMultiple($ids),
      static fn ($mapping): bool => $mapping instanceof CustomerPartNumberInterface,
    );

    $variation_ids = [];
    $owner_ids = [];
    foreach ($mappings as $mapping) {
      $variation_ids[] = $mapping->getVariationId();
      if ($owner = $mapping->getPartNumberOwner()) {
        $owner_ids[$owner->entityTypeId][] = $owner->id;
      }
    }
    $variations = $this->entityTypeManager->getStorage('commerce_product_variation')->loadMultiple(array_filter($variation_ids));
    $owners = [];
    if ($options->includeCustomer) {
      foreach ($owner_ids as $type => $type_ids) {
        if ($this->entityTypeManager->hasDefinition($type)) {
          $owners[$type] = $this->entityTypeManager->getStorage($type)->loadMultiple(array_unique($type_ids));
        }
      }
    }

    $rows = [];
    foreach ($mappings as $mapping) {
      $variation = $variations[$mapping->getVariationId()] ?? NULL;
      $owner = $mapping->getPartNumberOwner();
      if (!$variation instanceof ProductVariationInterface || !$owner) {
        continue;
      }
      $row = [$mapping->getPartNumber(), (string) $variation->getSku(), $mapping->getDescription()];
      if ($options->includeCustomer) {
        $owner_entity = $owners[$owner->entityTypeId][$owner->id] ?? NULL;
        if (!$owner_entity) {
          continue;
        }
        $customer = (string) $owner->id;
        if ($owner_entity instanceof UserInterface && $options->customerIdentifier === 'mail') {
          $customer = (string) $owner_entity->getEmail();
        }
        elseif ($owner_entity instanceof UserInterface && $options->customerIdentifier === 'name') {
          $customer = $owner_entity->getAccountName();
        }
        array_unshift($row, $owner->entityTypeId, $customer);
      }
      $rows[] = $row;
    }
    CsvWriter::append($uri, $rows, $options->delimiter);
    $state['written'] += count($rows);
    $state['last_id'] = max($ids);
    if (count($ids) < $limit) {
      $state['finished'] = TRUE;
    }
    // Keep memory flat across a long export.
    $this->entityTypeManager->getStorage('commerce_customer_part_number')->resetCache($ids);
    return $state;
  }

  /**
   * {@inheritdoc}
   */
  public function exportFile(string $uri, ExportOptions $options): array {
    $state = $this->start($uri, $options);
    while (empty($state['finished'])) {
      $state = $this->processChunk($uri, $options, $state);
    }
    return $state;
  }

}
