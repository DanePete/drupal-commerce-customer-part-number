<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Link;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Import\SeenRows;
use Drupal\commerce_customer_part_number\KeyRebuilderInterface;
use Drupal\commerce_customer_part_number\PartNumberNormalizer;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\commerce_customer_part_number\OwnerCleanupInterface;
use Drupal\commerce_customer_part_number\SearchApi\ReverseEntityReferencesWithoutPartNumbers;
use Drupal\commerce_customer_part_number\Transfer\TransferStorage;
use Drupal\Component\Plugin\PluginManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Help, cron and status report.
 */
class SystemHooks {

  use StringTranslationTrait;

  /**
   * Constructs SystemHooks.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   The queue factory.
   * @param \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface $streamWrapperManager
   *   The stream wrapper manager.
   * @param \Drupal\commerce_customer_part_number\Transfer\TransferStorage $transferStorage
   *   The transfer storage.
   * @param \Drupal\commerce_customer_part_number\Import\SeenRows $seenRows
   *   The rows remembered by running imports.
   * @param \Drupal\commerce_customer_part_number\KeyRebuilderInterface $keyRebuilder
   *   The key rebuilder.
   * @param \Drupal\commerce_customer_part_number\PartNumberNormalizerInterface $normalizer
   *   The normalizer.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Component\Plugin\PluginManagerInterface|null $searchApiProcessorManager
   *   Search API's processor manager, when Search API is installed.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected QueueFactory $queueFactory,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected TransferStorage $transferStorage,
    protected SeenRows $seenRows,
    protected KeyRebuilderInterface $keyRebuilder,
    protected PartNumberNormalizerInterface $normalizer,
    protected TimeInterface $time,
    #[Autowire(service: 'plugin.manager.search_api.processor')]
    protected ?PluginManagerInterface $searchApiProcessorManager = NULL,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.commerce_customer_part_number') {
      return NULL;
    }
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t("Commerce Customer Part Number lets each business customer use its own part numbers for your products. A customer sees its part numbers on product pages, in the cart, on orders and in the order receipt, can search with them, and can order by pasting them. No customer can ever see, search or guess another customer's part numbers.") . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Who owns part numbers') . '</dt>';
    $output .= '<dd>' . $this->t("On Commerce 3 each signed-in user owns their own. On Commerce 4, a user buying for an organization uses the organization's. Other modules can decide the owner through an owner resolver service.") . '</dd>';
    $output .= '<dt>' . $this->t('Managing part numbers') . '</dt>';
    $output .= '<dd>' . $this->t('Staff manage the part numbers of every customer at <a href=":admin">Customer part numbers</a>, with CSV import and export. Customers with the "Manage own customer part numbers" permission manage theirs from the Part numbers tab of their account.', [':admin' => Url::fromRoute('entity.commerce_customer_part_number.collection')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Showing part numbers') . '</dt>';
    $output .= '<dd>' . $this->t('Product pages show the "Customer part number" display component of product variations. Cart, checkout and order tables get a column, chosen in the <a href=":settings">settings</a>. A placed order keeps the part numbers it was placed with.', [':settings' => Url::fromRoute('commerce_customer_part_number.settings')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Matching') . '</dt>';
    $output .= '<dd>' . $this->t('Part numbers may use any script. Whether case, spaces, chosen punctuation and Unicode variants of a character count when matching is set in the <a href=":settings">settings</a>; customers always see their own spelling.', [':settings' => Url::fromRoute('commerce_customer_part_number.settings')->toString()]) . '</dd>';
    $output .= '<dt>' . $this->t('Finding and ordering') . '</dt>';
    $output .= '<dd>' . $this->t('Customers order by part number at <a href=":quick">Order by part number</a> or from the "Order by part number" block. Add the "Customer part number match" area to a search view to show the product behind a part number typed into search.', [':quick' => Url::fromRoute('commerce_customer_part_number.quick_order')->toString()]) . '</dd>';
    $output .= '</dl>';
    return $output;
  }

  /**
   * Implements hook_cron().
   *
   * Import and export files are deleted after use; this catches the ones
   * left by abandoned batches or downloads that never happened. Keys left
   * behind by matching rules changed outside the settings form (a config
   * import, a new normalizer) are rebuilt for up to 20 seconds per run.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->transferStorage->deleteOldFiles();
    $this->seenRows->purgeStale();
    $end = $this->time->getCurrentMicroTime() + 20;
    do {
      $done = $this->keyRebuilder->getProgress()['done'];
      $finished = $this->keyRebuilder->rebuildStep();
      // No progress means another process holds the rebuild lock.
    } while (!$finished && $this->keyRebuilder->getProgress()['done'] > $done && $this->time->getCurrentMicroTime() < $end);
  }

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   The requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $requirements = [];

    $granted = [];
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
      if ($role->hasPermission(CustomerPartNumberAccessControlHandler::VIEW_OWN) || $role->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
        $granted[] = $role->label();
      }
    }
    $requirements['commerce_customer_part_number_permissions'] = [
      'title' => $this->t('Customer part numbers'),
      'value' => $granted
        ? $this->t('Customers in these roles see their part numbers: @roles.', ['@roles' => implode(', ', $granted)])
        : $this->t('No role can see customer part numbers.'),
      'description' => $granted ? '' : $this->t("Grant the permission View own customer part numbers (and Manage own customer part numbers for self-service) to your business customers' role, or the part numbers stay invisible to them."),
      'severity' => $granted ? RequirementSeverity::OK : RequirementSeverity::Warning,
    ];

    $scheme = $this->streamWrapperManager->isValidScheme('private') ? 'private' : 'temporary';
    $requirements['commerce_customer_part_number_files'] = [
      'title' => $this->t('Customer part number import files'),
      'value' => $scheme === 'private' ? $this->t('Stored in the private file system.') : $this->t('Stored in the temporary directory.'),
      'description' => $scheme === 'private' ? '' : $this->t('Configure a private file system if this site runs on more than one web server: a batch import reads its file across several requests, which may land on different servers.'),
      'severity' => $scheme === 'private' ? RequirementSeverity::OK : RequirementSeverity::Info,
    ];

    if (!$this->keyRebuilder->isCurrent()) {
      $progress = $this->keyRebuilder->getProgress();
      $requirements['commerce_customer_part_number_keys'] = [
        'title' => $this->t('Customer part number matching'),
        'value' => $this->t('Part numbers are being updated for new matching rules: @done of @total checked.', [
          '@done' => $progress['done'],
          '@total' => $progress['total'],
        ]),
        'description' => $this->t('Until it finishes, some part numbers may not be found by search, autocomplete and the quick order. Cron finishes it; <code>drush commerce-customer-part-number:rebuild-keys</code> does it at once.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    $conflicts = $this->keyRebuilder->getConflicts();
    if ($conflicts) {
      $links = [];
      foreach (array_slice($conflicts, 0, 10) as $id) {
        $links[] = Link::fromTextAndUrl((string) $id, Url::fromRoute('entity.commerce_customer_part_number.edit_form', ['commerce_customer_part_number' => $id]))->toString();
      }
      $requirements['commerce_customer_part_number_key_conflicts'] = [
        'title' => $this->t('Customer part number matching'),
        'value' => $this->formatPlural(count($conflicts), '1 part number matches another part number of the same customer under the current matching rules.', '@count part numbers match other part numbers of the same customer under the current matching rules.'),
        'description' => $this->t('They cannot be found by number until one of each pair is changed or deleted. Part numbers (by ID): @links', ['@links' => Markup::create(implode(', ', $links))]),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    if ($this->normalizer instanceof PartNumberNormalizer && $this->normalizer->getRules()['unicode_nfkc'] && !class_exists(\Normalizer::class)) {
      $requirements['commerce_customer_part_number_intl'] = [
        'title' => $this->t('Customer part number matching'),
        'value' => $this->t('The PHP intl extension is missing.'),
        'description' => $this->t('Full Unicode matching is switched on, but only full-width Latin letters, digits and punctuation are treated as the same: composed and decomposed accents and other compatibility forms are not. Install intl for full matching; part numbers are updated by cron when it appears.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }

    $pending = $this->queueFactory->get(OwnerCleanupInterface::QUEUE)->numberOfItems();
    if ($pending > 0) {
      $requirements['commerce_customer_part_number_cleanup'] = [
        'title' => $this->t('Customer part number cleanup'),
        'value' => $this->formatPlural($pending, '1 deleted customer or product still has part numbers to remove; cron finishes it.', '@count deleted customers or products still have part numbers to remove; cron finishes them.'),
        'severity' => RequirementSeverity::Info,
      ];
    }

    if ($this->moduleHandler->moduleExists('search_api') && $this->searchApiProcessorManager) {
      $definition = $this->searchApiProcessorManager->getDefinition('reverse_entity_references', FALSE);
      $class = is_array($definition) ? (string) ($definition['class'] ?? '') : '';
      $protected = $class === '' || is_a($class, ReverseEntityReferencesWithoutPartNumbers::class, TRUE);
      $requirements['commerce_customer_part_number_search_api'] = [
        'title' => $this->t('Customer part numbers in Search API'),
        'value' => $protected ? $this->t('Part numbers cannot be indexed.') : $this->t('Another module replaced the "Reverse entity references" processor.'),
        'description' => $protected ? '' : $this->t("Part numbers could then be indexed through its Customer part numbers using Product variation property, which would make every customer's part numbers searchable by all. Do not add that property to an index."),
        'severity' => $protected ? RequirementSeverity::OK : RequirementSeverity::Warning,
      ];
    }

    return $requirements;
  }

}
