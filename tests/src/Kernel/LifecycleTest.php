<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\File\FileSystemInterface;
use Drupal\commerce_customer_part_number\Entity\CustomerPartNumber;
use Drupal\commerce_customer_part_number\Hook\SystemHooks;
use Drupal\commerce_customer_part_number\OrderPartNumberApplierInterface;
use Drupal\commerce_customer_part_number\OwnerCleanup;
use Drupal\commerce_customer_part_number\OwnerCleanupInterface;
use Drupal\commerce_customer_part_number\Plugin\QueueWorker\PartNumberCleanup;
use Drupal\commerce_customer_part_number\Transfer\TransferBatch;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests cleanup after deletions, cron, the status report and uninstall.
 */
#[CoversClass(OwnerCleanup::class)]
#[CoversClass(PartNumberCleanup::class)]
#[CoversClass(SystemHooks::class)]
#[CoversClass(TransferStorage::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class LifecycleTest extends CustomerPartNumberKernelTestBase {

  /**
   * Tests that deleting a variation deletes its part numbers.
   */
  public function testVariationDeletion(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $keep = $this->createVariation('W-100');
    $doomed = $this->createVariation('W-200');
    $this->createPartNumber($acme, $doomed, 'AB-200');
    $this->createPartNumber($northwind, $doomed, 'NW-200');
    $kept = $this->createPartNumber($acme, $keep, 'AB-100');

    $doomed->delete();
    $this->assertSame([(int) $kept->id()], array_map('intval', array_keys(CustomerPartNumber::loadMultiple())));
  }

  /**
   * Tests a large owner: the first chunk inline, the rest through the queue.
   */
  public function testOwnerDeletionThroughQueue(): void {
    $acme = $this->createCustomer();
    $northwind = $this->createCustomer();
    $total = OwnerCleanupInterface::INLINE_LIMIT + 50;
    for ($i = 1; $i <= $total; $i++) {
      $this->createPartNumber($acme, $this->createVariation('A' . $i), 'AB-' . $i);
    }
    $this->createPartNumber($northwind, $this->createVariation('N1'), 'NW-1');

    $acme->delete();
    $lookup = $this->container->get('commerce_customer_part_number.lookup');
    $this->assertSame(50, $lookup->count($this->ownerOf($acme)), 'The inline limit is deleted at once.');
    $queue = $this->container->get('queue')->get(OwnerCleanupInterface::QUEUE);
    $this->assertSame(1, $queue->numberOfItems());

    // The status report mentions the pending work.
    $requirements = $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'runtime_requirements');
    $this->assertArrayHasKey('commerce_customer_part_number_cleanup', $requirements);

    $this->container->get('cron')->run();
    $this->assertSame(0, $lookup->count($this->ownerOf($acme)));
    $this->assertSame(1, $lookup->count($this->ownerOf($northwind)));
    $this->assertSame(0, $queue->numberOfItems());

    // A malformed queue item is ignored, not fatal.
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(OwnerCleanupInterface::QUEUE);
    $worker->processItem('garbage');
    $worker->processItem(['field' => 'variation']);
    $this->assertSame(1, $lookup->count($this->ownerOf($northwind)));
  }

  /**
   * Tests the status report entries.
   */
  public function testRuntimeRequirements(): void {
    $invoke = fn () => $this->container->get('module_handler')->invoke('commerce_customer_part_number', 'runtime_requirements');
    $requirements = $invoke();
    $this->assertSame(RequirementSeverity::Warning, $requirements['commerce_customer_part_number_permissions']['severity']);
    $this->assertSame(RequirementSeverity::Info, $requirements['commerce_customer_part_number_files']['severity']);
    $this->assertArrayNotHasKey('commerce_customer_part_number_cleanup', $requirements);
    $this->assertArrayNotHasKey('commerce_customer_part_number_search_api', $requirements);

    $role = Role::create(['id' => 'buyer', 'label' => 'Buyer']);
    $role->grantPermission('view own commerce_customer_part_number')->save();
    $requirements = $invoke();
    $this->assertSame(RequirementSeverity::OK, $requirements['commerce_customer_part_number_permissions']['severity']);
    $this->assertStringContainsString('Buyer', (string) $requirements['commerce_customer_part_number_permissions']['value']);
  }

  /**
   * Tests that cron removes stale transfer files only.
   */
  public function testCronRemovesStaleFiles(): void {
    $storage = $this->container->get(TransferStorage::class);
    $old = $storage->newFileUri('export');
    $fresh = $storage->newFileUri('import');
    file_put_contents($old, 'x');
    file_put_contents($fresh, 'y');
    touch($this->container->get('file_system')->realpath($old), time() - TransferStorage::MAX_FILE_AGE - 60);
    $unrelated = $storage->getDirectory() . '/notes.txt';
    file_put_contents($unrelated, 'z');
    // An old file of another site that shares the directory (multisite).
    $other_site = dirname($storage->getDirectory()) . '/' . str_repeat('b', 16);
    $this->container->get('file_system')->prepareDirectory($other_site, FileSystemInterface::CREATE_DIRECTORY);
    $theirs = $other_site . '/export-' . str_repeat('a', 32) . '.csv';
    file_put_contents($theirs, 'w');
    touch($this->container->get('file_system')->realpath($theirs), time() - TransferStorage::MAX_FILE_AGE - 60);

    $this->container->get('cron')->run();
    $this->assertFileDoesNotExist($old);
    $this->assertFileExists($fresh);
    $this->assertFileExists($unrelated);
    $this->assertFileExists($theirs);

    // deleteFile() refuses anything that is not a transfer file.
    $storage->deleteFile($unrelated);
    $this->assertFileExists($unrelated);
    $this->assertFalse($storage->isTransferFile('public://commerce_customer_part_number/export-' . str_repeat('a', 32) . '.csv'));
    $this->assertFalse($storage->isTransferFile('temporary://commerce_customer_part_number/../export-' . str_repeat('a', 32) . '.csv'));
    // Another site of a multisite sharing the directory keeps its own files.
    $this->assertFalse($storage->isTransferFile('temporary://commerce_customer_part_number/' . str_repeat('b', 16) . '/export-' . str_repeat('a', 32) . '.csv'));
    $this->assertFalse($storage->isTransferFile(dirname($fresh) . '/../export-' . str_repeat('a', 32) . '.csv'));
    $this->assertTrue($storage->isTransferFile($fresh));

    // Removing everything, as uninstalling does, leaves other sites alone.
    $storage->deleteOldFiles(0);
    $this->assertFileDoesNotExist($fresh);
    $this->assertFileExists($theirs);
  }

  /**
   * Tests that uninstalling removes everything the module created.
   */
  public function testUninstall(): void {
    $acme = $this->createCustomer();
    $variation = $this->createVariation('W-100');
    $mapping = $this->createPartNumber($acme, $variation, 'AB-100');
    $storage = $this->container->get(TransferStorage::class);
    $file = $storage->newFileUri('export');
    file_put_contents($file, 'x');
    $this->setCurrentUser($acme);
    $storage->getTempStore()->set(TransferBatch::REPORT_KEY, ['counts' => []]);
    $schema = \Drupal::database()->schema();
    $this->assertTrue($schema->fieldExists('commerce_order_item', OrderPartNumberApplierInterface::FIELD_NAME));

    // Core refuses to uninstall while content exists, as it should.
    $validation = $this->container->get('module_installer')->validateUninstall(['commerce_customer_part_number']);
    $this->assertNotEmpty($validation['commerce_customer_part_number'] ?? []);

    $mapping->delete();
    $this->container->get('module_installer')->uninstall(['commerce_customer_part_number']);

    $this->assertFalse($schema->tableExists('commerce_customer_part_number'));
    $this->assertFalse($schema->fieldExists('commerce_order_item', OrderPartNumberApplierInterface::FIELD_NAME));
    $this->assertTrue($this->config('commerce_customer_part_number.settings')->isNew());
    $this->assertFileDoesNotExist($file);
    $this->assertSame([], \Drupal::keyValueExpirable('tempstore.private.' . TransferStorage::COLLECTION)->getAll());
  }

  /**
   * Tests that uninstalling also empties the cleanup queue.
   *
   * Core removes a module's tables and config but not its queue items, and
   * no worker would ever process them again.
   */
  public function testUninstallEmptiesCleanupQueue(): void {
    $acme = $this->createCustomer();
    for ($i = 0; $i <= OwnerCleanupInterface::INLINE_LIMIT; $i++) {
      $this->createPartNumber($acme, $this->createVariation('A' . $i), 'AB-' . $i);
    }
    $acme->delete();
    $queue = $this->container->get('queue')->get(OwnerCleanupInterface::QUEUE);
    $this->assertSame(1, $queue->numberOfItems());

    // As core's "Remove content" step before uninstalling does.
    $storage = $this->container->get('entity_type.manager')->getStorage('commerce_customer_part_number');
    $storage->delete($storage->loadMultiple());
    $this->container->get('module_installer')->uninstall(['commerce_customer_part_number']);

    $this->assertSame(0, $this->container->get('queue')->get(OwnerCleanupInterface::QUEUE)->numberOfItems());
  }

}
