<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Entity\ContentEntityDeleteForm;
use Drupal\Core\Url;
use Drupal\user\UserInterface;

/**
 * Deletes a customer part number, returning to the list it came from.
 *
 * Deleting a mapping never changes placed orders: they keep the part
 * number frozen on their lines.
 */
class CustomerPartNumberDeleteForm extends ContentEntityDeleteForm {

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('Orders already placed keep showing this part number. This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return $this->getListUrl() ?? parent::getCancelUrl();
  }

  /**
   * {@inheritdoc}
   */
  protected function getRedirectUrl() {
    return $this->getListUrl() ?? parent::getRedirectUrl();
  }

  /**
   * Gets the self-service list, when deleting from it.
   *
   * @return \Drupal\Core\Url|null
   *   The list URL, or NULL on the admin route.
   */
  protected function getListUrl(): ?Url {
    $user = $this->getRouteMatch()->getParameter('user');
    return $user instanceof UserInterface ? Url::fromRoute('commerce_customer_part_number.user_list', ['user' => $user->id()]) : NULL;
  }

}
