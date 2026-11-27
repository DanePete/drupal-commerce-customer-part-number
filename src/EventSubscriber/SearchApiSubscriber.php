<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\EventSubscriber;

use Drupal\commerce_customer_part_number\SearchApi\ReverseEntityReferencesWithoutPartNumbers;
use Drupal\search_api\Event\GatheringPluginInfoEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps part numbers out of Search API indexes.
 *
 * Search API indexes are shared by every visitor and have no notion of a
 * part number's owner, so neither the entity itself nor a reverse reference
 * to it may be indexed. Customers find products by their own part numbers
 * through the owner-scoped "Customer part number match" Views area instead.
 *
 * The events are named by string, so this subscriber loads (and does
 * nothing) on sites without Search API.
 */
class SearchApiSubscriber implements EventSubscriberInterface {

  /**
   * The Search API processor class replaced by this module.
   */
  public const REVERSE_REFERENCES_CLASS = 'Drupal\search_api\Plugin\search_api\processor\ReverseEntityReferences';

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'search_api.gathering_data_sources' => 'removeDatasource',
      'search_api.gathering_processors' => 'replaceReverseReferences',
    ];
  }

  /**
   * Removes the part number datasource.
   *
   * @param \Drupal\search_api\Event\GatheringPluginInfoEvent $event
   *   The event.
   */
  public function removeDatasource(GatheringPluginInfoEvent $event): void {
    $definitions = &$event->getDefinitions();
    unset($definitions['entity:commerce_customer_part_number']);
  }

  /**
   * Swaps in the reverse references processor without part numbers.
   *
   * Only Search API's own class is replaced; if another module has already
   * swapped it, the status report says so instead of silently overriding.
   *
   * @param \Drupal\search_api\Event\GatheringPluginInfoEvent $event
   *   The event.
   */
  public function replaceReverseReferences(GatheringPluginInfoEvent $event): void {
    $definitions = &$event->getDefinitions();
    if (isset($definitions['reverse_entity_references']['class']) && $definitions['reverse_entity_references']['class'] === self::REVERSE_REFERENCES_CLASS) {
      $definitions['reverse_entity_references']['class'] = ReverseEntityReferencesWithoutPartNumbers::class;
    }
  }

}
