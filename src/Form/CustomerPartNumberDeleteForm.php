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
   * A customer deleting on the entity's own page returns to their own list
   * too: the staff list behind it would deny them.
   *
   * @return \Drupal\Core\Url|null
   *   The list URL, or NULL on the admin route for staff.
   */
  protected function getListUrl(): ?Url {
    $user = $this->getRouteMatch()->getParameter('user');
    if (!$user instanceof UserInterface && !$this->currentUser()->hasPermission('administer commerce_customer_part_number')) {
      return Url::fromRoute('commerce_customer_part_number.user_list', ['user' => $this->currentUser()->id()]);
    }
    return $user instanceof UserInterface ? Url::fromRoute('commerce_customer_part_number.user_list', ['user' => $user->id()]) : NULL;
  }

}
