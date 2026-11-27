<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Entity;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_customer_part_number\CustomerPartNumberAccessControlHandler;
use Drupal\commerce_customer_part_number\CustomerPartNumberListBuilder;
use Drupal\commerce_customer_part_number\CustomerPartNumberQueryAccessHandler;
use Drupal\commerce_customer_part_number\CustomerPartNumberStorageSchema;
use Drupal\commerce_customer_part_number\CustomerPartNumberViewsData;
use Drupal\commerce_customer_part_number\Form\CustomerPartNumberDeleteForm;
use Drupal\commerce_customer_part_number\Form\CustomerPartNumberDeleteMultipleForm;
use Drupal\commerce_customer_part_number\Form\CustomerPartNumberForm;
use Drupal\commerce_customer_part_number\Owner\PartNumberOwner;
use Drupal\commerce_customer_part_number\PartNumberNormalizerInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;

/**
 * Defines the customer part number entity.
 *
 * Marked internal so JSON:API and REST never expose it: their collection
 * routes would turn per-owner rows into a cross-customer listing. It is not
 * fieldable through the UI for the same reason; a configurable reference
 * field here would give Views a reverse relationship that skips the owner
 * filter.
 */
#[ContentEntityType(
  id: 'commerce_customer_part_number',
  label: new TranslatableMarkup('Customer part number'),
  label_collection: new TranslatableMarkup('Customer part numbers'),
  label_singular: new TranslatableMarkup('customer part number'),
  label_plural: new TranslatableMarkup('customer part numbers'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'part_number',
  ],
  handlers: [
    'storage_schema' => CustomerPartNumberStorageSchema::class,
    'access' => CustomerPartNumberAccessControlHandler::class,
    'query_access' => CustomerPartNumberQueryAccessHandler::class,
    'list_builder' => CustomerPartNumberListBuilder::class,
    'views_data' => CustomerPartNumberViewsData::class,
    'form' => [
      'default' => CustomerPartNumberForm::class,
      'add' => CustomerPartNumberForm::class,
      'edit' => CustomerPartNumberForm::class,
      'delete' => CustomerPartNumberDeleteForm::class,
      'delete-multiple-confirm' => CustomerPartNumberDeleteMultipleForm::class,
    ],
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/commerce/customer-part-numbers',
    'add-form' => '/admin/commerce/customer-part-numbers/add',
    'edit-form' => '/admin/commerce/customer-part-numbers/{commerce_customer_part_number}/edit',
    'delete-form' => '/admin/commerce/customer-part-numbers/{commerce_customer_part_number}/delete',
    'delete-multiple-form' => '/admin/commerce/customer-part-numbers/delete',
  ],
  admin_permission: 'administer commerce_customer_part_number',
  base_table: 'commerce_customer_part_number',
  internal: TRUE,
  label_count: [
    'singular' => '@count customer part number',
    'plural' => '@count customer part numbers',
  ],
  constraints: [
    'CustomerPartNumberUnique' => [],
  ],
)]
class CustomerPartNumber extends ContentEntityBase implements CustomerPartNumberInterface {

  use EntityChangedTrait;

  /**
   * Builds the list cache tag for one owner's part numbers.
   *
   * Anything rendered from an owner's part numbers carries this tag, so a
   * change for one customer never invalidates another customer's pages.
   *
   * @param \Drupal\commerce_customer_part_number\Owner\PartNumberOwner $owner
   *   The owner.
   *
   * @return string
   *   The cache tag.
   */
  public static function ownerCacheTag(PartNumberOwner $owner): string {
    return 'commerce_customer_part_number_list:' . $owner->key();
  }

  /**
   * {@inheritdoc}
   */
  public function getPartNumberOwner(): ?PartNumberOwner {
    $type = (string) $this->get('owner_type')->value;
    $id = (int) $this->get('owner_id')->value;
    if ($type === '' || $id < 1) {
      return NULL;
    }
    return new PartNumberOwner($type, $id);
  }

  /**
   * {@inheritdoc}
   */
  public function setPartNumberOwner(PartNumberOwner $owner): static {
    $this->set('owner_type', $owner->entityTypeId);
    $this->set('owner_id', $owner->id);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getPartNumber(): string {
    return (string) $this->get('part_number')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setPartNumber(string $part_number): static {
    $this->set('part_number', $part_number);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getNormalizedPartNumber(): string {
    return (string) $this->get('part_number_normalized')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getVariation(): ?ProductVariationInterface {
    $variation = $this->get('variation')->entity;
    return $variation instanceof ProductVariationInterface ? $variation : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getVariationId(): ?int {
    $id = $this->get('variation')->target_id;
    return is_numeric($id) ? (int) $id : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function setVariation(ProductVariationInterface $variation): static {
    $this->set('variation', $variation);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return (string) $this->get('description')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setDescription(string $description): static {
    $this->set('description', $description);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getCreatedTime(): int {
    return (int) $this->get('created')->value;
  }

  /**
   * Tidies the part number and stores its comparison key.
   *
   * @param \Drupal\Core\Entity\EntityStorageInterface $storage
   *   The storage.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    // The stored key always follows the current normalizer, so a save is
    // also how existing rows pick up a changed normalization rule.
    $normalizer = \Drupal::service(PartNumberNormalizerInterface::class);
    $this->set('part_number', $normalizer->clean($this->getPartNumber()));
    $this->set('part_number_normalized', $normalizer->normalize($this->getPartNumber()));
    $this->set('description', trim($this->getDescription()));
  }

  /**
   * {@inheritdoc}
   */
  protected function getListCacheTagsToInvalidate() {
    $tags = parent::getListCacheTagsToInvalidate();
    if ($owner = $this->getPartNumberOwner()) {
      $tags[] = static::ownerCacheTag($owner);
    }
    // A re-assigned part number leaves the previous owner's lists too.
    $original = $this->getOriginal();
    if ($original instanceof CustomerPartNumberInterface && ($original_owner = $original->getPartNumberOwner())) {
      $tags[] = static::ownerCacheTag($original_owner);
    }
    return Cache::mergeTags($tags);
  }

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['owner_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Customer type'))
      ->setDescription(new TranslatableMarkup('The entity type of the customer: a user, or an organization on Commerce 4.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', EntityTypeInterface::ID_MAX_LENGTH)
      ->setSetting('case_sensitive', TRUE)
      ->setDefaultValue('user');

    $fields['owner_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Customer ID'))
      ->setDescription(new TranslatableMarkup('The ID of the user or organization this part number belongs to.'))
      ->setRequired(TRUE)
      ->setSetting('unsigned', TRUE)
      ->addPropertyConstraints('value', ['Range' => ['min' => 1]]);

    $fields['variation'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Product variation'))
      ->setDescription(new TranslatableMarkup('Start typing the SKU or the product name.'))
      // Commerce blanks base field descriptions on its entity types unless
      // asked not to; these help people fill the form.
      ->setSetting('display_description', TRUE)
      ->setRequired(TRUE)
      ->setSetting('target_type', 'commerce_product_variation')
      ->setSetting('handler', 'default')
      ->setDisplayOptions('form', [
        'type' => 'entity_reference_autocomplete',
        'weight' => 1,
        'settings' => [
          'match_operator' => 'CONTAINS',
          'match_limit' => 10,
          'size' => 60,
          'placeholder' => '',
        ],
      ]);

    $fields['part_number'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Part number'))
      ->setDescription(new TranslatableMarkup('The number as the buyer writes it. Case and extra spaces do not matter; punctuation does.'))
      ->setSetting('display_description', TRUE)
      ->setRequired(TRUE)
      ->setSetting('max_length', PartNumberNormalizerInterface::MAX_LENGTH)
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 0,
        'settings' => ['size' => 30, 'placeholder' => ''],
      ])
      ->addPropertyConstraints('value', [
        // Any character of any script is allowed except control characters,
        // which make two part numbers look identical while comparing
        // different. Whitespace (tabs, line breaks) is collapsed into single
        // spaces on save, and invisible marks (byte order mark, bidirectional
        // marks, soft hyphen) are removed; see PartNumberNormalizer::clean().
        'Regex' => [
          'pattern' => '/^(?:[^\p{Cc}]|\s)*$/u',
          'message' => new TranslatableMarkup('The part number contains control characters.'),
        ],
      ]);

    // Kept apart from the display value so lookups are exact, indexed and
    // identical on every database (binary collation via case_sensitive).
    // Upper-casing can lengthen a string ("ß" becomes "SS"), hence 255.
    $fields['part_number_normalized'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Normalized part number'))
      ->setDescription(new TranslatableMarkup('The comparison key, maintained on save.'))
      ->setSetting('max_length', 255)
      ->setSetting('case_sensitive', TRUE)
      ->setReadOnly(TRUE);

    $fields['description'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setDescription(new TranslatableMarkup("Optional: the buyer's own description, shown next to the part number."))
      ->setSetting('display_description', TRUE)
      ->setSetting('max_length', 255)
      ->setDefaultValue('')
      ->setDisplayOptions('form', [
        'type' => 'string_textfield',
        'weight' => 2,
        'settings' => ['size' => 60, 'placeholder' => ''],
      ]);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

}
