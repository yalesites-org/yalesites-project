<?php

/**
 * @file
 * SPIKE (node-shortlinks ruling): an unpublished "Migration: broken links" page.
 *
 * Michael (open-calls board and chat, 2026-10-29): old D7 /node/N links stay
 * broken (no redirects) and every broken link the hub scan finds is listed
 * on an unpublished page on the migrated site itself (not the public 404
 * page), so it shows on a multidev alongside the owner handoff.
 *
 * Run by the POC hub after its scan (poc/hub.py broken_links_pages), as the
 * site, with that site's scan result on stdin:
 *   drush scr <module>/scripts/broken_links_page.php < scan.json
 *   {"broken": [hub_scan entries], "pages": 412, "scanned": "October 29, 2026", "host": "eeb.yale.edu"}
 *
 * The page is remade on every run (the last one is replaced). Prints one
 * JSON line: the page and how many links it lists.
 */

use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

$in = json_decode((string) stream_get_contents(STDIN), TRUE) ?: [];
$broken = (array) ($in['broken'] ?? []);
$etm = \Drupal::entityTypeManager();
$nodes = $etm->getStorage('node');
foreach ($nodes->loadByProperties(['type' => 'page', 'title' => HtmlToLayoutBuilder::BROKEN_LINKS_TITLE]) as $old) {
  $old->delete();
}
$block = $etm->getStorage('block_content')->create([
  'type' => 'text',
  'info' => HtmlToLayoutBuilder::BROKEN_LINKS_TITLE,
  'reusable' => FALSE,
  'field_text' => [
    'value' => HtmlToLayoutBuilder::brokenLinksHtml($broken, (int) ($in['pages'] ?? 0), (string) ($in['scanned'] ?? ''), (string) ($in['host'] ?? '')),
    'format' => 'basic_html',
  ],
]);
$block->save();
$display = $etm->getStorage('entity_view_display')->load('node.page.default');
$default_sections = $display ? (array) $display->getThirdPartySetting('layout_builder', 'sections', []) : [];
$page = $nodes->create([
  'type' => 'page',
  'title' => HtmlToLayoutBuilder::BROKEN_LINKS_TITLE,
  'status' => 0,
  'moderation_state' => 'draft',
  'uid' => 1,
]);
$page->set('layout_builder__layout', array_merge($default_sections, [
  new Section('layout_onecol', ['label' => 'Content Section'], [
    new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
      'id' => 'inline_block:text',
      'label' => HtmlToLayoutBuilder::BROKEN_LINKS_TITLE,
      'provider' => 'layout_builder',
      'label_display' => FALSE,
      'view_mode' => 'full',
      'block_revision_id' => $block->getRevisionId(),
      'context_mapping' => [],
    ]),
  ], ['layout_builder_lock' => ['lock' => []]]),
]));
$page->set('path', ['alias' => HtmlToLayoutBuilder::BROKEN_LINKS_PATH, 'pathauto' => 0]);
$page->save();
print json_encode(['page' => '/node/' . $page->id(), 'path' => HtmlToLayoutBuilder::BROKEN_LINKS_PATH, 'published' => FALSE, 'links' => count($broken)]) . "\n";
