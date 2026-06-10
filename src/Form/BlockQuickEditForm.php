<?php

declare(strict_types=1);

namespace Drupal\layout_builder_import_export\Form;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\layout_builder_import_export\Service\BlockTextExporter;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Quick-edit form for a block_content entity.
 *
 * Accessible at /block/{block_content}/quick-edit as a local task tab alongside
 * the standard Edit and Translate tabs.
 *
 * The form provides two editing modes via vertical tabs:
 *
 *   JSON mode — Displays the pre-generated export JSON in a textarea. The user
 *   copies it, passes it to an AI or manual editor, pastes the filled result
 *   back, and submits. The form validates the structure and writes every
 *   non-empty new_value to the corresponding entity field.
 *
 *   Fields mode — Displays each text field as a labelled form input grouped by
 *   paragraph entity. Related fields appear together for editorial context.
 *
 * The active language is determined entirely by Drupal's language negotiation
 * (URL prefix). There is no manual language selector: if the user opens
 * Quick Edit at /es/block/{id}/quick-edit, the block_content entity is already
 * loaded in Spanish context and all writes target Spanish.
 *
 * Recommended translation workflow:
 *   1. Create the block_content translation using Drupal's native Translate tab.
 *   2. Navigate to the translated block URL (e.g. /es/admin/content/block).
 *   3. Open Quick Edit — the form is now in the target language context.
 *   4. Fill in new_value fields and save. The form writes to the correct
 *      language translation of each paragraph, creating the paragraph
 *      translation automatically when it does not exist.
 *
 * Prerequisite for translation: paragraph text fields must be marked as
 * Translatable in /admin/config/regional/content-language. The form warns
 * before saving if it detects non-translatable fields.
 */
class BlockQuickEditForm extends FormBase {

  public function __construct(
    private readonly BlockTextExporter $exporter,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LanguageManagerInterface $languageManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('layout_builder_import_export.block_text_exporter'),
      $container->get('entity_type.manager'),
      $container->get('language_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'layout_builder_import_export_block_quick_edit';
  }

  // ---------------------------------------------------------------------------
  // Build
  // ---------------------------------------------------------------------------

  /**
   * {@inheritdoc}
   *
   * @param array $form
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   * @param \Drupal\block_content\BlockContentInterface|null $block_content
   *   The block_content entity resolved from the route parameter. The active
   *   language is read separately from LanguageManager (TYPE_CONTENT) because
   *   entity upcast does not guarantee loading in the current content language.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?BlockContentInterface $block_content = NULL): array {
    if ($block_content === NULL) {
      $form['error'] = ['#markup' => $this->t('Block not found.')];
      return $form;
    }

    // Use the active content language from Drupal's language negotiation rather
    // than the entity's own language property. The entity upcast in the router
    // does not guarantee the entity is loaded in the request's content language
    // (it may always load the default translation). getCurrentLanguage with
    // TYPE_CONTENT correctly reflects the URL prefix (/es/, /ca/, etc.).
    $langcode = $this->languageManager
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    $items = $this->exporter->collectItems($block_content, $langcode);

    $form_state->set('block_id', (int) $block_content->id());
    $form_state->set('valid_ids', array_column($items, 'id'));
    $form_state->set('langcode', $langcode);

    $form['block_id'] = [
      '#type'  => 'hidden',
      '#value' => $block_content->id(),
    ];

    $form['mode_tabs'] = ['#type' => 'vertical_tabs'];

    // Fields tab is built first so it becomes the default selected tab.
    $this->buildFieldsTab($form, $items);
    $this->buildJsonTab($form, $block_content, $items, $langcode);

    // Text tab: AI-optimised plain-text format. Returns the number→ID map so
    // form state can resolve numbers back to entity IDs on submit.
    $textIdMap = $this->buildTextTab($form, $items, $langcode);
    $form_state->set('text_id_map', $textIdMap);

    return $form;
  }

  /**
   * Builds the JSON tab with a pre-filled textarea and a validate-and-save button.
   *
   * This tab is intentionally not open by default — Fields tab takes priority.
   *
   * @param array $form
   * @param \Drupal\block_content\BlockContentInterface $block
   * @param array<int, array<string, mixed>> $items
   * @param string $langcode  Active language code.
   */
  private function buildJsonTab(array &$form, BlockContentInterface $block, array $items, string $langcode): void {
    $exportedAt = (new \DateTime('now', new \DateTimeZone('UTC')))->format(\DateTime::ATOM);

    $jsonItems = array_map(static fn($item) => [
      'id'        => $item['id'],
      'field'     => $item['field'],
      'langcode'  => $item['langcode'],
      'original'  => $item['original'],
      'new_value' => '',
    ], $items);

    $payload = [
      'meta' => [
        'block_id'        => (int) $block->id(),
        'block_label'     => $block->label(),
        'block_bundle'    => $block->bundle(),
        'source_langcode' => $langcode,
        'exported_at'     => $exportedAt,
      ],
      'items'    => $jsonItems,
      'warnings' => empty($jsonItems) ? ['No exportable text fields found.'] : [],
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $form['json_mode'] = [
      '#type'  => 'details',
      '#title' => $this->t('JSON'),
      '#group' => 'mode_tabs',
    ];

    $form['json_mode']['instructions'] = [
      '#markup' => '<p>' . $this->t(
        'Copy the JSON, fill in the <code>new_value</code> fields (e.g. with an AI assistant), paste the result back, then click <strong>Validate &amp; Save</strong>.'
      ) . '</p>',
    ];

    $form['json_mode']['json_content'] = [
      '#type'          => 'textarea',
      '#title'         => $this->t('JSON'),
      '#default_value' => $json,
      '#rows'          => 30,
      '#attributes'    => [
        'style'      => 'font-family: monospace; font-size: 12px;',
        'spellcheck' => 'false',
      ],
    ];

    $form['json_mode']['submit_json'] = [
      '#type'        => 'submit',
      '#name'        => 'submit_json',
      '#value'       => $this->t('Validate & Save'),
      '#button_type' => 'primary',
    ];
  }

  /**
   * Builds the Text tab: an AI-optimised plain-text format for fast translation.
   *
   * Each item is separated by a ---N--- marker on its own line. The numbers map
   * internally to item IDs — neither the user nor the AI ever see the IDs.
   * Multi-line values and HTML are supported naturally because the delimiter is
   * unambiguous and the AI is instructed to leave it untouched.
   *
   * Includes the AI prompt ready to copy so teammates know exactly what to send.
   *
   * @param array $form
   * @param array<int, array<string, mixed>> $items
   * @param string $langcode
   *
   * @return array<int, string>  Sequential number → item ID mapping, stored in
   *                             form state for use during submit.
   */
  private function buildTextTab(array &$form, array $items, string $langcode): array {
    $form['text_mode'] = [
      '#type'  => 'details',
      '#title' => $this->t('Text'),
      '#group' => 'mode_tabs',
    ];

    if (empty($items)) {
      $form['text_mode']['empty'] = [
        '#markup' => '<p>' . $this->t('No exportable text fields found.') . '</p>',
      ];
      return [];
    }

    // Build the plain-text content and the internal number→ID map.
    $idMap   = [];
    $lines   = [];
    $counter = 1;

    foreach ($items as $item) {
      $idMap[$counter] = $item['id'];
      $lines[]         = "---{$counter}---";
      $lines[]         = $item['original'];
      $counter++;
    }

    $textContent = implode("\n", $lines);

    $aiPrompt = 'Translate each block to [TARGET LANGUAGE]. '
      . 'Keep the ---N--- markers exactly as they are, one per line, with no extra spaces or characters. '
      . 'If a block contains HTML, preserve all tags and attributes — only translate the visible text inside them. '
      . 'For fields that look like HTML attributes (e.g. aria-description="Some text"), only translate the text value inside the quotes; do not change attribute names. Do not translate technical boolean values such as "true" or "false". '
      . 'Return the response inside a markdown code block (wrapped in triple backticks), nothing else.';

    $form['text_mode']['instructions'] = [
      '#markup' => '<p>'
        . $this->t('Copy the text below and send it to your AI assistant. Use the prompt provided, replacing <code>[TARGET LANGUAGE]</code> with the language you want. Paste the AI response back and click <strong>Save Text</strong>.')
        . '</p>'
        . '<details style="margin-bottom:1rem"><summary><strong>' . $this->t('AI prompt (copy this)') . '</strong></summary>'
        . '<pre style="white-space:pre-wrap;background:#f5f5f5;padding:0.75rem;border-radius:4px">' . htmlspecialchars($aiPrompt) . '</pre>'
        . '</details>',
    ];

    $form['text_mode']['text_content'] = [
      '#type'          => 'textarea',
      '#title'         => $this->t('Content'),
      '#default_value' => $textContent,
      '#rows'          => 25,
      '#attributes'    => [
        'style'      => 'font-family: monospace; font-size: 13px; line-height: 1.6;',
        'spellcheck' => 'false',
      ],
    ];

    $form['text_mode']['submit_text'] = [
      '#type'        => 'submit',
      '#name'        => 'submit_text',
      '#value'       => $this->t('Save Text'),
      '#button_type' => 'primary',
    ];

    return $idMap;
  }

  /**
   * Builds the Fields tab with one input per text field, grouped by paragraph.
   *
   * This is the default-open tab. Formatted text fields (text_long,
   * text_with_summary) render as CKEditor rich-text editors via the
   * text_format element type, giving editors access to their configured styles,
   * links, and image uploads. Plain string fields render as simple textfields.
   *
   * Fields that share a paragraph appear together inside a collapsible details
   * element so related content (e.g. a text field and its custom_attributes)
   * has visible context.
   *
   * @param array $form
   * @param array<int, array<string, mixed>> $items
   */
  private function buildFieldsTab(array &$form, array $items): void {
    $form['fields_mode'] = [
      '#type'  => 'details',
      '#title' => $this->t('Fields'),
      '#group' => 'mode_tabs',
      '#open'  => TRUE,
    ];

    if (empty($items)) {
      $form['fields_mode']['empty'] = [
        '#markup' => '<p>' . $this->t('No exportable text fields found.') . '</p>',
      ];
      return;
    }

    $form['fields_mode']['field_items'] = ['#tree' => TRUE];

    $groups = [];
    foreach ($items as $item) {
      $groups[$item['paragraph_entity_id']][] = $item;
    }

    $globalIndex = 0;
    foreach ($groups as $paragraphId => $groupItems) {
      $bundle   = $groupItems[0]['bundle'];
      $groupKey = 'group_' . $paragraphId;
      $title    = sprintf('%s (ID %s)', ucfirst(str_replace('_', ' ', $bundle)), $paragraphId);

      $form['fields_mode']['field_items'][$groupKey] = [
        '#type'       => 'details',
        '#title'      => $title,
        '#open'       => TRUE,
        '#attributes' => ['style' => 'margin-bottom: 1rem;'],
      ];

      foreach ($groupItems as $item) {
        $itemKey     = 'item_' . $globalIndex++;
        $isFormatted = in_array($item['field_type'], ['text', 'text_long', 'text_with_summary'], TRUE);
        $isLongPlain = $item['field_type'] === 'string_long';
        $isLinkUri   = $item['field_type'] === 'link' && str_ends_with($item['field'], '.uri');

        $form['fields_mode']['field_items'][$groupKey][$itemKey]['_id'] = [
          '#type'  => 'hidden',
          '#value' => $item['id'],
        ];

        if ($isLinkUri) {
          // Link URI fields use the native entity autocomplete widget when the
          // stored value is an internal entity reference (entity:TYPE/ID).
          // This lets editors search for pages by title, exactly like the
          // native Drupal link field. External URLs fall back to a plain input.
          $uri         = $item['original'];
          $entityObj   = NULL;
          $targetType  = NULL;

          if (preg_match('/^entity:(\w+)\/(\d+)$/', $uri, $m)) {
            $targetType = $m[1];
            try {
              $entityObj = $this->entityTypeManager->getStorage($targetType)->load((int) $m[2]);
            }
            catch (\Exception) {}
          }

          if ($entityObj !== NULL) {
            $form['fields_mode']['field_items'][$groupKey][$itemKey]['_entity_type'] = [
              '#type'  => 'hidden',
              '#value' => $targetType,
            ];
            $form['fields_mode']['field_items'][$groupKey][$itemKey]['value'] = [
              '#type'          => 'entity_autocomplete',
              '#title'         => $item['field_label'],
              '#target_type'   => $targetType,
              '#default_value' => $entityObj,
            ];
          }
          else {
            $form['fields_mode']['field_items'][$groupKey][$itemKey]['value'] = [
              '#type'          => 'textfield',
              '#title'         => $item['field_label'],
              '#default_value' => $uri,
              '#description'   => $this->t('Internal: <code>entity:node/123</code> or <code>/path</code>. External: <code>https://example.com</code>'),
            ];
          }
        }
        elseif ($isFormatted) {
          // Use the full CKEditor widget so editors get their configured styles,
          // heading levels, links, and image upload (if enabled on the format).
          $form['fields_mode']['field_items'][$groupKey][$itemKey]['value'] = [
            '#type'          => 'text_format',
            '#title'         => $item['field_label'],
            '#default_value' => $item['original'],
            '#format'        => $item['format'],
            '#rows'          => 10,
          ];
        }
        else {
          $form['fields_mode']['field_items'][$groupKey][$itemKey]['value'] = [
            '#type'          => $isLongPlain ? 'textarea' : 'textfield',
            '#title'         => $item['field_label'],
            '#default_value' => $item['original'],
            '#rows'          => $isLongPlain ? 4 : NULL,
          ];
        }
      }
    }

    $form['fields_mode']['submit_fields'] = [
      '#type'        => 'submit',
      '#name'        => 'submit_fields',
      '#value'       => $this->t('Save Fields'),
      '#button_type' => 'primary',
    ];
  }

  // ---------------------------------------------------------------------------
  // Validate
  // ---------------------------------------------------------------------------

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $langcode = $form_state->get('langcode');

    // Warn before saving if the active language differs from the block's default
    // language and any field is not configured as translatable. This prevents
    // silent overwrites across all language versions.
    $defaultLangcode = $this->entityTypeManager
      ->getStorage('block_content')
      ->load($form_state->get('block_id'))
      ?->getUntranslated()
      ?->language()
      ?->getId();

    if ($langcode !== $defaultLangcode) {
      $this->warnNonTranslatableFields($form_state, $langcode);
    }

    if (($form_state->getTriggeringElement()['#name'] ?? '') === 'submit_json') {
      $this->validateJsonMode($form, $form_state);
    }
  }

  /**
   * Validates the JSON textarea before saving.
   *
   * Checks: valid JSON syntax, presence of "items" array, block_id match, all
   * item IDs are in the whitelist generated at build time, new_value is a string.
   */
  private function validateJsonMode(array &$form, FormStateInterface $form_state): void {
    $jsonString = trim($form_state->getValue('json_content') ?? '');
    $data       = json_decode($jsonString, TRUE);

    if (json_last_error() !== JSON_ERROR_NONE) {
      $form_state->setErrorByName('json_content', $this->t('Invalid JSON: @error', [
        '@error' => json_last_error_msg(),
      ]));
      return;
    }

    if (!isset($data['items']) || !is_array($data['items'])) {
      $form_state->setErrorByName('json_content', $this->t('The JSON must contain an "items" array.'));
      return;
    }

    if (!isset($data['meta']['block_id']) || (int) $data['meta']['block_id'] !== $form_state->get('block_id')) {
      $form_state->setErrorByName('json_content', $this->t('This JSON belongs to a different block (block_id mismatch).'));
      return;
    }

    $validIds = $form_state->get('valid_ids');

    foreach ($data['items'] as $index => $item) {
      if (empty($item['id'])) {
        $form_state->setErrorByName('json_content', $this->t('Item #@n is missing the "id" field.', ['@n' => $index + 1]));
        return;
      }

      if (!in_array($item['id'], $validIds, TRUE)) {
        $form_state->setErrorByName('json_content', $this->t('Unknown id "@id". Only IDs from this block\'s export are accepted.', [
          '@id' => $item['id'],
        ]));
        return;
      }

      if (!isset($item['new_value']) || !is_string($item['new_value'])) {
        $form_state->setErrorByName('json_content', $this->t('Item "@id" has an invalid new_value (must be a string).', [
          '@id' => $item['id'],
        ]));
        return;
      }
    }

    $form_state->set('parsed_json_items', $data['items']);
  }

  /**
   * Adds a warning message if any exportable field is not marked as translatable.
   *
   * When a paragraph field does not have translatable storage, writing to a
   * specific language version of that field will silently overwrite all language
   * versions. This check detects that situation before the save happens so the
   * editor can abort if needed.
   *
   * To resolve: go to /admin/config/regional/content-language, enable
   * translation for paragraph entity types, and mark each text field
   * (field_plain_text, field_formatted_text, etc.) as "Translatable".
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   * @param string $langcode  The active language code being written to.
   */
  private function warnNonTranslatableFields(FormStateInterface $form_state, string $langcode): void {
    $nonTranslatable = [];

    foreach ($form_state->get('valid_ids') as $id) {
      $parts = explode(':', $id, 5);
      if (count($parts) !== 5) {
        continue;
      }

      [$entityType, $entityId, , $fieldName] = $parts;

      try {
        $entity = $this->entityTypeManager->getStorage($entityType)->load((int) $entityId);

        if ($entity && $entity->hasField($fieldName) && !$entity->get($fieldName)->getFieldDefinition()->isTranslatable()) {
          $nonTranslatable[$fieldName] = $fieldName;
        }
      }
      catch (\Exception) {
        // Skip fields that cannot be loaded.
      }
    }

    if (!empty($nonTranslatable)) {
      $this->messenger()->addWarning($this->t(
        'The following fields are <strong>not configured as translatable</strong>: %fields. Writing to these fields will overwrite <em>all</em> language versions, not just @lang. Fix this at <a href="/admin/config/regional/content-language">/admin/config/regional/content-language</a>.',
        [
          '%fields' => implode(', ', $nonTranslatable),
          '@lang'   => $langcode,
        ]
      ));
    }
  }

  // ---------------------------------------------------------------------------
  // Submit
  // ---------------------------------------------------------------------------

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $buttonName = $form_state->getTriggeringElement()['#name'] ?? '';
    $langcode   = $form_state->get('langcode');

    match ($buttonName) {
      'submit_json'   => $this->saveFromJson($form_state, $langcode),
      'submit_fields' => $this->saveFromFields($form_state, $langcode),
      'submit_text'   => $this->saveFromText($form_state, $langcode),
      default         => NULL,
    };

    // Touch the parent block_content so its 'changed' timestamp is updated.
    // Paragraph entities are saved directly and do not propagate the change
    // upwards, so without this the block would never appear as recently modified.
    $blockId = $form_state->get('block_id');
    if ($blockId) {
      $block = $this->entityTypeManager->getStorage('block_content')->load($blockId);
      if ($block !== NULL) {
        // The 'changed' field is translatable — each translation has its own
        // timestamp. Load the correct translation so the right one is updated.
        if ($block instanceof TranslatableInterface && $block->hasTranslation($langcode)) {
          $block = $block->getTranslation($langcode);
        }
        if (method_exists($block, 'setNewRevision')) {
          $block->setNewRevision(FALSE);
        }
        if ($block->hasField('changed')) {
          $block->set('changed', \Drupal::time()->getRequestTime());
        }
        $block->save();
        \Drupal::logger('layout_builder_import_export')->info(
          'Quick Edit: touched block_content @id (@lang), changed set to @ts.',
          ['@id' => $blockId, '@lang' => $langcode, '@ts' => \Drupal::time()->getRequestTime()]
        );
      }
    }
  }

  /**
   * Extracts id+value pairs from the validated JSON and persists them.
   */
  private function saveFromJson(FormStateInterface $form_state, string $langcode): void {
    $items = $form_state->get('parsed_json_items');

    // JSON items carry no format — persistItems falls back to the field's
    // current format, preserving whichever text format the editor had set.
    $this->persistItems(
      array_map(static fn($item) => ['id' => $item['id'], 'value' => $item['new_value'], 'format' => NULL], $items),
      $langcode
    );
  }

  /**
   * Extracts id+value pairs from the Fields tab form tree and persists them.
   *
   * The field_items tree is nested as:
   *   field_items[group_NNN][item_N][_id]    hidden field with the composite ID
   *   field_items[group_NNN][item_N][value]  user-editable input
   */
  private function saveFromFields(FormStateInterface $form_state, string $langcode): void {
    $fieldItems = $form_state->getValue('field_items') ?? [];
    $pairs      = [];

    foreach ($fieldItems as $group) {
      if (!is_array($group)) {
        continue;
      }

      foreach ($group as $entry) {
        if (!is_array($entry) || !isset($entry['_id'])) {
          continue;
        }

        $id       = $entry['_id'];
        $rawValue = $entry['value'] ?? '';

        if ($id === '') {
          continue;
        }

        // entity_autocomplete returns "Node Title (123)" or just "123".
        // Convert back to the entity: URI format expected by the link field.
        $entityType = $entry['_entity_type'] ?? NULL;
        if ($entityType !== NULL && !is_array($rawValue)) {
          $entityId = EntityAutocomplete::extractEntityIdFromAutocompleteInput((string) $rawValue)
            ?? (is_numeric($rawValue) ? (int) $rawValue : NULL);

          if ($entityId !== NULL) {
            $rawValue = 'entity:' . $entityType . '/' . $entityId;
          }
        }

        // text_format elements return ['value' => '...', 'format' => '...'].
        // Plain textfield/textarea elements return a string.
        if (is_array($rawValue)) {
          $pairs[] = [
            'id'     => $id,
            'value'  => $rawValue['value'] ?? '',
            'format' => $rawValue['format'] ?? NULL,
          ];
        }
        else {
          $pairs[] = ['id' => $id, 'value' => $rawValue, 'format' => NULL];
        }
      }
    }

    $this->persistItems($pairs, $langcode);
  }

  /**
   * Parses the ---N--- text format and persists each block to its entity field.
   *
   * The format is:
   *   ---1---\n
   *   block content (may be multi-line or contain HTML)\n
   *   ---2---\n
   *   ...
   *
   * Numbers are resolved to item IDs via the text_id_map stored in form state.
   * Blocks whose number is not in the map (e.g. added by the AI by mistake) are
   * silently ignored, so the AI cannot write to arbitrary entities.
   */
  private function saveFromText(FormStateInterface $form_state, string $langcode): void {
    $rawText = $form_state->getValue('text_content') ?? '';
    $idMap   = $form_state->get('text_id_map') ?? [];

    // Strip markdown code block fences if the AI wrapped the response in them.
    // Handles both ```\n...\n``` and ```text\n...\n``` variations.
    $rawText = preg_replace('/^```[a-z]*\s*$/m', '', $rawText);
    $rawText = trim($rawText);
    $pairs   = [];

    // Split on ---N--- markers. Each marker starts at the beginning of a line.
    // PREG_SPLIT_DELIM_CAPTURE keeps the captured group (the number).
    $segments = preg_split('/^---(\d+)---\s*$/m', $rawText, -1, PREG_SPLIT_DELIM_CAPTURE);

    // $segments = [preamble, number, block, number, block, ...]
    // Odd indices are numbers; even indices (from index 2) are content blocks.
    for ($i = 1; $i + 1 < count($segments); $i += 2) {
      $number = (int) $segments[$i];
      $value  = trim($segments[$i + 1]);
      $id     = $idMap[$number] ?? NULL;

      if ($id !== NULL && $value !== '') {
        $pairs[] = ['id' => $id, 'value' => $value, 'format' => NULL];
      }
    }

    $this->persistItems($pairs, $langcode);
  }

  /**
   * Writes a list of id+value pairs to the active language of each entity.
   *
   * ID format: entity_type:entity_id:revision_id:field_name:delta
   *
   * The language is determined by the URL context at form-build time (Drupal's
   * language negotiation). When the active language differs from the entity's
   * default language, the method resolves or creates the correct translation
   * via resolveTranslation() before writing.
   *
   * Entities are saved without creating a new revision (setNewRevision(FALSE))
   * to keep entity_reference_revisions pointers in the parent block_content
   * valid. The existing text format (e.g. full_html) is always preserved.
   *
   * @param array<int, array{id: string, value: string}> $pairs
   * @param string $langcode  BCP 47 language code to write the values into.
   */
  private function persistItems(array $pairs, string $langcode): void {
    $saved  = 0;
    $errors = 0;
    $logger = \Drupal::logger('layout_builder_import_export');

    foreach ($pairs as $pair) {
      if ($pair['value'] === '') {
        continue;
      }

      // Standard format: entity_type:entity_id:revision_id:field_name:delta
      // Link property format: entity_type:entity_id:revision_id:field_name:delta:property
      $parts = explode(':', $pair['id']);
      if (count($parts) < 5) {
        continue;
      }

      [$entityType, $entityId, , $fieldName, $delta] = $parts;
      $linkProperty = $parts[5] ?? NULL; // 'uri', 'title', or NULL for non-link fields

      try {
        $entity = $this->entityTypeManager->getStorage($entityType)->load((int) $entityId);

        if (!$entity instanceof ContentEntityInterface || !$entity->hasField($fieldName)) {
          $logger->error('Quick Edit: could not load or field missing. ID: @id', ['@id' => $pair['id']]);
          $errors++;
          continue;
        }

        // Defence-in-depth: check update access only on block_content entities.
        // Paragraph entities delegate access to their parent block and do not have
        // an independent access controller — checking access on them returns FALSE
        // even for administrators, causing saves to silently fail.
        if ($entityType === 'block_content' && !$entity->access('update', $this->currentUser())) {
          $logger->error('Quick Edit: access denied. ID: @id', ['@id' => $pair['id']]);
          $this->messenger()->addError($this->t('Access denied when trying to update entity @type @id.', [
            '@type' => $entityType,
            '@id'   => (int) $entityId,
          ]));
          $errors++;
          continue;
        }

        $entity    = $this->resolveTranslation($entity, $langcode);
        $fieldList = $entity->get($fieldName);
        $fieldItem = $fieldList->get((int) $delta);

        // When resolveTranslation() creates a brand-new translation via
        // addTranslation(), the field list is empty — the item at delta 0 does
        // not exist yet. Fall back to the untranslated source only to read the
        // current text format so we can preserve it.
        if ($fieldItem === NULL) {
          $sourceItem = $entity->getUntranslated()->get($fieldName)->get((int) $delta);
          if ($sourceItem === NULL) {
            $logger->error('Quick Edit: delta not found on source entity. ID: @id', ['@id' => $pair['id']]);
            $errors++;
            continue;
          }
          $current = $sourceItem->getValue();
        }
        else {
          $current = $fieldItem->getValue();
        }

        if ($linkProperty !== NULL) {
          // Link field: update only the specified property (uri or title),
          // preserving the other so the link does not break.
          $newData = [
            'uri'   => $current['uri'] ?? '',
            'title' => $current['title'] ?? '',
          ];
          if (isset($current['options'])) {
            $newData['options'] = $current['options'];
          }
          $newData[$linkProperty] = $pair['value'];
        }
        else {
          // Resolve text format: prefer the format from the CKEditor widget,
          // fall back to the field's current format, omit for plain string fields.
          $format  = $pair['format'] ?? $current['format'] ?? NULL;
          $newData = $format !== NULL
            ? ['value' => $pair['value'], 'format' => $format]
            : ['value' => $pair['value']];
        }

        // For a freshly-created translation the field list is empty: append a
        // new item instead of updating one that does not exist yet.
        if ($fieldItem !== NULL) {
          $fieldItem->setValue($newData);
        }
        else {
          $fieldList->appendItem($newData);
        }

        if (method_exists($entity, 'setNewRevision')) {
          $entity->setNewRevision(FALSE);
        }

        $entity->save();
        $saved++;
      }
      catch (\Exception $e) {
        $logger->error('Quick Edit: exception on @id — @msg', [
          '@id'  => $pair['id'],
          '@msg' => $e->getMessage(),
        ]);
        $this->messenger()->addError($this->t('Error saving "@id": @msg', [
          '@id'  => $pair['id'],
          '@msg' => $e->getMessage(),
        ]));
        $errors++;
      }
    }

    if ($saved > 0) {
      $this->messenger()->addStatus($this->t('@count field(s) updated successfully.', ['@count' => $saved]));
    }

    if ($errors > 0) {
      $this->messenger()->addWarning($this->t('@count field(s) could not be saved.', ['@count' => $errors]));
    }

    if ($saved === 0 && $errors === 0) {
      $this->messenger()->addStatus($this->t('No changes to save (all values were empty).'));
    }
  }

  /**
   * Returns the entity in the requested language, creating a translation if needed.
   *
   * If the entity is not translatable, it is returned as-is regardless of the
   * requested language. If the translation does not exist yet, addTranslation()
   * creates it — Drupal copies non-translatable base field values from the
   * source and leaves translatable fields empty for the new language.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   * @param string $langcode
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface
   */
  private function resolveTranslation(ContentEntityInterface $entity, string $langcode): ContentEntityInterface {
    if (!$entity instanceof TranslatableInterface) {
      return $entity;
    }

    if ($entity->language()->getId() === $langcode) {
      return $entity;
    }

    if ($entity->hasTranslation($langcode)) {
      return $entity->getTranslation($langcode);
    }

    return $entity->addTranslation($langcode);
  }

}
