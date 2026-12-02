<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\CustomerPartNumberListBuilder;
use Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface;
use Drupal\commerce_customer_part_number\PartNumberLookupInterface;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Customer-facing pages: the own list and the part number autocomplete.
 */
class PartNumberController extends ControllerBase {

  /**
   * The most autocomplete suggestions returned.
   */
  public const AUTOCOMPLETE_LIMIT = 10;

  /**
   * The most variations one data request may ask about.
   */
  public const DATA_VARIATION_LIMIT = 200;

  /**
   * The most part numbers one data request may ask about.
   */
  public const DATA_PART_NUMBER_LIMIT = 50;

  /**
   * Constructs a PartNumberController.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\ChainOwnerResolverInterface $ownerResolver
   *   The owner resolver.
   * @param \Drupal\commerce_customer_part_number\PartNumberLookupInterface $lookup
   *   The lookup.
   */
  public function __construct(
    protected ChainOwnerResolverInterface $ownerResolver,
    protected PartNumberLookupInterface $lookup,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(ChainOwnerResolverInterface::class),
      $container->get(PartNumberLookupInterface::class),
    );
  }

  /**
   * Lists one customer's own part numbers.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user whose part numbers to list.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function userList(UserInterface $user): array {
    $list_builder = $this->entityTypeManager()->getListBuilder('commerce_customer_part_number');
    assert($list_builder instanceof CustomerPartNumberListBuilder);
    $owner = $this->ownerResolver->resolveForAccount($user);
    $list_builder->setSelfService($user, $owner);

    $build = [];
    $links = [];
    if ($this->currentUser()->hasPermission(CustomerPartNumberAccessControlHandler::MANAGE_OWN) || $this->currentUser()->hasPermission('administer commerce_customer_part_number')) {
      $links['add'] = [
        'title' => $this->t('Add a part number'),
        'url' => Url::fromRoute('commerce_customer_part_number.user_add', ['user' => $user->id()]),
      ];
      $links['import'] = [
        'title' => $this->t('Import from CSV'),
        'url' => Url::fromRoute('commerce_customer_part_number.user_import', ['user' => $user->id()]),
      ];
    }
    $links['export'] = [
      'title' => $this->t('Export to CSV'),
      'url' => Url::fromRoute('commerce_customer_part_number.user_export', ['user' => $user->id()]),
    ];
    $links['quick_order'] = [
      'title' => $this->t('Order by part number'),
      'url' => Url::fromRoute('commerce_customer_part_number.quick_order'),
    ];
    $build['links'] = [
      '#theme' => 'links',
      '#links' => array_filter($links, static fn (array $link): bool => $link['url']->access()),
      '#attributes' => ['class' => ['action-links']],
    ];
    $build['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Your own part numbers are shown on product pages, in your cart and on your orders, and you can search and order with them. Nobody else can see them.'),
    ];
    $build['list'] = $list_builder->render();
    $build['#cache']['contexts'][] = 'user.permissions';
    $build['#cache']['tags'] = $user->getCacheTags();
    return $build;
  }

  /**
   * Suggests the current customer's own part numbers.
   *
   * Only part numbers of the owner the current user shops as are ever
   * returned, and only for products the user can view. Labels are escaped
   * because core's autocomplete renders them as HTML.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, with the typed text in "q".
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The matches.
   */
  public function autocomplete(Request $request): JsonResponse {
    $matches = [];
    $typed = (string) $request->query->get('q', '');
    $owner = $this->ownerResolver->resolveCurrent();
    if ($owner && $typed !== '' && mb_strlen($typed) <= PartNumberNormalizerInterface::MAX_LENGTH) {
      foreach ($this->lookup->matchPrefix($owner, $typed, self::AUTOCOMPLETE_LIMIT) as $mapping) {
        $variation = $mapping->getVariation();
        if (!$variation || !$variation->access('view')) {
          continue;
        }
        $matches[] = [
          'value' => $mapping->getPartNumber(),
          'label' => Html::escape(sprintf('%s: %s (%s)', $mapping->getPartNumber(), $variation->label(), $variation->getSku())),
        ];
      }
    }
    $response = new JsonResponse($matches);
    // Per customer and never worth caching: keep it out of shared caches.
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

  /**
   * Returns the current customer's part numbers as JSON, for headless fronts.
   *
   * Query parameters (both optional, both repeatable):
   * - variation[]: variation IDs; the answer gives each one's part number.
   * - part_number[]: part numbers as the customer writes them; the answer
   *   gives the variation behind each one.
   *
   * Only the current customer's own part numbers, and only for variations
   * the customer may view; never cached outside the browser.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   {"variations": {id: {part_number, description}}, "part_numbers":
   *   {typed: {variation, sku, part_number}}}; unknown ones are left out.
   */
  public function data(Request $request): JsonResponse {
    $variation_ids = array_values(array_unique(array_filter(array_map('intval', $this->queryList($request, 'variation')), static fn (int $id): bool => $id > 0)));
    $typed = array_values(array_unique(array_filter(array_map('strval', $this->queryList($request, 'part_number')), static fn (string $value): bool => $value !== '' && mb_strlen($value) <= PartNumberNormalizerInterface::MAX_LENGTH)));
    if (count($variation_ids) > self::DATA_VARIATION_LIMIT || count($typed) > self::DATA_PART_NUMBER_LIMIT) {
      $response = new JsonResponse([
        'message' => (string) $this->t('Ask about at most @variations variations and @part_numbers part numbers at once.', [
          '@variations' => self::DATA_VARIATION_LIMIT,
          '@part_numbers' => self::DATA_PART_NUMBER_LIMIT,
        ]),
      ], 400);
      $response->setPrivate();
      $response->headers->addCacheControlDirective('no-store');
      return $response;
    }
    $data = ['variations' => new \stdClass(), 'part_numbers' => new \stdClass()];
    $owner = $this->ownerResolver->resolveCurrent();
    if ($owner) {
      $variations = [];
      foreach ($this->lookup->findByVariations($owner, $variation_ids) as $mapping) {
        $variation = $mapping->getVariation();
        if ($variation && $variation->access('view')) {
          $variations[(string) $variation->id()] = [
            'part_number' => $mapping->getPartNumber(),
            'description' => $mapping->getDescription(),
          ];
        }
      }
      $part_numbers = [];
      foreach ($typed as $value) {
        $mapping = $this->lookup->findByPartNumber($owner, $value);
        $variation = $mapping?->getVariation();
        if ($mapping && $variation && $variation->access('view')) {
          $part_numbers[$value] = [
            'variation' => (int) $variation->id(),
            'sku' => (string) $variation->getSku(),
            'part_number' => $mapping->getPartNumber(),
          ];
        }
      }
      $data = [
        // Cast, since PHP makes keys such as "0" and "1" a list, which JSON
        // would write as an array instead of the promised object.
        'variations' => (object) $variations,
        'part_numbers' => (object) $part_numbers,
      ];
    }
    $response = new JsonResponse($data);
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

  /**
   * Reads a query parameter that may be given once or as a list.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $name
   *   The parameter name.
   *
   * @return array<int|string, mixed>
   *   The values; scalars only.
   */
  protected function queryList(Request $request, string $name): array {
    $value = $request->query->all()[$name] ?? [];
    $values = is_array($value) ? $value : explode(',', (string) $value);
    return array_filter($values, 'is_scalar');
  }

}
