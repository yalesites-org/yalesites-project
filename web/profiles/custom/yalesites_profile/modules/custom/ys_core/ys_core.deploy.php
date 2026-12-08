<?php

/**
 * @file
 * Post update functions for ys_core module.
 */

use Drupal\taxonomy\Entity\Term;

/**
 * Implements hook_deploy_NAME().
 *
 * Sets the default taxonomy of custom_vocab if it is NULL.
 */
function ys_core_deploy_10001() {
  $vocab = \Drupal::configFactory()->getEditable('taxonomy.vocabulary.custom_vocab');
  if ($vocab && $vocab->get('name') === NULL) {
    $vocab->set('name', 'Custom Vocab')->save();

    $content_types = ['event', 'page', 'post', 'profile', 'resource'];

    foreach ($content_types as $content_type) {
      \Drupal::configFactory()->getEditable("field.field.node.{$content_type}.field_custom_vocab")
        ->set('label', 'Custom Vocab')
        ->save();
    }

    \Drupal::cache('discovery')->invalidateAll();
  }
}

/**
 * Implements hook_update().
 *
 * Converts field_style_variation settings to field_focus.
 */
function ys_core_deploy_10002() {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');
  $query = $block_storage->getQuery();
  $query->accessCheck(FALSE)
    ->condition('type', 'content_spotlight');

  $ids = $query->execute();

  foreach ($ids as $id) {
    $block = $block_storage->load($id);
    $latestRevisionId = $block_storage->getLatestRevisionId($id);

    if (!$latestRevisionId) {
      $latestRevision = $block_storage->createRevision($block);
    }
    else {
      $latestRevision = $block_storage->loadRevision($latestRevisionId);
    }

    $field_style_variation = $latestRevision->get('field_style_variation');

    if ($field_style_variation) {
      $latestRevision->set('field_focus', $field_style_variation->value);
      $latestRevision->save();
    }
  }

}

/**
 * Implements hook_update().
 *
 * Transforms the values currently in field_hide_sharing_links
 * to field_show_social_media_sharing for a post node.
 *
 * Remember to later remove the field_hide_sharing_links field.
 */
function ys_core_deploy_10003() {
  $ids = \Drupal::entityQuery('node')
    ->condition('type', 'post')
    ->accessCheck(FALSE)
    ->execute();

  $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadMultiple($ids);

  foreach ($nodes as $node) {
    if (!$node->hasField('field_hide_sharing_links')) {
      continue;
    }

    $node->set(
      'field_show_social_media_sharing',
      $node->get('field_hide_sharing_links')->value == '0' ? '1' : '0'
    );

    $node->save();
  }
}

/**
 * Implements hook_deploy_NAME().
 *
 * Updates the field_custom_vocab label for resources content type
 * to match the current custom_vocab_name setting.
 */
function ys_core_deploy_10004() {
  // Get the current custom vocabulary name from site settings.
  $custom_vocab_name = \Drupal::config('ys_core.site')->get('taxonomy.custom_vocab_name') ?? 'Custom Vocab';

  // Update the field label for the resource content type.
  $field_config = \Drupal::configFactory()->getEditable('field.field.node.resource.field_custom_vocab');

  if (!$field_config->isNew()) {
    $field_config->set('label', $custom_vocab_name)->save();

    // Clear cache so the new label is reflected.
    \Drupal::service('cache.discovery')->invalidateAll();

    \Drupal::messenger()->addStatus(t('Updated field_custom_vocab label for resources to "@label".', ['@label' => $custom_vocab_name]));
  }
}

/**
 * Implements hook_deploy_NAME().
 *
 * Seeds Academic Years vocabulary with year-range terms if they don't exist.
 *
 * Runs after config import so the vocabulary is guaranteed to be present.
 * The update hook (ys_core_update_10010) fires before config import in
 * drush deploy and skips on fresh multidevs where the vocab doesn't exist yet.
 */
function ys_core_deploy_10005() {
  $term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
  $vocabulary_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_vocabulary');

  if (!$vocabulary_storage->load('academic_years')) {
    return t('Academic Years vocabulary does not exist; skipping.');
  }

  $existing_terms = $term_storage->loadByProperties(['vid' => 'academic_years']);
  $existing_names = array_map(fn($term) => $term->getName(), $existing_terms);

  $weight = 0;
  $created = 0;
  for ($start_year = 2026; $start_year >= 2000; $start_year--) {
    $term_name = $start_year . '-' . ($start_year + 1);
    if (!in_array($term_name, $existing_names)) {
      Term::create([
        'vid' => 'academic_years',
        'name' => $term_name,
        'weight' => $weight,
      ])->save();
      $created++;
    }
    $weight++;
  }

  if ($created === 0) {
    return t('All Academic Years terms already exist; nothing to create.');
  }

  return t('Populated Academic Years vocabulary with @count terms.', ['@count' => $created]);
}

/**
 * Implements hook_deploy_NAME().
 *
 * Seeds DCN Types vocabulary with default identifier type terms if they don't
 * exist.
 *
 * Runs after config import so the vocabulary is guaranteed to be present.
 * The update hook (ys_core_update_10012) fires before config import in
 * drush deploy and skips on fresh multidevs where the vocab doesn't exist yet.
 */
function ys_core_deploy_10006() {
  $term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');

  if (!\Drupal::entityTypeManager()->getStorage('taxonomy_vocabulary')->load('dcn_types')) {
    return t('DCN Types vocabulary does not exist; skipping.');
  }

  $existing_names = array_map(
    fn($term) => $term->getName(),
    $term_storage->loadByProperties(['vid' => 'dcn_types'])
  );

  $default_terms = ['DOI', 'ISBN', 'ISSN', 'Report Number'];
  $created = 0;

  foreach ($default_terms as $weight => $term_name) {
    if (!in_array($term_name, $existing_names)) {
      Term::create([
        'vid' => 'dcn_types',
        'name' => $term_name,
        'weight' => $weight,
      ])->save();
      $created++;
    }
  }

  if ($created === 0) {
    return t('All DCN Types terms already exist; nothing to create.');
  }

  return t('Populated DCN Types vocabulary with @count terms.', ['@count' => $created]);
}

/**
 * Implements hook_deploy_NAME().
 *
 * Backfills field_icon on In-Line Message blocks that predate the field.
 *
 * Before issue #697 the component hardcoded its icon, so every In-Line Message
 * rendered 'circle-info' (the 'circle-exclamation' branch keyed off
 * inline_message__type, which atomic never passes, so it only ever fired for
 * the bare component in Storybook). Now that the icon is an editor-chosen
 * field, an empty value renders no icon at all — so without this backfill every
 * block created before the field existed would silently lose its icon.
 *
 * Drupal applies a field's default value only when an entity is created, never
 * retroactively, hence the explicit pass over existing blocks.
 *
 * Runs after config import so field_icon is guaranteed to exist; an update hook
 * would fire before the field config lands and quietly match nothing.
 *
 * Every empty value at this point predates the field — the field ships in this
 * same deploy, so no editor has yet had the chance to choose "- None -" — which
 * is why an empty value can safely be treated as "never set" rather than as a
 * deliberate text-only choice.
 *
 * Every revision is visited, not just the latest. Layout Builder renders the
 * revision a node revision pins (InlineBlock::getEntity() calls
 * loadRevision($configuration['block_revision_id'])), and
 * layout_builder__layout is itself revisionable — so a page with an unsaved
 * draft pins one block revision on the draft and an older one on the published
 * revision. Backfilling only the latest would write to the draft's revision and
 * leave the live page iconless; reverting a node would resurrect an untouched
 * revision for the same reason.
 *
 * Batched via the Sandbox API rather than ys_core_set_block_field_defaults():
 * that helper walks every block of a bundle in one pass, which is exactly what
 * timed out on sites with thousands of blocks and why ys_core_update_10006 and
 * 10007 were converted to sandboxes (commit a6fad6354). In-Line Message is a
 * Layout Builder inline block, so its count scales with pages.
 */
function ys_core_deploy_10007(&$sandbox) {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');

  if (!isset($sandbox['processed'])) {
    $field_definitions = \Drupal::service('entity_field.manager')
      ->getFieldDefinitions('block_content', 'inline_message');
    if (!isset($field_definitions['field_icon'])) {
      $sandbox['#finished'] = 1;
      return t('In-Line Message has no icon field; skipping.');
    }

    $sandbox['processed'] = 0;
    $sandbox['backfilled'] = 0;
    $sandbox['total'] = $block_storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('type', 'inline_message')
      ->count()
      ->execute();

    if ($sandbox['total'] == 0) {
      $sandbox['#finished'] = 1;
      return t('No In-Line Message blocks found.');
    }
  }

  // Paged over every revision rather than filtered to the empty ones: this
  // pass fills those values in, so a filtered result set would shrink
  // underneath the offset and skip revisions. Sorting on revision_id keeps the
  // window stable, since neither it nor the bundle is touched here.
  // An allRevisions() query returns revision_id => entity_id.
  $result = $block_storage->getQuery()
    ->accessCheck(FALSE)
    ->allRevisions()
    ->condition('type', 'inline_message')
    ->sort('revision_id')
    ->range($sandbox['processed'], 50)
    ->execute();

  foreach (array_keys($result) as $revision_id) {
    $sandbox['processed']++;

    $block = $block_storage->loadRevision($revision_id);
    if (!$block || !$block->get('field_icon')->isEmpty()) {
      continue;
    }

    // The historical value the component hardcoded — deliberately a constant
    // rather than a read of the field's current default, so a later change to
    // that default cannot retroactively rewrite what these blocks used to show.
    $block->set('field_icon', 'circle-info');
    // Saving a loaded revision updates that revision in place rather than
    // creating a new one, so the id a layout pins to stays valid.
    $block->save();
    $sandbox['backfilled']++;
  }

  // An empty page means the count shrank under us; stop rather than spin.
  $sandbox['#finished'] = (empty($result) || $sandbox['processed'] >= $sandbox['total'])
    ? 1
    : $sandbox['processed'] / $sandbox['total'];

  if ($sandbox['#finished'] < 1) {
    return NULL;
  }

  if ($sandbox['backfilled'] === 0) {
    return t('No In-Line Message blocks needed an icon backfill.');
  }

  return t('Backfilled the default icon on @count In-Line Message block revision(s).', ['@count' => $sandbox['backfilled']]);
}

/**
 * Implements hook_deploy_NAME().
 *
 * Repairs Resource text values whose stored text format the field forbids.
 *
 * field_abstract, field_citation and field_content_description have declared
 * `allowed_formats: [restricted_html]` since the day they were created
 * (YISP-101); the restriction was never narrowed after the fact. Content
 * written by a third-party migration bypassed the platform's own importer
 * (ResourceImportService::textFormat(), which derives the format from
 * allowed_formats) and stored some other format instead.
 *
 * Core's \Drupal\filter\Element\TextFormat::processFormat() intersects the
 * user's usable formats with the field's allowed_formats and then tests the
 * stored format against that intersection, so those values disable the widget
 * outright — "This field has been disabled because you do not have sufficient
 * permissions to edit it." — for every user without 'administer filters'. No
 * YaleSites role holds that permission (it allows creating arbitrary text
 * formats, a stored-XSS vector), so core's intended remedy of "an
 * administrator reassigns the format" is unavailable through the UI and has to
 * happen here.
 *
 * Only the format name changes; the stored markup is untouched, so the repair
 * is reversible. Values authored under a more permissive format may render
 * with less markup afterwards — restricted_html is what these fields were
 * always contracted to render as, so this brings rendering into line with the
 * field's configuration rather than away from it.
 *
 * Every node field instance that restricts allowed_formats is covered, not
 * just the three that were reported: the import that damaged Resources ran
 * against the whole site, so Profiles and Events can carry the same damage,
 * and clearing it in one pass beats waiting for the next report. The list is
 * discovered from config rather than written out here, so a field that gains a
 * restriction later is covered without anyone editing this hook.
 *
 * Discovery is only safe because the repair refuses to lose markup. Some of
 * those fields have a NARROWER contract than what is stored — field_teaser_text
 * is heading_html, which permits neither <a> nor <br> — so repairing a teaser
 * authored with a link would stop the link rendering. TextFormatRepair measures
 * that per value and, unless the loss has been accepted for the field, reports
 * it instead of performing it. $accepted_lossy below is that acceptance, and
 * holds only the three Resource fields the reviewer signed off on.
 *
 * The repair writes the format column directly instead of re-saving nodes.
 * content_moderation's presave handler rewrites publication status whenever a
 * revision's stored status disagrees with its moderation state, and that
 * branch is NOT inside its isSyncing() guard, so re-saving every Resource
 * revision could silently unpublish live pages wherever an import left that
 * divergence behind. A column write cannot create revisions, change the
 * default revision, alter moderation state, or bump 'changed'.
 *
 * @see \Drupal\content_moderation\Entity\Handler\ModerationHandler::onPresave()
 * @see yalesites-org/YaleSites-Internal#1646
 */
function ys_core_deploy_10008() {
  /** @var \Drupal\ys_core\TextFormatRepair $repair */
  $repair = \Drupal::service('ys_core.text_format_repair');

  // Fields where losing markup to the repair has been accepted. These are the
  // reported ones: their contract has always been restricted_html, so anything
  // richer was never going to render, and unlocking the widget is worth more
  // than markup that was already dead on output. Every other field defers a
  // lossy repair for a human instead.
  $accepted_lossy = [
    'resource' => ['field_abstract', 'field_citation', 'field_content_description'],
  ];

  $repaired = [];
  $deferred = [];

  foreach ($repair->findRestrictedFields('node') as $bundle => $field_names) {
    foreach ($field_names as $field_name) {
      $allow_lossy = in_array($field_name, $accepted_lossy[$bundle] ?? [], TRUE);
      $result = $repair->repairFieldStorage('node', $bundle, $field_name, $allow_lossy);

      if ($result->repaired > 0) {
        $repaired[$bundle . '.' . $field_name] = $result->repaired;
      }
      if ($result->deferred !== []) {
        $deferred[$bundle . '.' . $field_name] = $result;
      }
    }
  }

  return ys_core_text_format_repair_message($repaired, $deferred);
}

/**
 * Formats the deploy log message for the text format repair.
 *
 * Split out so the reporting can be read (and tested) on its own, and so
 * ys_core_deploy_10008() stays about the repair rather than about phrasing.
 *
 * @param array $repaired
 *   Row counts keyed by "bundle.field_name".
 * @param \Drupal\ys_core\TextFormatRepairResult[] $deferred
 *   Results carrying deferrals, keyed by "bundle.field_name".
 *
 * @return string
 *   A multi-line summary naming what was touched where.
 *
 * @see yalesites-org/YaleSites-Internal#1646
 */
function ys_core_text_format_repair_message(array $repaired, array $deferred) {
  $lines = [];

  // Counts are of storage rows, not of values: one node contributes a row per
  // revision carrying the bad format, so the totals here are larger than the
  // number of pages an editor would notice.
  if ($repaired === [] && $deferred === []) {
    $lines[] = (string) t('No node values had an out-of-contract text format.');
  }
  elseif ($repaired !== []) {
    $lines[] = (string) t('Repaired the stored text format on @count row(s):', [
      '@count' => array_sum($repaired),
    ]);
    foreach ($repaired as $field => $count) {
      $lines[] = '  ' . (string) t('node.@field: @count row(s)', [
        '@field' => $field,
        '@count' => $count,
      ]);
    }
  }

  if ($deferred !== []) {
    $lines[] = (string) t('Left @count row(s) alone because repairing them would drop markup an author wrote. These stay locked for editors until someone decides whether the narrower format is right. Markup is listed as "element" or "element@attribute":', [
      '@count' => array_sum(array_map(static fn($result) => count($result->deferred), $deferred)),
    ]);
    foreach ($deferred as $field => $result) {
      $lines[] = '  ' . (string) t('node.@field: @count row(s) across @nodes node(s) (@nids), would lose @tags', [
        '@field' => $field,
        '@count' => count($result->deferred),
        '@nodes' => $result->deferredEntityCount(),
        '@nids' => implode(', ', $result->deferredEntityIds()),
        '@tags' => implode(', ', $result->droppedTags()),
      ]);
    }
  }

  return implode("\n", $lines);
}

/**
 * Implements hook_deploy_NAME().
 *
 * Brings stored values into line with the schema added for
 * ys_core.header_settings, ys_core.footer_settings, ys_core.site and
 * ys_core.social_links.
 *
 * Three shapes predate that schema. environment_indicator.show is written as a
 * boolean now, but sites that last saved it through the old SiteSettingsForm
 * hold int 1. custom_favicon and site_name_image are managed_file values, so a
 * list of file IDs, but config/install shipped them as an empty string - a site
 * that has never saved either form still holds that string. A site that HAS
 * saved one can hold the list with its IDs as strings rather than the integers
 * a managed_file element produces, which is the shape the schema's integer
 * sequence members reject; this was found in a real database, not reasoned
 * about (yalesites-org/yalesites-project#1557 review).
 *
 * No repair here changes rendered behaviour: the boolean reader is a truthiness
 * test or an explicit (bool) cast, so int 1 and TRUE already behave the same,
 * and the file ID readers index [0] and hand the result to file storage, which
 * accepts '50' and 50 alike. The point is that active config matches the
 * declared schema, so strict-schema tests can run.
 *
 * This is a deploy hook rather than an update hook because it edits active
 * config, and drush deploy runs config:import after updatedb - an update hook's
 * edits here would be overwritten on every deploy.
 *
 * @see yalesites-org/YaleSites-Internal#1697
 */
function ys_core_deploy_10009() {
  $messages = [];

  // One editable object per config name, each saved at most once, so a site
  // needing both ys_core.site repairs does not write and invalidate it twice.
  $configs = [
    'ys_core.site' => \Drupal::configFactory()->getEditable('ys_core.site'),
    'ys_core.header_settings' => \Drupal::configFactory()->getEditable('ys_core.header_settings'),
  ];
  $changed = [];

  $show = $configs['ys_core.site']->get('environment_indicator.show');
  if ($show !== NULL && !is_bool($show)) {
    $configs['ys_core.site']->set('environment_indicator.show', (bool) $show);
    $changed['ys_core.site'] = TRUE;
    $messages[] = (string) t('Cast ys_core.site environment_indicator.show from @type to boolean.', [
      '@type' => gettype($show),
    ]);
  }

  // Both are managed_file values: a list of integer file IDs, never a scalar.
  $file_lists = [
    'ys_core.site' => 'custom_favicon',
    'ys_core.header_settings' => 'site_name_image',
  ];
  foreach ($file_lists as $name => $key) {
    $value = $configs[$name]->get($key);
    if ($value === NULL) {
      continue;
    }
    // Two shapes need repairing and one normalisation covers both. An unset
    // image is '' in config and [] from the element, so filtering the cast
    // handles the scalar case, and array_values() keeps it a real list for
    // the sequence schema - a scalar left here would have readers index [0]
    // into that string's first character rather than the file ID. A value
    // that is already a list can still hold its IDs as strings, written
    // before this module had any schema to cast them, which the sequence's
    // integer members reject; intval() brings those into line. Comparing the
    // result is what keeps this a no-op on the sites that are already right.
    // @see \Drupal\ys_core\Plugin\PlatformAdminSetting\SiteBrandingPlatformAdminSetting::normalize()
    $normalised = array_values(array_map('intval', array_filter((array) $value)));
    if ($normalised !== $value) {
      $configs[$name]->set($key, $normalised);
      $changed[$name] = TRUE;
      $messages[] = is_array($value)
        ? (string) t('Cast the file IDs in @name @key to integers.', [
          '@name' => $name,
          '@key' => $key,
        ])
        : (string) t('Normalised @name @key from a scalar to a list of file IDs.', [
          '@name' => $name,
          '@key' => $key,
        ]);
    }
  }

  // focus_header_image is typed as a string, but legacy data can hold a list.
  // The save below casts every value to the schema and throws on a list, which
  // would stop the whole deploy, so collapse it to its first item first.
  $focus_image = $configs['ys_core.header_settings']->get('focus_header_image');
  if (is_array($focus_image)) {
    $configs['ys_core.header_settings']->set('focus_header_image', $focus_image === [] ? '' : (string) reset($focus_image));
    $changed['ys_core.header_settings'] = TRUE;
    $messages[] = (string) t('Collapsed ys_core.header_settings focus_header_image from a list to a single value.');
  }

  foreach (array_keys($changed) as $name) {
    $configs[$name]->save();
  }

  if ($messages === []) {
    return (string) t('All ys_core config values already match the new schema.');
  }

  return implode("\n", $messages);
}

/**
 * Implements hook_deploy_NAME().
 *
 * Repairs search index entries an earlier deploy wrote with the page body
 * stripped out.
 *
 * \Drupal\ys_core\Search\UpdateKernelDeferredIndexing stops this from
 * happening again, but it cannot mend what is already stored: Search API
 * recorded those items as successfully indexed, so cron never revisits them
 * and they stay thin until the content is edited. The search results view
 * renders no body excerpt, so a thin entry looks identical to a healthy one
 * and there is no symptom for anyone to chase.
 *
 * Thinness is not detectable from Drupal - the stored value lives in the
 * backend and there is no threshold that separates a stripped page from a
 * genuinely short one - so every item on the affected indexes is marked for
 * reindexing rather than a guessed subset. Index::reindex() only resets the
 * tracker; it does not clear what is already stored, so existing entries stay
 * searchable until cron replaces each one. The catch-up is therefore gradual:
 * cron indexes cron_limit items per index per run - 50 on node_index and
 * secure_index, 20 on ys_beacon - bounded per run by cron_worker_runtime, so a
 * site with thousands of nodes takes dozens of cron runs rather than a few to
 * finish re-rendering.
 *
 * That load is not new. Adding a field to an index changes index config, which
 * config:import turns into exactly this same full reindex through
 * Index::postSave() - 61e778a3a ("add resource field to node and secure
 * indexes") did it - so every site has already absorbed it during an ordinary
 * release.
 *
 * Has to be a deploy hook rather than a post-update hook: it reads each index's
 * field list to decide what to repair, and that only settles after
 * config:import, which runs after updatedb. A post-update hook would read the
 * pre-import config and skip an index that this very release gives a
 * rendered_item field to.
 *
 * @see yalesites-org/YaleSites-Internal#1727
 */
function ys_core_deploy_10010() {
  if (!\Drupal::moduleHandler()->moduleExists('search_api')) {
    return t('Search API is not installed; no index entries to repair.');
  }

  $indexes = ys_core_search_indexes_needing_rerender(
    \Drupal::entityTypeManager()->getStorage('search_api_index')->loadMultiple()
  );

  if ($indexes === []) {
    return t('No enabled search index renders page content; nothing to repair.');
  }

  foreach ($indexes as $index) {
    $index->reindex();
  }

  return t('Marked @indexes for reindexing so cron re-renders every item with a complete theme registry, replacing any entry a past deploy wrote with an empty body. Existing entries stay searchable until each one is replaced.', [
    '@indexes' => implode(', ', array_keys($indexes)),
  ]);
}

/**
 * Returns the indexes whose entries a deploy could have written without a body.
 *
 * Split out so the selection can be read and tested on its own: marking an
 * index that never needed it costs every site a full reindex, so both halves of
 * the guard are worth pinning down.
 *
 * @param \Drupal\search_api\IndexInterface[] $indexes
 *   Search API indexes, keyed by index ID.
 *
 * @return \Drupal\search_api\IndexInterface[]
 *   The subset that is enabled and renders whole pages, keys preserved.
 *
 * @see yalesites-org/YaleSites-Internal#1727
 */
function ys_core_search_indexes_needing_rerender(array $indexes) {
  return array_filter($indexes, static function ($index) {
    // Both halves are site-editable on Search API's index form, so neither is
    // theoretical: config/sync ships ys_beacon as status: true, yet sites
    // without Beacon have it disabled in the database.
    //
    // Disabled is the mild case - reindex() no-ops on it, so selecting one
    // would only make the deploy log claim work it did not do. Read-only is a
    // trap: reindex() does NOT check it, but cron deliberately tracks
    // read-only indexes without indexing them (SearchApiHooks::cron()), so
    // marking one leaves every item queued with nothing that will ever clear
    // it. This matches cron's own filter.
    if (!$index->status() || $index->isReadOnly()) {
      return FALSE;
    }

    foreach ($index->getFields() as $field) {
      // Matched on the property path rather than the field ID, because the ID
      // is editable per site while the property path is what makes Search API
      // render the whole page to extract its text. The NULL datasource is part
      // of the identity, not belt-and-braces: RenderedItem only defines the
      // property when there is no datasource, so a datasource-scoped field
      // that happens to share the path is a different field. Same test as
      // search_api.fields_helper's filterForPropertyPath(), which is what the
      // RenderedItem processor itself uses to find its own fields.
      if ($field->getPropertyPath() === 'rendered_item' && $field->getDatasourceId() === NULL) {
        return TRUE;
      }
    }

    return FALSE;
  });
}

/**
 * Implements hook_deploy_NAME().
 *
 * Moves existing Facts and Figures Content values to the format with lists.
 *
 * Both Content fields on Facts and Figures, the block's own
 * (block_content.facts.field_text) and each fact's
 * (paragraph.facts_item.field_text), now allow only restricted_html_lists so
 * editors can add bulleted and numbered lists. Values saved before that still
 * name restricted_html. Core disables the widget for any value whose stored
 * format the field does not allow, and no YaleSites role can reassign the
 * format through the UI (see \Drupal\ys_core\TextFormatRepair), so without
 * this every existing Facts and Figures block would become uneditable.
 *
 * restricted_html_lists is restricted_html plus <ul>, <ol> and <li>, with the
 * same filters, so a moved restricted_html value renders as it did before.
 * The one exception is a value that already holds list markup, which
 * restricted_html was stripping and which will now show. TextFormatRepair
 * still checks every value: one stored under a richer format, such as
 * basic_html, is moved only if it keeps all its markup, and is otherwise
 * reported and left alone.
 *
 * Like ys_core_deploy_10008(), this writes the format column directly rather
 * than re-saving entities, so it creates no revisions and changes no
 * moderation state.
 *
 * A deploy hook rather than an update hook because the fields allow the new
 * format only after config:import, which drush deploy runs after updatedb.
 *
 * @see yalesites-org/YaleSites-Internal#1801
 */
function ys_core_deploy_10011() {
  /** @var \Drupal\ys_core\TextFormatRepair $repair */
  $repair = \Drupal::service('ys_core.text_format_repair');

  $fields = [
    ['block_content', 'facts', 'field_text'],
    ['paragraph', 'facts_item', 'field_text'],
  ];

  // Counts are of storage rows, so each revision carrying the old format
  // counts once, as in ys_core_text_format_repair_message().
  $lines = [];
  foreach ($fields as [$entity_type_id, $bundle, $field_name]) {
    $result = $repair->repairFieldStorage($entity_type_id, $bundle, $field_name);
    $field = "$entity_type_id.$bundle.$field_name";

    $lines[] = (string) t('@field: moved @count row(s) to @format.', [
      '@field' => $field,
      '@count' => $result->repaired,
      '@format' => implode(', ', $repair->getAllowedFormats($entity_type_id, $bundle, $field_name)),
    ]);

    if ($result->deferred !== []) {
      $lines[] = (string) t('@field: left @count row(s) on @entities entity(s) (@ids) alone because moving them would drop @tags. These stay locked for editors until someone decides whether to accept the loss.', [
        '@field' => $field,
        '@count' => count($result->deferred),
        '@entities' => $result->deferredEntityCount(),
        '@ids' => implode(', ', $result->deferredEntityIds()),
        '@tags' => implode(', ', $result->droppedTags()),
      ]);
    }
  }

  return implode("\n", $lines);
}
