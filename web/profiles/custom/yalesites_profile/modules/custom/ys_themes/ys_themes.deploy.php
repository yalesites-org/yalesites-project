<?php

/**
 * @file
 * Drush deploy hooks for ys_themes module.
 */

/**
 * Updates existing accordions with default value for component theme.
 */
function ys_themes_deploy_10301() {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');
  $query = $block_storage->getQuery();
  $query->accessCheck(FALSE)
    ->condition('type', 'accordion');

  $block_ids = $query->execute();

  foreach ($block_ids as $id) {
    $block = $block_storage->load($id);
    /** @var Drupal\Core\Entity\Sql\SqlContentEntityStorage $block_storage */
    $latestRevisionId = $block_storage->getLatestRevisionId($id);

    if (!$latestRevisionId) {
      $latestRevision = $block_storage->createRevision($block);
    }
    else {
      $latestRevision = $block_storage->loadRevision($latestRevisionId);
    }

    /** @var Drupal\block_content\Entity\BlockContent $latestRevision */
    if ($latestRevision->get('field_style_color')->isEmpty()) {
      $latestRevision->set('field_style_color', 'default');
      $latestRevision->save();
    }
  }
}

/**
 * Sets field_style_width to 'site' on existing banner blocks.
 */
function ys_themes_deploy_10302() {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');
  $bundles = ['cta_banner', 'grand_hero', 'image_banner'];

  foreach ($bundles as $bundle) {
    $ids = $block_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $bundle)
      ->execute();

    foreach ($ids as $id) {
      $block = $block_storage->load($id);
      /** @var \Drupal\Core\Entity\Sql\SqlContentEntityStorage $block_storage */
      $latest_revision_id = $block_storage->getLatestRevisionId($id);

      if (!$latest_revision_id) {
        $latest_revision = $block_storage->createRevision($block);
      }
      else {
        $latest_revision = $block_storage->loadRevision($latest_revision_id);
      }

      /** @var \Drupal\block_content\Entity\BlockContent $latest_revision */
      if ($latest_revision->get('field_style_width')->isEmpty()) {
        $latest_revision->set('field_style_width', 'site');
        $latest_revision->save();
      }
    }
  }
}

/**
 * Backfills the wave 1 dials on existing divider, callout, cta_banner blocks.
 *
 * The fields are required, so an existing block with no value cannot be
 * re-saved until an editor picks one. These defaults render the same as NULL.
 */
function ys_themes_deploy_10303(&$sandbox) {
  $updated = _ys_themes_backfill_dials($sandbox, [
    'divider' => ['field_style_thickness', '1'],
    'callout' => ['field_style_variation', 'cta'],
    'cta_banner' => ['field_button_style_consistency', 'filled_outline'],
  ]);

  return t('Set default dial values on @count block(s).', ['@count' => $updated]);
}

/**
 * Sets the new Image Size dial to Large on existing Wrapped Image blocks.
 *
 * The field is required, so an existing block with no value cannot be
 * re-saved until an editor picks one. Large renders the same as NULL, so no
 * block changes how it looks (YaleSites-Internal#1954).
 */
function ys_themes_deploy_10304(&$sandbox) {
  $updated = _ys_themes_backfill_dials($sandbox, [
    'wrapped_image' => ['field_style_width', 'large'],
  ]);

  return t('Set Image Size to Large on @count Wrapped Image block(s).', ['@count' => $updated]);
}

/**
 * Saves a block revision without moving its "Updated" time.
 *
 * ChangedItem::preSave() stamps the request time whenever another field
 * changed, so the stored value is written back to the block tables afterward.
 * A deploy backfill is not an editor edit (YaleSites-Internal#2116).
 *
 * @param \Drupal\block_content\BlockContentInterface $block
 *   A loaded block revision with its new field values set.
 */
function _ys_themes_save_keeping_changed($block): void {
  $changed = [];
  foreach ($block->getTranslationLanguages() as $langcode => $language) {
    $changed[$langcode] = $block->getTranslation($langcode)->getChangedTime();
  }
  $block->save();

  $database = \Drupal::database();
  $tables = ['block_content_field_revision' => ['revision_id', $block->getRevisionId()]];
  if ($block->isDefaultRevision()) {
    $tables['block_content_field_data'] = ['id', $block->id()];
  }
  foreach ($changed as $langcode => $time) {
    foreach ($tables as $table => [$column, $id]) {
      $database->update($table)
        ->fields(['changed' => $time])
        ->condition($column, $id)
        ->condition('langcode', $langcode)
        ->execute();
    }
  }
}

/**
 * Batch-fills an empty dial on the latest revision of existing blocks.
 *
 * @param array $sandbox
 *   The deploy hook sandbox; '#finished' is set on it.
 * @param array $defaults
 *   Bundle => [field name, value] to set where the field is empty.
 *
 * @return int
 *   The number of blocks updated so far.
 */
function _ys_themes_backfill_dials(array &$sandbox, array $defaults): int {
  /** @var \Drupal\Core\Entity\Sql\SqlContentEntityStorage $block_storage */
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');

  if (!isset($sandbox['ids'])) {
    $sandbox['ids'] = array_values($block_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', array_keys($defaults), 'IN')
      ->execute());
    $sandbox['total'] = count($sandbox['ids']);
    $sandbox['updated'] = 0;
  }

  foreach (array_splice($sandbox['ids'], 0, 50) as $id) {
    $latest_revision_id = $block_storage->getLatestRevisionId($id);
    if ($latest_revision_id) {
      $block = $block_storage->loadRevision($latest_revision_id);
    }
    else {
      $existing = $block_storage->load($id);
      $block = $existing ? $block_storage->createRevision($existing) : NULL;
    }

    // A block deleted after the id list was built must not stop the deploy.
    if (!$block) {
      \Drupal::logger('ys_themes')->notice('Skipped block @id: it no longer exists.', ['@id' => $id]);
      continue;
    }

    /** @var \Drupal\block_content\Entity\BlockContent $block */
    [$field, $value] = $defaults[$block->bundle()];
    if ($block->hasField($field) && $block->get($field)->isEmpty()) {
      $block->set($field, $value);
      _ys_themes_save_keeping_changed($block);
      $sandbox['updated']++;
    }
  }

  $sandbox['#finished'] = $sandbox['total']
    ? 1 - count($sandbox['ids']) / $sandbox['total']
    : 1;

  return $sandbox['updated'];
}

/**
 * Sets field_style_video_playback to 'loop' on existing banner blocks.
 *
 * Image Banner and Grand Hero background videos always looped before this
 * field existed. Drupal applies a field's default only when an entity is
 * created, so without this pass the required dial would sit empty on every
 * existing banner and stop editors from saving until they picked a value.
 *
 * Runs after config import so the field is guaranteed to exist; an update hook
 * would fire before the field config lands and quietly match nothing.
 *
 * Every revision is visited, not just the latest: Layout Builder renders the
 * block revision a node revision pins, so a page with an unsaved draft pins
 * one block revision on the draft and an older one on the published revision.
 * Batched via the Sandbox API, as in ys_core_deploy_10007(), because banner
 * counts scale with pages.
 */
function ys_themes_deploy_10305(&$sandbox) {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');
  $bundles = ['grand_hero', 'image_banner'];

  if (!isset($sandbox['processed'])) {
    $sandbox['processed'] = 0;
    $sandbox['backfilled'] = 0;
    $sandbox['total'] = $block_storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('type', $bundles, 'IN')
      ->count()
      ->execute();

    if ($sandbox['total'] == 0) {
      $sandbox['#finished'] = 1;
      return t('No Image Banner or Grand Hero blocks found.');
    }
  }

  // Paged over every revision rather than filtered to the empty ones, so the
  // result set doesn't shrink underneath the offset as values are filled in.
  // An allRevisions() query returns revision_id => entity_id.
  $result = $block_storage->getQuery()
    ->accessCheck(FALSE)
    ->allRevisions()
    ->condition('type', $bundles, 'IN')
    ->sort('revision_id')
    ->range($sandbox['processed'], 50)
    ->execute();

  foreach (array_keys($result) as $revision_id) {
    $sandbox['processed']++;

    $block = $block_storage->loadRevision($revision_id);
    if (!$block || !$block->get('field_style_video_playback')->isEmpty()) {
      continue;
    }

    // The behavior these banners had before the field existed — a constant
    // rather than a read of the dial's current default, so a later change to
    // that default cannot rewrite what existing banners do.
    $block->set('field_style_video_playback', 'loop');
    // Saving a loaded revision updates it in place rather than creating a new
    // one, so the revision id a layout pins to stays valid.
    _ys_themes_save_keeping_changed($block);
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
    return t('No banner blocks needed a video playback backfill.');
  }

  return t('Set video playback to loop on @count banner block revision(s).', ['@count' => $sandbox['backfilled']]);
}

/**
 * Fills the wave 1 and Image Size dials on every revision of existing blocks.
 *
 * The deploy hooks 10303 and 10304 only touched each block's latest revision.
 * After an editor reverts a page, Layout Builder pins an older block revision
 * with these required dials empty, and Update fails with "Image Size field is
 * required" or "Divider Thickness field is required"
 * (YaleSites-Internal#2117). The same defaults are used, so nothing changes
 * how a block renders.
 */
function ys_themes_deploy_10306(&$sandbox) {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');
  $defaults = [
    'divider' => ['field_style_thickness', '1'],
    'callout' => ['field_style_variation', 'cta'],
    'cta_banner' => ['field_button_style_consistency', 'filled_outline'],
    'wrapped_image' => ['field_style_width', 'large'],
  ];

  if (!isset($sandbox['processed'])) {
    $sandbox['processed'] = 0;
    $sandbox['backfilled'] = 0;
    $sandbox['total'] = $block_storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('type', array_keys($defaults), 'IN')
      ->count()
      ->execute();

    if ($sandbox['total'] == 0) {
      $sandbox['#finished'] = 1;
      return t('No blocks found that need dial defaults.');
    }
  }

  // Paged over every revision rather than filtered to the empty ones, so the
  // result set does not shrink underneath the offset as values are filled in.
  // An allRevisions() query returns revision_id => entity_id.
  $result = $block_storage->getQuery()
    ->accessCheck(FALSE)
    ->allRevisions()
    ->condition('type', array_keys($defaults), 'IN')
    ->sort('revision_id')
    ->range($sandbox['processed'], 50)
    ->execute();

  foreach (array_keys($result) as $revision_id) {
    $sandbox['processed']++;

    /** @var \Drupal\block_content\Entity\BlockContent|null $block */
    $block = $block_storage->loadRevision($revision_id);
    if (!$block) {
      continue;
    }
    [$field, $value] = $defaults[$block->bundle()];
    if (!$block->hasField($field) || !$block->get($field)->isEmpty()) {
      continue;
    }
    $changed = $block->getChangedTime();
    $block->set($field, $value);
    // Saving a loaded revision updates it in place, so the revision id a
    // layout pins to stays valid.
    $block->setSyncing(TRUE);
    $block->save();
    // Syncing does not stop ChangedItem::preSave() from stamping the deploy
    // time, so write the original "last updated" value back.
    _ys_themes_restore_block_changed_time($block, $changed);
    $sandbox['backfilled']++;
  }

  $sandbox['#finished'] = (empty($result) || $sandbox['processed'] >= $sandbox['total'])
    ? 1
    : $sandbox['processed'] / $sandbox['total'];

  if ($sandbox['#finished'] < 1) {
    return NULL;
  }

  return t('Set dial defaults on @count block revision(s).', ['@count' => $sandbox['backfilled']]);
}

/**
 * Fills every empty required dial with its default on every block revision.
 *
 * Hooks 10303 to 10306 only covered the dials added by recent releases. Older
 * revisions can also have other required settings empty (Padding Options,
 * Wrapped Image position and style, Text style variation, Callout alignment),
 * so Update still fails with "field is required" after a Revert
 * (YaleSites-Internal#2151).
 *
 * Defaults come from each field's own definition, the same value a new block
 * of that type starts with (the static default, or the component overrides
 * through ys_themes_default_value_function), so no per-type table is kept.
 * Only required option lists are touched: they are the settings that carry a
 * default. Required content such as text or media is left for editors.
 */
function ys_themes_deploy_10307(&$sandbox) {
  $block_storage = \Drupal::entityTypeManager()->getStorage('block_content');

  if (!isset($sandbox['processed'])) {
    $sandbox['processed'] = 0;
    $sandbox['backfilled'] = 0;
    $sandbox['total'] = $block_storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->count()
      ->execute();

    if ($sandbox['total'] == 0) {
      $sandbox['#finished'] = 1;
      return t('No blocks found that need required settings filled.');
    }
  }

  // Paged over every revision rather than filtered to the empty ones, so the
  // result set does not shrink underneath the offset as values are filled in.
  // An allRevisions() query returns revision_id => entity_id.
  $result = $block_storage->getQuery()
    ->accessCheck(FALSE)
    ->allRevisions()
    ->sort('revision_id')
    ->range($sandbox['processed'], 50)
    ->execute();

  foreach (array_keys($result) as $revision_id) {
    $sandbox['processed']++;

    /** @var \Drupal\block_content\Entity\BlockContent|null $block */
    $block = $block_storage->loadRevision($revision_id);
    if (!$block) {
      // A block deleted after the batch started must not stop the deploy.
      \Drupal::logger('ys_themes')->notice('Skipped block revision @id: it no longer exists.', ['@id' => $revision_id]);
      continue;
    }

    $filled = FALSE;
    foreach ($block->getFieldDefinitions() as $name => $definition) {
      if (!$definition->isRequired() || $definition->getType() !== 'list_string' || !$block->get($name)->isEmpty()) {
        continue;
      }
      $block->get($name)->applyDefaultValue();
      // A field with no usable default stays empty and is left alone.
      $filled = $filled || !$block->get($name)->isEmpty();
    }
    if (!$filled) {
      continue;
    }

    $changed = $block->getChangedTime();
    // Saving a loaded revision updates it in place, so the revision id a
    // layout pins to stays valid.
    $block->setSyncing(TRUE);
    $block->save();
    _ys_themes_restore_block_changed_time($block, $changed);
    $sandbox['backfilled']++;
  }

  $sandbox['#finished'] = (empty($result) || $sandbox['processed'] >= $sandbox['total'])
    ? 1
    : $sandbox['processed'] / $sandbox['total'];

  if ($sandbox['#finished'] < 1) {
    return NULL;
  }

  return t('Filled required settings on @count block revision(s).', ['@count' => $sandbox['backfilled']]);
}

/**
 * Sets the new Card size dial to Small on existing Custom Card Collections.
 *
 * The field is required, so an existing block with no value cannot be
 * re-saved until an editor picks one. Small is the 4-up grid these blocks
 * have always rendered, so no block changes how it looks
 * (YaleSites-Internal#1842).
 */
function ys_themes_deploy_10308(&$sandbox) {
  $updated = _ys_themes_backfill_dials($sandbox, [
    'custom_cards' => ['field_style_width', 'small'],
  ]);

  return t('Set Card size to Small on @count Custom Card Collection block(s).', ['@count' => $updated]);
}

/**
 * Sets the new Layout dial to Grid on existing Gallery blocks.
 *
 * The field is required, so an existing Gallery with no value cannot be
 * re-saved until an editor picks one. Grid is how every Gallery has always
 * rendered, so no block changes how it looks (YaleSites-Internal#2258).
 */
function ys_themes_deploy_10309(&$sandbox) {
  $updated = _ys_themes_backfill_dials($sandbox, [
    'gallery' => ['field_style_variation', 'grid'],
  ]);

  return t('Set Layout to Grid on @count Gallery block(s).', ['@count' => $updated]);
}

/**
 * Sets the new Calls to Action Style dial to Links on existing Grand Heroes.
 *
 * The field is required, so an existing Grand Hero with no value cannot be
 * re-saved until an editor picks one. Links is how every Grand Hero has always
 * rendered its calls to action, so no block changes how it looks
 * (YaleSites-Internal#2614).
 */
function ys_themes_deploy_10310(&$sandbox) {
  $updated = _ys_themes_backfill_dials($sandbox, [
    'grand_hero' => ['field_style_cta_type', 'links'],
  ]);

  return t('Set Calls to Action Style to Links on @count Grand Hero block(s).', ['@count' => $updated]);
}

/**
 * Sets the new Button Style dial to Filled, Outline on existing Grand Heroes.
 *
 * The field is required, so an existing Grand Hero with no value cannot be
 * re-saved until an editor picks one. Filled, Outline is the look the first
 * and second button have always had, and it only applies when an editor picks
 * Buttons (YaleSites-Internal#2614).
 */
function ys_themes_deploy_10311(&$sandbox) {
  $updated = _ys_themes_backfill_dials($sandbox, [
    'grand_hero' => ['field_button_style_consistency', 'filled_outline'],
  ]);

  return t('Set Button Style to Filled, Outline on @count Grand Hero block(s).', ['@count' => $updated]);
}

/**
 * Writes a block revision's original "last updated" time back after a save.
 *
 * @param \Drupal\block_content\BlockContentInterface $block
 *   The block revision that was just saved.
 * @param int $changed
 *   The changed time it had before the save.
 */
function _ys_themes_restore_block_changed_time($block, int $changed): void {
  $database = \Drupal::database();
  $database->update('block_content_field_revision')
    ->fields(['changed' => $changed])
    ->condition('revision_id', $block->getRevisionId())
    ->condition('langcode', $block->language()->getId())
    ->execute();
  if ($block->isDefaultRevision()) {
    $database->update('block_content_field_data')
      ->fields(['changed' => $changed])
      ->condition('id', $block->id())
      ->condition('langcode', $block->language()->getId())
      ->execute();
  }
}
