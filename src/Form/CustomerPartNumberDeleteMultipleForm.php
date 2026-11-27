<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Form;

use Drupal\Core\Entity\Form\DeleteMultipleForm;

/**
 * Confirms deleting several part numbers, naming them in the messages.
 */
class CustomerPartNumberDeleteMultipleForm extends DeleteMultipleForm {

  /**
   * {@inheritdoc}
   */
  protected function getDeletedMessage($count) {
    return $this->formatPlural($count, 'Deleted 1 customer part number.', 'Deleted @count customer part numbers.');
  }

  /**
   * {@inheritdoc}
   */
  protected function getInaccessibleMessage($count) {
    return $this->formatPlural($count, '1 customer part number was not deleted because you may not delete it.', '@count customer part numbers were not deleted because you may not delete them.');
  }

}
