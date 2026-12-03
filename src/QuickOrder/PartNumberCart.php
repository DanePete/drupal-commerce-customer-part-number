<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\QuickOrder;

use Drupal\Component\Utility\Number;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\commerce_cart\CartManagerInterface;
use Drupal\commerce_cart\CartProviderInterface;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\Resolver\OrderTypeResolverInterface;
use Drupal\commerce_store\CurrentStoreInterface;
use Drupal\commerce_store\SelectStoreTrait;

/**
 * Default part number cart service.
 *
 * Every line goes through the same checks as Commerce's add to cart form
 * (store, availability, the order item's constraints), so ordering by part
 * number can never buy something the product page would refuse.
 */
class PartNumberCart implements PartNumberCartInterface {

  use SelectStoreTrait;
  use StringTranslationTrait;

  /**
   * Constructs a PartNumberCart.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   * @param \Drupal\commerce_cart\CartManagerInterface $cartManager
   *   The cart manager.
   * @param \Drupal\commerce_cart\CartProviderInterface $cartProvider
   *   The cart provider.
   * @param \Drupal\commerce_order\Resolver\OrderTypeResolverInterface $orderTypeResolver
   *   The order type resolver.
   * @param \Drupal\commerce_store\CurrentStoreInterface $current_store
   *   The current store, used by SelectStoreTrait.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(
    protected ChainOwnerResolverInterface $ownerResolver,
    protected PartNumberLookupInterface $lookup,
    protected CartManagerInterface $cartManager,
    protected CartProviderInterface $cartProvider,
    protected OrderTypeResolverInterface $orderTypeResolver,
    CurrentStoreInterface $current_store,
    protected AccountInterface $currentUser,
  ) {
    // Declared (untyped) by SelectStoreTrait, so it cannot be promoted.
    $this->currentStore = $current_store;
  }

  /**
   * {@inheritdoc}
   */
  public function prepare(array $lines): array {
    $items = [];
    $errors = [];
    $owner = NULL;
    if ($this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::VIEW_OWN) || $this->currentUser->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN)) {
      $owner = $this->ownerResolver->resolveCurrent();
    }

    foreach ($lines as $line) {
      $number = $line['line'];
      $part_number = $line['part_number'];
      $mapping = $owner ? $this->lookup->findByPartNumber($owner, $part_number) : NULL;
      // "R1,5" reads as five of R1, but may be the part number "R1,5": when
      // the whole line names another of the customer's part numbers, guessing
      // either way could order the wrong product.
      $whole = $owner && isset($line['unsplit']) ? $this->lookup->findByPartNumber($owner, $line['unsplit']) : NULL;
      if ($whole && (!$mapping || (int) $whole->id() !== (int) $mapping->id())) {
        $errors[] = [
          'line' => $number,
          'message' => $this->t('"@line" is your part number @part_number, but it also reads as @split with a quantity of @quantity. Write the quantity after it, for example "@part_number; 1".', [
            '@line' => $line['unsplit'],
            '@part_number' => $whole->getPartNumber(),
            '@split' => $part_number,
            '@quantity' => $line['quantity'],
          ]),
        ];
        continue;
      }
      if (!$mapping) {
        // The same words whether the part number belongs to nobody or to
        // another customer: nothing here reveals other customers' numbers.
        $errors[] = [
          'line' => $number,
          'message' => $this->t('"@part_number" is not one of your part numbers.', ['@part_number' => $part_number]),
        ];
        continue;
      }
      $variation = $mapping->getVariation();
      if (!$variation || !$variation->access('view', $this->currentUser) || !$variation->isPublished()) {
        $errors[] = [
          'line' => $number,
          'message' => $this->t('@part_number is not available to order.', ['@part_number' => $mapping->getPartNumber()]),
        ];
        continue;
      }
      try {
        $store = $this->selectStore($variation);
      }
      catch (\Exception) {
        $errors[] = [
          'line' => $number,
          'message' => $this->t('@part_number cannot be bought from this store.', ['@part_number' => $mapping->getPartNumber()]),
        ];
        continue;
      }

      $order_item = $this->cartManager->createOrderItem($variation, $line['quantity']);
      $step = $this->quantityStep($order_item);
      if ($step !== NULL && ((float) $line['quantity'] < (float) $step || !Number::validStep((float) $line['quantity'], (float) $step, (float) $step))) {
        $errors[] = [
          'line' => $number,
          'message' => $this->t('@part_number is sold in steps of @step, so @quantity cannot be ordered.', [
            '@part_number' => $mapping->getPartNumber(),
            '@step' => $step,
            '@quantity' => $line['quantity'],
          ]),
        ];
        continue;
      }
      // Validate against the cart it will join, so availability checks see
      // the right customer and store.
      $cart = $this->cartProvider->getCart($this->orderTypeResolver->resolve($order_item), $store);
      if ($cart) {
        $order_item->set('order_id', $cart->id());
      }
      $other_fields = array_diff(array_keys($order_item->getFieldDefinitions()), ['purchased_entity', 'quantity']);
      $violations = $order_item->validate()->filterByFields($other_fields);
      if ($violations->count()) {
        $errors[] = [
          'line' => $number,
          'message' => $this->t('@part_number: @message', [
            '@part_number' => $mapping->getPartNumber(),
            '@message' => strip_tags((string) $violations->get(0)->getMessage()),
          ]),
        ];
        continue;
      }
      $items[] = [
        'line' => $number,
        'part_number' => $mapping->getPartNumber(),
        'order_item' => $order_item,
        'store' => $store,
      ];
    }
    return ['items' => $items, 'errors' => $errors];
  }

  /**
   * Gets the quantity step the product page's add to cart form enforces.
   *
   * Commerce's add to cart form uses the order item type's "add_to_cart"
   * form display. When it shows the quantity with Commerce's quantity
   * widget, the browser and core's number element accept only multiples of
   * the widget's step, starting at the step itself; a pasted line must not
   * buy what that form refuses. When the quantity is hidden, the product
   * page offers no choice and nothing narrower than the parser's rules
   * applies.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $order_item
   *   The order item the line would add.
   *
   * @return string|null
   *   The step, or NULL when the form does not restrict the quantity.
   */
  protected function quantityStep(OrderItemInterface $order_item): ?string {
    $component = EntityFormDisplay::collectRenderDisplay($order_item, 'add_to_cart')->getComponent('quantity');
    if (!is_array($component)) {
      return NULL;
    }
    // Commerce's widget defaults to a step of 1 when none is stored.
    $step = $component['settings']['step'] ?? (($component['type'] ?? '') === 'commerce_quantity' ? '1' : NULL);
    return is_numeric($step) && (float) $step > 0 ? (string) $step : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function add(array $items): array {
    $saved = [];
    foreach ($items as $item) {
      $order_item = $item['order_item'];
      $order_type_id = $this->orderTypeResolver->resolve($order_item);
      $cart = $this->cartProvider->getCart($order_type_id, $item['store']) ?: $this->cartProvider->createCart($order_type_id, $item['store']);
      $saved[] = $this->cartManager->addOrderItem($cart, $order_item);
    }
    return $saved;
  }

}
