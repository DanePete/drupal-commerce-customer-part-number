<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number_organization_test;

/**
 * Mirrors Commerce 4's OrganizationEntityTypeRepository::getEntityTypeId().
 */
class FakeOrganizationEntityTypeRepository {

  /**
   * Gets the site's organization entity type ID.
   *
   * @return string|null
   *   The entity type ID.
   */
  public function getEntityTypeId(): ?string {
    return 'entity_test';
  }

}
