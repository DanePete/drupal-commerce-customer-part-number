<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Psr\Log\LoggerInterface;

/**
 * Default key rebuilder.
 *
 * Keys are derived data, so they are written straight to the table instead
 * of re-saving entities: a rebuild then touches no "changed" dates, fires no
 * entity hooks and runs at thousands of rows a second.
 */
class KeyRebuilder implements KeyRebuilderInterface {

  use StringTranslationTrait;

  /**
   * State key: the rules fingerprint the stored keys follow.
   */
  public const STATE_RULES = 'commerce_customer_part_number.key_rules';

  /**
   * State key: progress of a running rebuild.
   */
  public const STATE_PROGRESS = 'commerce_customer_part_number.key_rebuild';

  /**
   * State key: part numbers left with an old key by a conflict.
   */
  public const STATE_CONFLICTS = 'commerce_customer_part_number.key_conflicts';

  /**
   * The most conflicts remembered.
   */
  public const MAX_CONFLICTS = 1000;

  /**
   * The lock that keeps one process at work.
   */
  protected const LOCK = 'commerce_customer_part_number_key_rebuild';

  /**
   * The part number table.
   */
  protected const TABLE = 'commerce_customer_part_number';

  /**
   * Constructs a KeyRebuilder.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\commerce_customer_part_number\PartNumberNormalizerInterface $normalizer
   *   The normalizer.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   */
  public function __construct(
    protected Connection $database,
    protected PartNumberNormalizerInterface $normalizer,
    protected StateInterface $state,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected LockBackendInterface $lock,
    protected MessengerInterface $messenger,
    protected LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @phpstan-impure
   *   Other processes change the answer.
   */
  public function isCurrent(): bool {
    return $this->state->get(self::STATE_RULES) === $this->normalizer->getRulesFingerprint();
  }

  /**
   * {@inheritdoc}
   */
  public function markCurrent(): void {
    $this->state->set(self::STATE_RULES, $this->normalizer->getRulesFingerprint());
    $this->state->delete(self::STATE_PROGRESS);
  }

  /**
   * {@inheritdoc}
   */
  public function rebuildStep(int $limit = 500): bool {
    if ($this->isCurrent()) {
      return TRUE;
    }
    if (!$this->lock->acquire(self::LOCK, 120)) {
      return FALSE;
    }
    try {
      // Another process may have moved on or finished while this one
      // waited; read its progress rather than this request's cached copy.
      $this->state->resetCache();
      if ($this->isCurrent()) {
        return TRUE;
      }
      $target = $this->normalizer->getRulesFingerprint();
      $progress = $this->state->get(self::STATE_PROGRESS);
      if (!is_array($progress) || ($progress['target'] ?? NULL) !== $target) {
        // A new rebuild, or the rules changed again mid-way: start over.
        $progress = [
          'target' => $target,
          'last_id' => 0,
          'done' => 0,
          'total' => $this->countAll(),
          'retry' => [],
        ];
      }
      $rows = $this->database->select(self::TABLE, 'cpn')
        ->fields('cpn', ['id', 'owner_type', 'owner_id', 'part_number', 'part_number_normalized'])
        ->condition('cpn.id', (int) $progress['last_id'], '>')
        ->orderBy('cpn.id')
        ->range(0, max(1, $limit))
        ->execute()
        ->fetchAll();
      $changed = [];
      foreach ($rows as $row) {
        $result = $this->updateKey($row);
        if ($result === TRUE) {
          $changed[] = $row;
        }
        elseif ($result === FALSE) {
          // Possibly only in the way of a key not yet rebuilt; try again at
          // the end.
          $progress['retry'][] = (int) $row->id;
        }
        $progress['last_id'] = (int) $row->id;
        $progress['done']++;
      }
      $this->invalidate($changed);
      if (count($rows) >= $limit) {
        $this->state->set(self::STATE_PROGRESS, $progress);
        return FALSE;
      }
      $this->finish($progress);
      return TRUE;
    }
    finally {
      $this->lock->release(self::LOCK);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getProgress(): array {
    if ($this->isCurrent()) {
      $total = $this->countAll();
      return ['done' => $total, 'total' => $total];
    }
    $progress = $this->state->get(self::STATE_PROGRESS);
    if (is_array($progress) && ($progress['target'] ?? NULL) === $this->normalizer->getRulesFingerprint()) {
      return ['done' => (int) $progress['done'], 'total' => max((int) $progress['total'], (int) $progress['done'])];
    }
    return ['done' => 0, 'total' => $this->countAll()];
  }

  /**
   * {@inheritdoc}
   */
  public function getConflicts(): array {
    $ids = $this->state->get(self::STATE_CONFLICTS, []);
    if (!is_array($ids) || !$ids) {
      return [];
    }
    // Conflicts resolve as customers and staff edit or delete part numbers;
    // report only those still keeping an old key.
    $conflicts = [];
    $rows = $this->database->select(self::TABLE, 'cpn')
      ->fields('cpn', ['id', 'part_number', 'part_number_normalized'])
      ->condition('cpn.id', array_map('intval', $ids), 'IN')
      ->orderBy('cpn.id')
      ->execute();
    foreach ($rows as $row) {
      if ($this->normalizer->normalize((string) $row->part_number) !== (string) $row->part_number_normalized) {
        $conflicts[] = (int) $row->id;
      }
    }
    return $conflicts;
  }

  /**
   * {@inheritdoc}
   */
  public function setBatch(): void {
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Updating part number matching'))
      ->setInitMessage($this->t('Checking every part number against the new matching rules.'))
      ->setProgressMessage('')
      ->setErrorMessage($this->t('Updating part number matching stopped with an error. Cron finishes it.'))
      ->addOperation('commerce_customer_part_number.key_rebuilder:batchStep', [])
      ->setFinishCallback('commerce_customer_part_number.key_rebuilder:batchFinished');
    batch_set($batch->toArray());
  }

  /**
   * Batch operation: rebuilds one chunk of keys.
   *
   * @param array<string, mixed>|\ArrayAccess<string, mixed> $context
   *   The batch context.
   */
  public function batchStep(array|\ArrayAccess &$context): void {
    $finished = $this->rebuildStep();
    $progress = $this->getProgress();
    $context['finished'] = $finished ? 1 : ($progress['total'] > 0 ? min(0.99, $progress['done'] / $progress['total']) : 0.5);
    $context['message'] = $this->t('Checked @done of @total part numbers.', [
      '@done' => $progress['done'],
      '@total' => $progress['total'],
    ]);
  }

  /**
   * Batch finished callback.
   *
   * @param bool $success
   *   Whether the batch completed.
   */
  public function batchFinished(bool $success): void {
    if (!$success || !$this->isCurrent()) {
      $this->messenger->addWarning($this->t('Part number matching is not fully updated yet; cron finishes it.'));
      return;
    }
    $conflicts = count($this->getConflicts());
    if ($conflicts) {
      $this->messenger->addWarning($this->formatPlural($conflicts, '1 part number now matches another part number of the same customer. The status report lists it.', '@count part numbers now match other part numbers of the same customer. The status report lists them.'));
    }
    else {
      $this->messenger->addStatus($this->t('Every part number follows the new matching rules.'));
    }
  }

  /**
   * Writes a row's key under the current rules.
   *
   * @param object $row
   *   The row: id, part_number, part_number_normalized.
   *
   * @return bool|null
   *   TRUE when the key changed, NULL when it was already right, FALSE when
   *   another part number of the same owner holds the key.
   */
  protected function updateKey(object $row): ?bool {
    $key = $this->normalizer->normalize((string) $row->part_number);
    if ($key === (string) $row->part_number_normalized) {
      return NULL;
    }
    if ($key === '' || mb_strlen($key) > 255) {
      // Nothing left to compare under the new rules (say, "--" with hyphens
      // ignored); an empty key would collide with every other such number.
      // Or a key upper-casing made longer than its column ("ß" becomes
      // "SS"), which MySQL and PostgreSQL refuse to store; the edit form
      // refuses it too.
      return FALSE;
    }
    try {
      $this->database->update(self::TABLE)
        ->fields(['part_number_normalized' => $key])
        ->condition('id', (int) $row->id)
        ->execute();
      return TRUE;
    }
    catch (IntegrityConstraintViolationException) {
      return FALSE;
    }
  }

  /**
   * Retries conflicts and records the result.
   *
   * @param array<string, mixed> $progress
   *   The finished rebuild's progress.
   */
  protected function finish(array $progress): void {
    $conflicts = [];
    $changed = [];
    $retry = array_map('intval', (array) $progress['retry']);
    foreach (array_chunk($retry, 500) as $ids) {
      $rows = $this->database->select(self::TABLE, 'cpn')
        ->fields('cpn', ['id', 'owner_type', 'owner_id', 'part_number', 'part_number_normalized'])
        ->condition('cpn.id', $ids, 'IN')
        ->orderBy('cpn.id')
        ->execute();
      foreach ($rows as $row) {
        $result = $this->updateKey($row);
        if ($result === TRUE) {
          $changed[] = $row;
        }
        elseif ($result === FALSE) {
          $conflicts[] = (int) $row->id;
        }
      }
    }
    $this->invalidate($changed);
    $this->state->setMultiple([
      self::STATE_RULES => $progress['target'],
      self::STATE_CONFLICTS => array_slice($conflicts, 0, self::MAX_CONFLICTS),
    ]);
    $this->state->delete(self::STATE_PROGRESS);
    $this->logger->notice('Part number keys rebuilt for the current matching rules: @done checked, @conflicts left with their old key because another part number of the same customer now matches them.', [
      '@done' => (int) $progress['done'],
      '@conflicts' => count($conflicts),
    ]);
  }

  /**
   * Clears what caches hold for rows whose key changed.
   *
   * @param object[] $rows
   *   The changed rows.
   */
  protected function invalidate(array $rows): void {
    if (!$rows) {
      return;
    }
    $tags = ['commerce_customer_part_number_list'];
    $ids = [];
    foreach ($rows as $row) {
      $ids[] = (int) $row->id;
      $tags[] = CustomerPartNumber::ownerCacheTag(new PartNumberOwner((string) $row->owner_type, (int) $row->owner_id));
    }
    $this->entityTypeManager->getStorage('commerce_customer_part_number')->resetCache($ids);
    $this->cacheTagsInvalidator->invalidateTags(array_values(array_unique($tags)));
  }

  /**
   * Counts every part number.
   *
   * @return int
   *   The count.
   */
  protected function countAll(): int {
    return (int) $this->database->select(self::TABLE, 'cpn')->countQuery()->execute()->fetchField();
  }

}
