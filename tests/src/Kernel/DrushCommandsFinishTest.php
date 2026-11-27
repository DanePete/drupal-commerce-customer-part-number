<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_customer_part_number\Kernel;

use Drupal\commerce_customer_part_number\Drush\Commands\CustomerPartNumberCommands;
use Drupal\commerce_customer_part_number\Export\PartNumberExporterInterface;
use Drupal\commerce_customer_part_number\Import\PartNumberImporterInterface;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drush\Drush;
use Drush\Log\DrushLoggerManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Tests that Drush commands report success the way Drush 13 and 14 allow.
 *
 * Drush 14's logger has no "success" level and throws "The log level
 * success does not exist" once a command that finished its work asks it to
 * log one, so a sync script saw a failure after the import had run. The
 * logger used here refuses unknown levels in the same way, so this fails on
 * Drush 13 as well when a command goes back to logging success.
 */
#[CoversClass(CustomerPartNumberCommands::class)]
#[Group('commerce_customer_part_number')]
#[RunTestsInSeparateProcesses]
class DrushCommandsFinishTest extends CustomerPartNumberKernelTestBase {

  /**
   * The command output, where DrushStyle writes its success block.
   */
  protected BufferedOutput $output;

  /**
   * The commands under test.
   */
  protected CustomerPartNumberCommands $commands;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Drush's global helpers (dt()) are loaded by its own bootstrap, which a
    // kernel test does not run.
    if (!function_exists('dt')) {
      require_once dirname((new \ReflectionClass(Drush::class))->getFileName(), 2) . '/includes/output.inc';
    }
    $logger = new DrushLoggerManager();
    $logger->add('strict', new class () extends AbstractLogger {

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $known = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];
        if (!in_array($level, $known, TRUE)) {
          throw new \InvalidArgumentException(sprintf('The log level "%s" does not exist.', $level));
        }
      }

    });
    $this->output = new BufferedOutput();
    $this->commands = new CustomerPartNumberCommands(
      $this->container->get('entity_type.manager'),
      $this->container->get(PartNumberImporterInterface::class),
      $this->container->get(PartNumberExporterInterface::class),
      $this->container->get(PartNumberLookupInterface::class),
      $this->container->get(KeyRebuilderInterface::class),
    );
    $this->commands->setLogger($logger);
    $this->commands->setInput(new ArrayInput([]));
    $this->commands->setOutput($this->output);
  }

  /**
   * Tests import, export and rebuild-keys finish without a logger error.
   */
  public function testCommandsFinishWithTheirSummary(): void {
    $this->createVariation('H-100');
    $acme = $this->createUser(['view commerce_product'], 'acme', FALSE, ['mail' => 'buyer@acme.example.test']);
    $directory = \Drupal::service('file_system')->getTempDirectory();
    $file = $directory . '/' . $this->randomMachineName() . '.csv';
    file_put_contents($file, "part_number,sku\r\nAB-100,H-100\r\n");
    $options = [
      'customer' => (string) $acme->id(),
      'customer-identifier' => 'id',
      'mode' => 'upsert',
      'delimiter' => 'auto',
      'encoding' => 'auto',
      'dry-run' => FALSE,
    ];
    $this->assertSame(0, $this->commands->import($file, $options));
    $this->assertStringContainsString('Imported: 1 created, 0 updated, 0 unchanged, 0 skipped, 0 failed.', $this->output->fetch());

    $export = $directory . '/' . $this->randomMachineName() . '.csv';
    $export_options = [
      'customer' => NULL,
      'customer-identifier' => 'id',
      'delimiter' => 'comma',
    ];
    $this->assertSame(0, $this->commands->export($export, $export_options));
    $this->assertStringContainsString('Wrote 1 part number to', $this->output->fetch());

    $this->assertSame(0, $this->commands->rebuildKeys());
    $this->assertStringContainsString('Every part number follows the current matching rules.', $this->output->fetch());
  }

}
