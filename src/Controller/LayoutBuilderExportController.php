<?php

declare(strict_types=1);

namespace Drupal\layout_builder_import_export\Controller;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\layout_builder_import_export\Service\BlockTextExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Provides JSON export and debug endpoints for block_content entities.
 *
 * Routes:
 *   /admin/content/layout-builder-export/block/{block_content}
 *   /admin/content/layout-builder-export-debug/block/{block_content}
 */
class LayoutBuilderExportController extends ControllerBase {

  public function __construct(
    private readonly BlockTextExporter $exporter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('layout_builder_import_export.block_text_exporter'),
    );
  }

  // ---------------------------------------------------------------------------
  // Public routes
  // ---------------------------------------------------------------------------

  /**
   * Returns a clean JSON export of all editorial text in a block_content entity.
   *
   * The payload is designed for safe import: each item carries a composite ID
   * that encodes the target entity, revision, field, and delta. The consumer
   * (human or AI) fills in new_value and posts the document back to the Quick
   * Edit form or a future import endpoint.
   */
  public function export(BlockContentInterface $block_content): JsonResponse {
    $langcode   = $block_content->language()->getId();
    $exportedAt = (new \DateTime('now', new \DateTimeZone('UTC')))->format(\DateTime::ATOM);
    $items      = $this->exporter->collectItems($block_content, $langcode);
    $warnings   = [];

    if (empty($items)) {
      $warnings[] = 'No exportable text fields found on this block or its paragraphs.';
    }

    // Strip internal UI fields — the JSON payload exposes only what an importer needs.
    $jsonItems = array_map(static fn($item) => [
      'id'        => $item['id'],
      'field'     => $item['field'],
      'langcode'  => $item['langcode'],
      'original'  => $item['original'],
      'new_value' => '',
    ], $items);

    return $this->jsonResponse([
      'meta' => [
        'block_id'        => (int) $block_content->id(),
        'block_label'     => $block_content->label(),
        'block_bundle'    => $block_content->bundle(),
        'source_langcode' => $langcode,
        'exported_at'     => $exportedAt,
      ],
      'items'    => $jsonItems,
      'warnings' => $warnings,
    ]);
  }

  /**
   * Returns the complete field structure of a block_content entity for inspection.
   *
   * Unlike the export endpoint this response is read-only and not intended for
   * import. It exposes every field (including computed and system fields) with
   * type metadata and resolved entity references one level deep, making it
   * useful for diagnosing missing fields in the normal export.
   */
  public function debug(BlockContentInterface $block_content): JsonResponse {
    $exportedAt = (new \DateTime('now', new \DateTimeZone('UTC')))->format(\DateTime::ATOM);

    return $this->jsonResponse([
      'meta' => [
        'block_id'     => (int) $block_content->id(),
        'block_label'  => $block_content->label(),
        'block_bundle' => $block_content->bundle(),
        'langcode'     => $block_content->language()->getId(),
        'exported_at'  => $exportedAt,
      ],
      'block' => $this->buildDebugBlock($block_content),
    ]);
  }

  // ---------------------------------------------------------------------------
  // Debug helpers
  // ---------------------------------------------------------------------------

  /**
   * Builds a complete field-level description of a block_content entity.
   *
   * @return array<string, mixed>
   */
  private function buildDebugBlock(BlockContentInterface $block): array {
    $revisionId = (int) $block->getRevisionId();

    $data = [
      'entity_id'   => (int) $block->id(),
      'revision_id' => $revisionId,
      'bundle'      => $block->bundle(),
      'label'       => $block->label(),
      'langcode'    => $block->language()->getId(),
      'fields'      => [],
    ];

    foreach ($block->getFields() as $fieldName => $fieldList) {
      $data['fields'][$fieldName] = $this->buildDebugField($fieldName, $fieldList);
    }

    return $data;
  }

  /**
   * Describes a single field: type, label, cardinality, and simplified values.
   *
   * @return array<string, mixed>
   */
  private function buildDebugField(string $fieldName, FieldItemListInterface $fieldList): array {
    $definition  = $fieldList->getFieldDefinition();
    $storageDef  = $definition->getFieldStorageDefinition();
    $cardinality = method_exists($storageDef, 'getCardinality') ? $storageDef->getCardinality() : NULL;

    return [
      'field_name'  => $fieldName,
      'field_type'  => $definition->getType(),
      'field_label' => (string) $definition->getLabel(),
      'is_empty'    => $fieldList->isEmpty(),
      'is_computed' => $definition->isComputed(),
      'cardinality' => $cardinality,
      'values'      => $this->buildDebugValues($fieldList, $definition),
    ];
  }

  /**
   * Returns simplified, safe representations of all values in a field list.
   *
   * Entity reference fields are resolved one level deep. Recursion stops there
   * to avoid potentially enormous responses.
   *
   * @return array<int, mixed>
   */
  private function buildDebugValues(FieldItemListInterface $fieldList, FieldDefinitionInterface $definition): array {
    $values    = [];
    $fieldType = $definition->getType();
    $isRef     = in_array($fieldType, ['entity_reference', 'entity_reference_revisions'], TRUE);

    foreach ($fieldList as $delta => $item) {
      $values[$delta] = $isRef
        ? $this->buildDebugRefItem($item, $definition)
        : $this->buildDebugScalarItem($item);
    }

    return $values;
  }

  /**
   * Returns a safe scalar snapshot of a field item's stored properties.
   *
   * Only the subset of properties relevant for editorial inspection is kept
   * (value, summary, format, uri, title, alt). Raw values are returned as-is
   * when none of those keys are present.
   */
  private function buildDebugScalarItem(mixed $item): mixed {
    if ($item === NULL) {
      return NULL;
    }

    $raw = $item->getValue();

    if (!is_array($raw)) {
      return $raw;
    }

    $keep = [];
    foreach (['value', 'summary', 'format', 'uri', 'title', 'alt'] as $prop) {
      if (array_key_exists($prop, $raw)) {
        $keep[$prop] = $raw[$prop];
      }
    }

    return $keep ?: $raw;
  }

  /**
   * Describes an entity reference item and loads the referenced entity once.
   *
   * Uses RevisionableStorageInterface to load a specific revision when a
   * revision ID is present, falling back to loading by entity ID otherwise.
   *
   * @return array<string, mixed>
   */
  private function buildDebugRefItem(mixed $item, FieldDefinitionInterface $definition): array {
    $targetType  = $definition->getFieldStorageDefinition()->getSetting('target_type');
    $targetId    = $item->target_id ?? NULL;
    $targetRevId = $item->target_revision_id ?? NULL;

    $result = [
      'target_type'        => $targetType,
      'target_id'          => $targetId,
      'target_revision_id' => $targetRevId,
      'referenced_entity'  => NULL,
    ];

    if ($targetId === NULL) {
      return $result;
    }

    try {
      $storage = $this->entityTypeManager()->getStorage($targetType);

      if ($targetRevId !== NULL && $storage instanceof RevisionableStorageInterface) {
        $entity = $storage->loadRevision($targetRevId);
      }
      else {
        $entity = $storage->load($targetId);
      }

      // Only expose the entity if the current user is allowed to view it.
      if ($entity instanceof EntityInterface && $entity->access('view', $this->currentUser())) {
        $result['referenced_entity'] = $this->buildDebugEntitySummary($entity);
      }
      elseif ($entity instanceof EntityInterface) {
        $result['referenced_entity'] = ['error' => 'Access denied.'];
      }
    }
    catch (\Exception) {
      $result['referenced_entity'] = ['error' => 'Could not load referenced entity.'];
    }

    return $result;
  }

  /**
   * Provides a one-level-deep field summary of any entity without further recursion.
   *
   * @return array<string, mixed>
   */
  private function buildDebugEntitySummary(EntityInterface $entity): array {
    $summary = [
      'entity_type' => $entity->getEntityTypeId(),
      'entity_id'   => $entity->id(),
      'bundle'      => method_exists($entity, 'bundle') ? $entity->bundle() : NULL,
      'label'       => $entity->label(),
      'fields'      => [],
    ];

    if (!method_exists($entity, 'getFields')) {
      return $summary;
    }

    foreach ($entity->getFields() as $fieldName => $fieldList) {
      $definition = $fieldList->getFieldDefinition();
      $summary['fields'][$fieldName] = [
        'field_name'  => $fieldName,
        'field_type'  => $definition->getType(),
        'field_label' => (string) $definition->getLabel(),
        'is_empty'    => $fieldList->isEmpty(),
        'values'      => $fieldList->isEmpty() ? NULL : $this->buildDebugScalarItem($fieldList->first()),
      ];
    }

    return $summary;
  }

  // ---------------------------------------------------------------------------
  // Response helper
  // ---------------------------------------------------------------------------

  /**
   * Creates a JsonResponse with human-readable encoding.
   *
   * JSON_UNESCAPED_UNICODE and JSON_UNESCAPED_SLASHES ensure that accented
   * characters and HTML tags appear as-is rather than as escape sequences,
   * making the output legible without a JSON viewer.
   *
   * @param array<string, mixed> $data
   */
  private function jsonResponse(array $data): JsonResponse {
    $response = new JsonResponse($data);
    $response->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $response;
  }

}
