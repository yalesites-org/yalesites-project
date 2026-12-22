<?php

/**
 * @file
 * SPIKE (POC round 2): what a migration run produced, as one JSON line.
 *
 * Per migrated node: the D7 source id, bundle, title, path and the blocks in
 * its layout. Plus the main menu and the settings the runner compares between
 * runs to catch regressions.
 */

$db = \Drupal::database();
$etm = \Drupal::entityTypeManager();
$aliases = \Drupal::service('path_alias.manager');
$out = ['nodes' => [], 'menu' => [], 'settings' => []];

$maps = [
  'pages' => 'nid', 'posts' => 'nid', 'events' => 'nid', 'resources' => 'nid', 'profiles' => 'uid',
  // Loop round 9 (lgbts): a news item that is mainly a report PDF.
  'report_resources' => 'nid',
];
foreach ($maps as $m => $key) {
  $table = "migrate_map_spike_$m";
  if (!$db->schema()->tableExists($table)) {
    continue;
  }
  foreach ($db->query("SELECT sourceid1, destid1 FROM {{$table}} WHERE destid1 IS NOT NULL") as $r) {
    $node = $etm->getStorage('node')->load($r->destid1);
    if (!$node) {
      continue;
    }
    $blocks = [];
    if ($node->hasField('layout_builder__layout')) {
      foreach ($node->get('layout_builder__layout')->getSections() as $section) {
        foreach ($section->getComponents() as $c) {
          $id = $c->getPluginId();
          if (str_starts_with($id, 'inline_block:')) {
            $blocks[] = substr($id, 13);
          }
          elseif (str_starts_with($id, 'block_content:')) {
            // Reusable blocks (round 4: the D7 header image on every page).
            $blocks[] = 'reusable';
          }
        }
      }
    }
    $out['nodes'][] = [
      'migration' => "spike_$m",
      'source' => "$key/{$r->sourceid1}",
      'nid' => (int) $node->id(),
      'bundle' => $node->bundle(),
      'title' => $node->label(),
      'path' => $aliases->getAliasByPath('/node/' . $node->id()),
      'published' => (bool) $node->isPublished(),
      'blocks' => $blocks,
      // Content collection (Book) this page belongs to, by its parent's title.
      'collection' => ($bid = $db->query('SELECT bid FROM {book} WHERE nid = :n', [':n' => $node->id()])->fetchField()) ? $etm->getStorage('node')->load($bid)?->label() : NULL,
      'external' => $node->hasField('field_external_source') ? ($node->get('field_external_source')->uri ?: NULL) : NULL,
    ];
  }
}

$tree = \Drupal::menuTree();
$walk = static function (array $items, int $depth) use (&$walk, &$out): void {
  foreach ($items as $item) {
    if (!$item->link->isEnabled()) {
      continue;
    }
    $out['menu'][] = ['depth' => $depth, 'title' => $item->link->getTitle()];
    $walk($item->subtree, $depth + 1);
  }
};
$items = $tree->transform($tree->load('main', new \Drupal\Core\Menu\MenuTreeParameters()), [['callable' => 'menu.default_tree_manipulators:generateIndexAndSort']]);
$walk($items, 1);

$cf = \Drupal::config(...);
$out['settings'] = [
  'site_name' => $cf('system.site')->get('name'),
  'front' => $cf('system.site')->get('page.front'),
  'global_theme' => $cf('ys_themes.theme_settings')->get('global_theme'),
  'header_variation' => $cf('ys_core.header_settings')->get('header_variation'),
  'nav_position' => $cf('ys_core.header_settings')->get('nav_position'),
  'search' => $cf('ys_core.header_settings')->get('search.enable_search_form'),
  'header_theme' => $cf('ys_themes.theme_settings')->get('header_theme'),
  'header_accent' => $cf('ys_themes.theme_settings')->get('header_accent'),
  'footer_theme' => $cf('ys_themes.theme_settings')->get('footer_theme'),
  'footer_variation' => $cf('ys_core.footer_settings')->get('footer_variation'),
  'footer_links' => count($cf('ys_core.footer_settings')->get('links.links_col_1') ?: []) + count($cf('ys_core.footer_settings')->get('links.links_col_2') ?: []),
  'footer_logos' => count($cf('ys_core.footer_settings')->get('content.logos') ?: []),
  'social' => array_filter($cf('ys_core.social_links')->getRawData() ?: [], static fn($v) => is_string($v) && $v !== ''),
];

print json_encode($out) . "\n";
