<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\OwnerCleanupInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Finishes deleting the part numbers of a deleted variation or owner.
 */
#[QueueWorker(
  id: OwnerCleanupInterface::QUEUE,
  title: new TranslatableMarkup('Customer part number cleanup'),
  cron: ['time' => 30],
)]
class PartNumberCleanup extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * How many part numbers one queue item deletes before re-queueing.
   */
  protected const CHUNK = 200;

  /**
   * Constructs a PartNumberCleanup worker.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\commerce_customer_part_number\OwnerCleanupInterface $cleanup
   *   The cleanup service.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected OwnerCleanupInterface $cleanup,
    protected QueueFactory $queueFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * Creates the plugin.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param array<string, mixed> $configuration
   *   The configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   *
   * @return static
   *   The plugin.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(OwnerCleanupInterface::class),
      $container->get('queue'),
    );
  }

  /**
   * Deletes one chunk, queueing the rest.
   *
   * @param mixed $data
   *   The item: field ("variation" or "owner") and target.
   */
  public function processItem($data): void {
    if (!is_array($data) || !isset($data['field'], $data['target']) || !is_array($data['target'])) {
      return;
    }
    $deleted = $this->cleanup->deleteChunk((string) $data['field'], $data['target'], static::CHUNK);
    if ($deleted === static::CHUNK) {
      // More remain: queue the rest rather than run past the cron budget.
      $this->queueFactory->get(OwnerCleanupInterface::QUEUE)->createItem($data);
    }
  }

}
