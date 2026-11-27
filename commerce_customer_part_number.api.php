<?php

/**
 * @file
 * Developer API of Commerce Customer Part Number.
 *
 * This module defines no hooks. It is extended through services and events,
 * documented here with examples.
 */

declare(strict_types=1);

/**
 * @defgroup commerce_customer_part_number_api Customer part number API
 * @{
 * Services and events for working with customer part numbers.
 *
 * @section owners Who owns part numbers
 * Every part number belongs to an owner: an entity type and an integer ID.
 * The chain owner resolver (service
 * \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface)
 * asks every service tagged "commerce_customer_part_number.owner_resolver"
 * in priority order; the first non-NULL answer wins. Built in:
 * - Commerce 4 organizations, priority 100: the organization the current
 *   user buys for (honoring an organization switch), and an order's
 *   "organization_id".
 * - Users, priority -100: every signed-in user owns their own.
 *
 * A site whose customers are companies stored elsewhere (a field on the
 * user, a group) adds a resolver:
 * @code
 * services:
 *   my_module.company_owner_resolver:
 *     class: Drupal\my_module\CompanyOwnerResolver
 *     arguments: ['@entity_type.manager']
 *     tags:
 *       - { name: commerce_customer_part_number.owner_resolver, priority: 50 }
 * @endcode
 * @code
 * class CompanyOwnerResolver implements OwnerResolverInterface {
 *   public function resolveForAccount(AccountInterface $account): ?PartNumberOwner {
 *     $user = $this->entityTypeManager->getStorage('user')->load($account->id());
 *     $company = $user?->get('field_company')->entity;
 *     return $company ? PartNumberOwner::fromEntity($company) : NULL;
 *   }
 *   public function resolveForOrder(OrderInterface $order): ?PartNumberOwner {
 *     return $this->resolveForAccount($order->getCustomer());
 *   }
 *   public function getOwnerEntityTypeIds(): array {
 *     return ['taxonomy_term'];
 *   }
 * }
 * @endcode
 * Resolving is an access decision: an owner sees every part number it
 * holds. When the answer for the current user changes within a request (an
 * organization switch), call ChainOwnerResolverInterface::reset(); Commerce
 * 4's "commerce.organization.switch" event does this automatically.
 *
 * @section lookup Finding part numbers
 * \Drupal\commerce_customer_part_number\PartNumberLookupInterface finds an
 * owner's part numbers by number (case and spacing ignored), by variation
 * (one at a time or in a batch), and by prefix. It never looks beyond the
 * owner it is given and does not check access itself:
 * @code
 * $owner = \Drupal::service(ChainOwnerResolverInterface::class)->resolveCurrent();
 * $mapping = $owner ? \Drupal::service(PartNumberLookupInterface::class)->findByPartNumber($owner, 'ab-100') : NULL;
 * $variation = $mapping?->getVariation();
 * if ($variation && $variation->access('view')) {
 *   // Show or order $variation.
 * }
 * @endcode
 *
 * @section sync Writing part numbers from an ERP
 * Create the entities like any other, or run a CSV through the importer
 * service, which applies the same validation and duplicate checks as the UI:
 * @code
 * $state = \Drupal::service(PartNumberImporterInterface::class)
 *   ->importFile('/path/to/file.csv', new ImportOptions(customerIdentifier: 'mail'));
 * if ($state['fatal'] || $state['counts']['failed']) {
 *   // Report $state['fatal'] or $state['errors'].
 * }
 * @endcode
 * The Drush command commerce-customer-part-number:import does the same and
 * exits non-zero when any row failed.
 *
 * @section events Events
 * - CustomerPartNumberEvents::ORDER_ITEM_PART_NUMBER
 *   (\Drupal\commerce_customer_part_number\Event\OrderItemPartNumberEvent):
 *   change the text stored on an order item, in the cart and at placement.
 * - CustomerPartNumberEvents::IMPORT_HEADER
 *   (\Drupal\commerce_customer_part_number\Event\ImportHeaderEvent): map a
 *   file's own headings onto the importer's columns.
 * - CustomerPartNumberEvents::IMPORT_ROW
 *   (\Drupal\commerce_customer_part_number\Event\ImportRowEvent): rewrite
 *   or reject a row before it is validated.
 *
 * @code
 * public static function getSubscribedEvents(): array {
 *   return [CustomerPartNumberEvents::IMPORT_HEADER => 'mapErpHeadings'];
 * }
 *
 * public function mapErpHeadings(ImportHeaderEvent $event): void {
 *   $columns = $event->getColumns();
 *   if (isset($columns['buyer_item'])) {
 *     $columns['part_number'] = $columns['buyer_item'];
 *     $event->setColumns($columns);
 *   }
 * }
 * @endcode
 *
 * @section caching Caching
 * Anything rendered from a customer's part numbers must vary by the
 * "commerce_customer_part_number_owner" cache context and carry the owner's
 * list tag from CustomerPartNumber::ownerCacheTag(). Never render a part
 * number for a page that the anonymous page cache can store: it ignores
 * cache contexts and max-age. Product pages use a placeholder for this.
 * @}
 */
