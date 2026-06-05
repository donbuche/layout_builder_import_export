<?php

declare(strict_types=1);

namespace Drupal\layout_builder_import_export\Service;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\RevisionableInterface;

/**
 * Collects exportable text items from a block_content entity and its paragraph tree.
 *
 * This service is the single source of truth for:
 *   - which field types are considered editorial text,
 *   - which field names are excluded from exports,
 *   - how paragraphs are traversed (up to MAX_DEPTH levels deep).
 *
 * Both the export controller and the Quick Edit form depend on this service so
 * that filter rules and traversal logic are never duplicated.
 */
class BlockTextExporter {

  /**
   * Drupal field types whose stored value is human-readable text.
   */
  private const TEXT_FIELD_TYPES = [
    'string',
    'string_long',
    'text',
    'text_long',
    'text_with_summary',
  ];

  /**
   * Exact field names that are never editorial content.
   *
   * These are technical or styling fields that happen to use a text storage
   * type but do not contain human-readable prose worth exporting.
   */
  private const NON_EDITORIAL_FIELDS = [
    'field_attribute_class',
    'field_attribute_id',
    'field_attribute_rel',
    'field_attribute_target',
    'field_html_tag',
    'field_accordion_behavior',
  ];

  /**
   * Substrings that, when found in a field name, mark it as non-editorial.
   */
  private const NON_EDITORIAL_FIELD_PATTERNS = [
    'icon',
  ];

  /**
   * Maximum paragraph nesting depth to traverse.
   *
   * Depth 1 = paragraphs directly inside block_content (via field_content).
   * Depth 2 = paragraphs inside those paragraphs (e.g. list items).
   * Depth 3 = one more level (e.g. title inside a list item).
   */
  private const MAX_DEPTH = 3;

  /**
   * Returns all exportable text items from a block and its full paragraph tree.
   *
   * Each item in the returned array contains:
   *   - id              Composite key: entity_type:entity_id:revision_id:field:delta
   *   - field           Machine name of the source field
   *   - field_type      Drupal field type (string, text_long, etc.)
   *   - field_label     Human-readable field label
   *   - bundle          Bundle of the entity that owns the field
   *   - paragraph_entity_id  Numeric ID of the owning entity (used for UI grouping)
   *   - langcode        Language code of the block
   *   - original        Current field value
   *
   * @param \Drupal\block_content\BlockContentInterface $block
   *   The block to export.
   * @param string $langcode
   *   Language code to record on each item.
   *
   * @return array<int, array<string, mixed>>
   */
  public function collectItems(BlockContentInterface $block, string $langcode): array {
    // Read from the correct language translation. If the translation does not
    // exist yet, fall back to the block's default language so the editor at
    // least sees the source text as a reference.
    if ($block->hasTranslation($langcode)) {
      $block = $block->getTranslation($langcode);
    }

    $items = $this->extractTextItems($block, $langcode);

    foreach ($block->getFields() as $fieldList) {
      if ($fieldList->getFieldDefinition()->getType() !== 'entity_reference_revisions') {
        continue;
      }

      foreach ($fieldList as $fieldItem) {
        $child = $fieldItem->entity ?? NULL;
        if (!$child instanceof ContentEntityInterface) {
          continue;
        }

        $items = array_merge($items, $this->extractFromEntity($child, $langcode, 1));
      }
    }

    return $items;
  }

  /**
   * Returns TRUE if the field name should be excluded from exports.
   *
   * By Drupal convention every user-defined field starts with "field_".
   * Base fields (langcode, status, parent_id, etc.) never do, so they are
   * always excluded.
   *
   * @param string $fieldName
   *   The machine name of the field.
   */
  public function isNonEditorial(string $fieldName): bool {
    if (!str_starts_with($fieldName, 'field_')) {
      return TRUE;
    }

    if (in_array($fieldName, self::NON_EDITORIAL_FIELDS, TRUE)) {
      return TRUE;
    }

    foreach (self::NON_EDITORIAL_FIELD_PATTERNS as $pattern) {
      if (str_contains($fieldName, $pattern)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  // ---------------------------------------------------------------------------
  // Internal traversal
  // ---------------------------------------------------------------------------

  /**
   * Recursively extracts text items from a paragraph entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   * @param string $langcode
   * @param int $depth  Current recursion depth (starts at 1).
   *
   * @return array<int, array<string, mixed>>
   */
  private function extractFromEntity(ContentEntityInterface $entity, string $langcode, int $depth): array {
    // Resolve every paragraph to the target language so the form shows the
    // already-translated values rather than the source language. Falls back to
    // the default language when no translation exists yet.
    if ($entity->hasTranslation($langcode)) {
      $entity = $entity->getTranslation($langcode);
    }

    $items = $this->extractTextItems($entity, $langcode);

    if ($depth < self::MAX_DEPTH) {
      foreach ($entity->getFields() as $fieldList) {
        if ($fieldList->getFieldDefinition()->getType() !== 'entity_reference_revisions') {
          continue;
        }

        foreach ($fieldList as $fieldItem) {
          $child = $fieldItem->entity ?? NULL;
          if (!$child instanceof ContentEntityInterface) {
            continue;
          }

          $items = array_merge($items, $this->extractFromEntity($child, $langcode, $depth + 1));
        }
      }
    }

    return $items;
  }

  /**
   * Extracts editorial text field values from a single content entity.
   *
   * Handles two categories of exportable fields:
   *   - Text fields (string, text_long, etc.): exports the plain `value` property.
   *   - Link fields: exports only the human-readable `title`, never the URI.
   *     Links with an empty title are skipped (title is optional in Drupal).
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   * @param string $langcode
   *
   * @return array<int, array<string, mixed>>
   */
  private function extractTextItems(ContentEntityInterface $entity, string $langcode): array {
    $items      = [];
    $entityType = $entity->getEntityTypeId();
    $entityId   = (int) $entity->id();
    $revisionId = $entity instanceof RevisionableInterface ? (int) $entity->getRevisionId() : NULL;
    $bundle     = method_exists($entity, 'bundle') ? $entity->bundle() : '';

    foreach ($entity->getFields() as $fieldName => $fieldList) {
      $definition = $fieldList->getFieldDefinition();
      $fieldType  = $definition->getType();

      $isText = in_array($fieldType, self::TEXT_FIELD_TYPES, TRUE);
      $isLink = $fieldType === 'link';

      if (!$isText && !$isLink) {
        continue;
      }

      if ($this->isNonEditorial($fieldName)) {
        continue;
      }

      $fieldLabel = (string) $definition->getLabel();

      foreach ($fieldList as $delta => $fieldItem) {
        $baseId = implode(':', [$entityType, $entityId, $revisionId ?? '0', $fieldName, $delta]);

        if ($isLink) {
          // Link fields export two separate items: one for the URI and one for
          // the human-readable title. The item ID has a 6th segment identifying
          // the property. Either part may be absent; skip empty ones.
          $uri   = $fieldItem->uri   ?? NULL;
          $title = $fieldItem->title ?? NULL;

          if (is_string($uri) && trim($uri) !== '') {
            $items[] = $this->buildLinkItem($baseId, $fieldName, $fieldLabel, $bundle, $entityId, $langcode, 'uri', $uri);
          }
          if (is_string($title) && trim($title) !== '') {
            $items[] = $this->buildLinkItem($baseId, $fieldName, $fieldLabel, $bundle, $entityId, $langcode, 'title', $title);
          }
        }
        else {
          $value = $fieldItem->value ?? NULL;

          if (!is_string($value) || trim($value) === '') {
            continue;
          }

          $items[] = [
            'id'                  => $baseId,
            'field'               => $fieldName,
            'field_type'          => $fieldType,
            'field_label'         => $fieldLabel,
            'bundle'              => $bundle,
            'paragraph_entity_id' => $entityId,
            'langcode'            => $langcode,
            'original'            => $value,
            // Text format used by the CKEditor widget. NULL for plain string fields.
            'format'              => $fieldItem->format ?? NULL,
          ];
        }
      }
    }

    return $items;
  }

  /**
   * Builds a single export item for one property (uri or title) of a link field.
   *
   * The item ID uses a 6-segment format:
   *   entity_type:entity_id:revision_id:field_name:delta:property
   *
   * This extends the standard 5-segment format and is recognised by persistItems
   * in BlockQuickEditForm. Existing 5-segment items are unaffected.
   *
   * @return array<string, mixed>
   */
  private function buildLinkItem(
    string $baseId,
    string $fieldName,
    string $fieldLabel,
    string $bundle,
    int $entityId,
    string $langcode,
    string $property,
    string $value,
  ): array {
    return [
      'id'                  => $baseId . ':' . $property,
      'field'               => $fieldName . '.' . $property,
      'field_type'          => 'link',
      'field_label'         => $fieldLabel . ' — ' . ($property === 'uri' ? 'URL' : 'Link text'),
      'bundle'              => $bundle,
      'paragraph_entity_id' => $entityId,
      'langcode'            => $langcode,
      'original'            => $value,
      'format'              => NULL,
    ];
  }

}
