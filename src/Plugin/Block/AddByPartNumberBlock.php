<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Link;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\Form\AddByPartNumberForm;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets a customer add a product to the cart by typing their part number.
 *
 * Shown only to users who may use part numbers, so it never appears in the
 * shared anonymous page cache.
 */
#[Block(
  id: 'commerce_customer_part_number_add',
  admin_label: new TranslatableMarkup('Order by part number'),
  category: new TranslatableMarkup('Commerce'),
)]
class AddByPartNumberBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs an AddByPartNumberBlock.
   *
   * @param array<string, mixed> $configuration
   *   The configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Form\FormBuilderInterface $formBuilder
   *   The form builder.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected FormBuilderInterface $formBuilder,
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
    return new static($configuration, $plugin_id, $plugin_definition, $container->get('form_builder'));
  }

  /**
   * Shows the block only to users who may use part numbers.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The result.
   */
  protected function blockAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIfHasPermissions($account, [
      CustomerPartNumberAccessControlHandler::VIEW_OWN,
      CustomerPartNumberAccessControlHandler::MANAGE_OWN,
    ], 'OR');
  }

  /**
   * Builds the block.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function build(): array {
    return [
      'form' => $this->formBuilder->getForm(AddByPartNumberForm::class),
      'more' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        'link' => Link::fromTextAndUrl($this->t('Order several at once'), Url::fromRoute('commerce_customer_part_number.quick_order'))->toRenderable(),
      ],
    ];
  }

}
