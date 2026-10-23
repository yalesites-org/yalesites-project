<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;

/**
 * SPIKE (POC round 2): what the D7 site shows around a node's body.
 *
 * Board rulings (hebrew.yale.edu, 2026-10-23): pages were missing their
 * sidebar blocks and the homepage was missing its image banner. This reads
 * the D7 block placement and visibility rules, and the homepage slides, from
 * the D7 database so the converter can place them.
 */
final class D7Context {

  /**
   * The D7 regions that hold sidebar blocks in the Yale themes.
   */
  public const SIDEBAR_REGIONS = ['sidebar_first', 'sidebar_second'];

  /**
   * Regions shown above the body, in the Yale themes.
   */
  public const ABOVE_REGIONS = ['preface_first', 'preface_second', 'preface_third', 'highlighted'];

  /**
   * Regions shown below the body, in the Yale themes.
   */
  public const BELOW_REGIONS = ['postscript_first', 'postscript_second', 'postscript_third', 'postscript_fourth'];

  /**
   * The D7 source database.
   */
  public static function db(): Connection {
    return Database::getConnection('default', 'd7_spike');
  }

  /**
   * A D7 variable, unserialized.
   */
  public static function variable(string $name): mixed {
    $v = self::db()->query('SELECT value FROM {variable} WHERE name = :n', [':n' => $name])->fetchField();
    return $v === FALSE ? NULL : @unserialize($v, ['allowed_classes' => FALSE]);
  }

  /**
   * Blocks the public sees on node $nid, in the given regions, in order.
   *
   * Follows D7 block visibility: listed pages (0 = all except, 1 = only),
   * content types, and roles (blocks limited to logged-in roles are skipped).
   * PHP visibility (2) can't be evaluated and is returned with php = TRUE.
   *
   * @return object[]
   *   Rows with module, delta, title, region, php.
   */
  public static function blocksOn(int $nid, string $type, array $regions, bool $is_front): array {
    $db = self::db();
    $theme = (string) self::variable('theme_default');
    $alias = (string) $db->query("SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC", [':s' => "node/$nid"])->fetchField();
    $paths = array_filter(["node/$nid", $alias]);
    $out = [];
    $rows = $db->query('SELECT module, delta, title, region, weight, visibility, pages FROM {block} WHERE theme = :t AND status = 1 AND region IN (:r[]) ORDER BY region, weight',
      [':t' => $theme, ':r[]' => $regions])->fetchAll();
    foreach ($rows as $b) {
      $roles = $db->query('SELECT rid FROM {block_role} WHERE module = :m AND delta = :d', [':m' => $b->module, ':d' => $b->delta])->fetchCol();
      if ($roles && !in_array('1', array_map('strval', $roles), TRUE)) {
        continue;
      }
      if ($db->schema()->tableExists('block_node_type')) {
        $types = $db->query('SELECT type FROM {block_node_type} WHERE module = :m AND delta = :d', [':m' => $b->module, ':d' => $b->delta])->fetchCol();
        if ($types && !in_array($type, $types, TRUE)) {
          continue;
        }
      }
      $b->php = (int) $b->visibility === 2;
      if (!$b->php && trim((string) $b->pages) !== '') {
        $hit = self::matchPath($paths, (string) $b->pages, $is_front);
        if (((int) $b->visibility === 0 && $hit) || ((int) $b->visibility === 1 && !$hit)) {
          continue;
        }
      }
      elseif ((int) $b->visibility === 1 && trim((string) $b->pages) === '') {
        // "Only the listed pages" with none listed: shown nowhere.
        continue;
      }
      $out[] = $b;
    }
    return $out;
  }

  /**
   * D7 drupal_match_path(): one pattern per line, * wildcard, <front>.
   */
  public static function matchPath(array $paths, string $patterns, bool $is_front): bool {
    foreach (preg_split('/\R/', $patterns) as $p) {
      $p = trim($p);
      if ($p === '') {
        continue;
      }
      if ($p === '<front>') {
        if ($is_front) {
          return TRUE;
        }
        continue;
      }
      $re = '#^' . str_replace('\*', '.*', preg_quote($p, '#')) . '$#i';
      foreach ($paths as $path) {
        if (preg_match($re, $path)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Custom blocks shown above and below the body of node $nid.
   *
   * Board ruling (POC round 2, hebrew Welcome): "Online Placement Process" was
   * a custom block in the content region, under the body. Blocks in the
   * content region sit above or below the body by weight (the body is the
   * system "main" block); preface regions are above, postscript below.
   *
   * @return array
   *   ['above' => rows, 'below' => rows, 'other' => rows that aren't custom blocks].
   */
  public static function contentBlocksOn(int $nid, string $type, bool $is_front): array {
    $theme = (string) self::variable('theme_default');
    $main = self::db()->query("SELECT weight FROM {block} WHERE theme = :t AND module = 'system' AND delta = 'main'", [':t' => $theme])->fetchField();
    $out = ['above' => [], 'below' => [], 'other' => []];
    $regions = array_merge(self::ABOVE_REGIONS, ['content'], self::BELOW_REGIONS);
    foreach (self::blocksOn($nid, $type, $regions, $is_front) as $b) {
      if ($b->module === 'system' || $b->module === 'sharethis') {
        continue;
      }
      if ($b->module !== 'block') {
        $out['other'][] = $b;
        continue;
      }
      $above = in_array($b->region, self::ABOVE_REGIONS, TRUE) || ($b->region === 'content' && (int) $b->weight < (int) $main);
      $out[$above ? 'above' : 'below'][] = $b;
    }
    return $out;
  }

  /**
   * A D7 custom block's body and its admin label.
   */
  public static function customBlock(string $bid): ?object {
    return self::db()->query('SELECT info, body FROM {block_custom} WHERE bid = :b', [':b' => $bid])->fetchObject() ?: NULL;
  }

  /**
   * The published homepage slides (rotating_feature), in the D7 view's order.
   *
   * The Yale D7 view sorts by created, oldest first.
   *
   * @return array[]
   *   Each: title, fid, link.
   */
  public static function homepageSlides(): array {
    $db = self::db();
    if (!$db->schema()->tableExists('field_data_field_feature_image')) {
      return [];
    }
    // Only when the slideshow block is actually placed in the live theme.
    $placed = $db->query("SELECT COUNT(*) FROM {block} WHERE theme = :t AND status = 1 AND module = 'views' AND delta LIKE 'rotating_feature%'",
      [':t' => (string) self::variable('theme_default')])->fetchField();
    if (!$placed) {
      return [];
    }
    $link = $db->schema()->tableExists('field_data_field_related_story_url')
      ? 'LEFT JOIN {field_data_field_related_story_url} u ON u.entity_id = n.nid AND u.entity_type = \'node\'' : '';
    $link_col = $link ? 'u.field_related_story_url_url' : 'NULL';
    $cap = $db->schema()->tableExists('field_data_field_caption')
      ? 'LEFT JOIN {field_data_field_caption} c ON c.entity_id = n.nid AND c.entity_type = \'node\'' : '';
    $cap_col = $cap ? 'c.field_caption_value' : 'NULL';
    return $db->query("SELECT n.title, f.field_feature_image_fid AS fid, $link_col AS link, $cap_col AS caption FROM {node} n
      JOIN {field_data_field_feature_image} f ON f.entity_id = n.nid AND f.entity_type = 'node'
      $link $cap WHERE n.type = 'rotating_feature' AND n.status = 1 ORDER BY n.created ASC")->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * The links a D7 sidebar menu shows on node $nid, with its title.
   *
   * Queue ruling (POC round 2): sidebar section menus are rebuilt as links.
   * menu_block shows the children of the page's ancestor at its start level
   * (level 2 by default, so the section's pages); a plain menu block shows the
   * menu's top level. Links use the D7 alias, which the migration keeps.
   *
   * @return array|null
   *   ['title' => string, 'links' => [['title', 'href']]], or NULL if D7 shows
   *   nothing on this page.
   */
  public static function menuLinksOn(int $nid, string $module, string $delta): ?array {
    $db = self::db();
    if ($module === 'menu_block') {
      $parent = (string) (self::variable("menu_block_{$delta}_parent") ?: 'main-menu:0');
      [$menu, $plid] = array_pad(explode(':', $parent), 2, '0');
      $level = (int) (self::variable("menu_block_{$delta}_level") ?? 2) ?: 2;
      $here = $db->query("SELECT * FROM {menu_links} WHERE menu_name = :m AND link_path = :p AND hidden = 0 ORDER BY depth LIMIT 1",
        [':m' => $menu, ':p' => "node/$nid"])->fetchAssoc();
      if ((int) $plid) {
        $root = $db->query('SELECT mlid, link_title FROM {menu_links} WHERE mlid = :id', [':id' => $plid])->fetchAssoc();
      }
      elseif ($here && (int) $here['depth'] >= $level - 1) {
        $root = $db->query('SELECT mlid, link_title FROM {menu_links} WHERE mlid = :id', [':id' => $here['p' . ($level - 1)]])->fetchAssoc();
      }
      else {
        return NULL;
      }
      if (!$root) {
        return NULL;
      }
      $rows = $db->query('SELECT link_title, link_path FROM {menu_links} WHERE plid = :p AND hidden = 0 ORDER BY weight, link_title', [':p' => $root['mlid']])->fetchAll();
      $title = $root['link_title'];
      $root_mlid = (int) $root['mlid'];
    }
    else {
      $rows = $db->query('SELECT link_title, link_path FROM {menu_links} WHERE menu_name = :m AND depth = 1 AND hidden = 0 ORDER BY weight, link_title', [':m' => $delta])->fetchAll();
      $title = '';
    }
    if (!$rows) {
      return NULL;
    }
    $links = [];
    foreach ($rows as $r) {
      $alias = $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => $r->link_path])->fetchField();
      $href = preg_match('#^(https?:|mailto:)#', $r->link_path) ? $r->link_path : '/' . ($alias ?: ($r->link_path === '<front>' ? '' : $r->link_path));
      $links[] = ['title' => $r->link_title, 'href' => $href];
    }
    return ['title' => $title, 'links' => $links, 'root_mlid' => $root_mlid ?? NULL];
  }

  /**
   * Which YaleSites list block a D7 view block stands for, or NULL.
   *
   * Queue ruling (POC round 2): news lists become Post Lists, event lists
   * Event Lists. "Reflections" and blogs migrate as posts.
   */
  public static function listBlockFor(string $view_delta): ?string {
    $name = strtolower(explode('-', $view_delta)[0]);
    return match (TRUE) {
      (bool) preg_match('/news|blog|reflection|article|stor(y|ies)/', $name) => 'post_list',
      (bool) preg_match('/calendar|event/', $name) => 'event_list',
      default => NULL,
    };
  }

  /**
   * YouTube and Vimeo URLs in a node's own fields and the nodes it references.
   *
   * Board (POC round 2, reimaginingchurch): an event's video lived on a
   * referenced D7 "video" node.
   *
   * @return string[]
   *   Unique video URLs, in field order.
   */
  public static function videoUrls(int $nid, int $depth = 1): array {
    $db = self::db();
    $urls = [];
    $refs = [];
    foreach ($db->query("SELECT DISTINCT i.field_name FROM {field_config_instance} i JOIN {node} n ON n.type = i.bundle WHERE n.nid = :n AND i.entity_type = 'node' AND i.deleted = 0", [':n' => $nid])->fetchCol() as $field) {
      $table = "field_data_$field";
      if ($field === 'body' || !$db->schema()->tableExists($table)) {
        continue;
      }
      foreach ($db->query("SELECT * FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n ORDER BY delta", [':n' => $nid])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        foreach ($row as $col => $v) {
          if (!is_string($v)) {
            continue;
          }
          if (preg_match_all('#https?://(?:www\.)?(?:youtube\.com/watch\?v=[\w-]+|youtu\.be/[\w-]+|vimeo\.com/\d+)#i', $v, $m)) {
            array_push($urls, ...$m[0]);
          }
          elseif (preg_match('/_(target_id|nid)$/', $col) && ctype_digit($v)) {
            $refs[] = (int) $v;
          }
        }
      }
    }
    if ($depth > 0) {
      foreach (array_unique($refs) as $ref) {
        if ($ref !== $nid && $db->query('SELECT 1 FROM {node} WHERE nid = :n AND status = 1', [':n' => $ref])->fetchField()) {
          array_push($urls, ...self::videoUrls($ref, $depth - 1));
        }
      }
    }
    return array_values(array_unique($urls));
  }

  /**
   * Whether D7 redirects this node's path elsewhere (a redirect-only page).
   */
  public static function isRedirected(int $nid): bool {
    try {
      $db = self::db();
      if (!$nid || !$db->schema()->tableExists('redirect')) {
        return FALSE;
      }
      $alias = (string) $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$nid"])->fetchField();
      return (bool) $db->query('SELECT 1 FROM {redirect} WHERE status = 1 AND source IN (:s[])', [':s[]' => array_filter(["node/$nid", $alias])])->fetchField();
    }
    catch (\Exception) {
      return FALSE;
    }
  }

  /**
   * The D7 menu tree under a menu link, as node ids with their parent.
   *
   * @return array[]
   *   ['nid' => D7 nid, 'parent' => D7 nid or NULL for the root, 'weight' => int],
   *   root first, then depth by depth. Links that aren't nodes are left out.
   */
  public static function sectionTree(int $root_mlid): array {
    $db = self::db();
    $root = $db->query('SELECT mlid, link_path, depth FROM {menu_links} WHERE mlid = :m', [':m' => $root_mlid])->fetchAssoc();
    if (!$root || !preg_match('#^node/(\d+)$#', $root['link_path'], $m)) {
      return [];
    }
    $out = [['nid' => (int) $m[1], 'parent' => NULL, 'weight' => 0]];
    $nid_of = [$root_mlid => (int) $m[1]];
    $rows = $db->query("SELECT mlid, plid, link_path, weight FROM {menu_links} WHERE p" . (int) $root['depth'] . " = :m AND mlid <> :m AND hidden = 0 ORDER BY depth, weight, link_title", [':m' => $root_mlid])->fetchAll();
    foreach ($rows as $r) {
      if (preg_match('#^node/(\d+)$#', $r->link_path, $mm) && isset($nid_of[$r->plid])) {
        $nid_of[$r->mlid] = (int) $mm[1];
        $out[] = ['nid' => (int) $mm[1], 'parent' => $nid_of[$r->plid], 'weight' => (int) $r->weight];
      }
    }
    return $out;
  }

  /**
   * Block ids the live D7 page actually renders (GET, cached per path).
   *
   * Board (round 3, reimaginingchurch): a "Reflections" list was placed on
   * every page but its filter left it empty, so D7 showed nothing there. Only
   * blocks the public really sees should come over.
   *
   * @return string[]|null
   *   Ids like "block-views-reflections-block-1", or NULL when the page
   *   couldn't be fetched (callers then fall back to the placement rules).
   */
  public static function liveBlockIds(int $nid): ?array {
    static $cache = [];
    $host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
    if ($host === '' || !$nid) {
      return NULL;
    }
    $alias = (string) self::db()->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$nid"])->fetchField();
    $url = "https://$host/" . ($alias ?: "node/$nid");
    if (!array_key_exists($url, $cache)) {
      try {
        $html = (string) \Drupal::httpClient()->get($url, ['timeout' => 30, 'headers' => ['User-Agent' => 'YaleSites D7 migration POC (read-only)']])->getBody();
        preg_match_all('/id="(block-[a-z0-9-]+)"/', $html, $m);
        $cache[$url] = array_values(array_unique($m[1]));
        self::$liveHtml[$nid] = $html;
      }
      catch (\Exception) {
        $cache[$url] = NULL;
      }
    }
    return $cache[$url];
  }

  /**
   * The id D7 gives a block's wrapper: block-<module>-<delta>, hyphenated.
   */
  /**
   * Live page HTML fetched by liveBlockIds(), by D7 nid.
   */
  private static array $liveHtml = [];

  /**
   * What a D7 views block shows on the live page: video URLs and images.
   *
   * Chat board ruling (round 4, reimaginingchurch About): lists of custom D7
   * types bring their items over as plain video and image blocks.
   *
   * @return array
   *   ['videos' => string[], 'images' => [['src', 'alt']]].
   */
  public static function liveBlockMedia(int $nid, string $css_id): array {
    $html = self::$liveHtml[$nid] ?? NULL;
    if (!$html) {
      return ['videos' => [], 'images' => []];
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $el = $doc->getElementById($css_id);
    if (!$el) {
      return ['videos' => [], 'images' => []];
    }
    $chunk = $doc->saveHTML($el);
    preg_match_all('#(?:youtube\.com/(?:embed/|watch\?v=)|youtu\.be/)([\w-]{11})|vimeo\.com/(?:video/)?(\d+)#', $chunk, $m, PREG_SET_ORDER);
    $videos = [];
    foreach ($m as $hit) {
      $videos[] = !empty($hit[1]) ? "https://www.youtube.com/watch?v={$hit[1]}" : "https://vimeo.com/{$hit[2]}";
    }
    $images = [];
    foreach ($el->getElementsByTagName('img') as $img) {
      $src = (string) $img->getAttribute('src');
      if ($src !== '' && !preg_match('#(spacer|icon|logo|\.svg)#i', $src)) {
        $images[] = ['src' => $src, 'alt' => trim((string) $img->getAttribute('alt'))];
      }
    }
    return ['videos' => array_values(array_unique($videos)), 'images' => $images];
  }

  public static function blockCssId(string $module, string $delta): string {
    return 'block-' . strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', "$module-$delta"));
  }

  /**
   * Custom blocks in the header regions that are just one image.
   *
   * Board (round 3, sharecenter): a banner image in the D7 header on every
   * page becomes the homepage hero and a reusable block on other pages.
   */
  public const HEADER_REGIONS = ['header_first', 'header_second', 'header', 'branding', 'banner', 'preface_first'];

  /**
   *
   */
  public static function headerImageBlocks(int $nid, string $type, bool $is_front): array {
    $out = [];
    foreach (self::blocksOn($nid, $type, self::HEADER_REGIONS, $is_front) as $b) {
      if ($b->module !== 'block' || !($custom = self::customBlock((string) $b->delta))) {
        continue;
      }
      $text = trim(html_entity_decode(strip_tags((string) $custom->body)), " \t\n\r\0\x0B\u{00a0}");
      if ($text === '' && preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"[^>]*>/i', (string) $custom->body, $m) === 1) {
        preg_match('/\balt="([^"]*)"/i', $m[0][0], $alt);
        $out[] = ['bid' => (string) $b->delta, 'src' => html_entity_decode($m[1][0]), 'alt' => $alt[1] ?? '', 'info' => (string) $custom->info];
      }
    }
    return $out;
  }

  /**
   * A menu_block that lists the top level of its own menu, as a section.
   *
   * @return array|null
   *   ['title' => string, 'tree' => [['nid', 'parent', 'weight']]] in the same
   *   shape as sectionTree(), or NULL when this isn't that kind of block.
   */
  public static function flatMenuSection(string $delta, string $pages): ?array {
    $parent = (string) (self::variable("menu_block_{$delta}_parent") ?: 'main-menu:0');
    [$menu, $plid] = array_pad(explode(':', $parent), 2, '0');
    $level = (int) (self::variable("menu_block_{$delta}_level") ?? 1);
    if ($menu === 'main-menu' || (int) $plid || $level > 1) {
      return NULL;
    }
    $db = self::db();
    $items = [];
    foreach ($db->query("SELECT link_path, weight FROM {menu_links} WHERE menu_name = :m AND depth = 1 AND hidden = 0 ORDER BY weight, link_title", [':m' => $menu]) as $r) {
      if (preg_match('#^node/(\d+)$#', $r->link_path, $m)) {
        $items[] = ['nid' => (int) $m[1], 'weight' => (int) $r->weight];
      }
    }
    if (!$items) {
      return NULL;
    }
    $in_menu = array_column($items, 'nid');
    $root = NULL;
    foreach (preg_split('/\R/', $pages) as $line) {
      $line = trim($line);
      if ($line === '' || str_contains($line, '*') || $line === '<front>') {
        continue;
      }
      $src = (string) $db->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $line])->fetchField();
      if (preg_match('#^node/(\d+)$#', $src ?: $line, $m) && !in_array((int) $m[1], $in_menu, TRUE)) {
        $root = (int) $m[1];
        break;
      }
    }
    if ($root === NULL) {
      $root = array_shift($items)['nid'];
    }
    $tree = [['nid' => $root, 'parent' => NULL, 'weight' => 0]];
    foreach ($items as $it) {
      $tree[] = ['nid' => $it['nid'], 'parent' => $root, 'weight' => $it['weight']];
    }
    $title = (string) $db->query('SELECT title FROM {node} WHERE nid = :n', [':n' => $root])->fetchField();
    return ['title' => $title, 'tree' => $tree];
  }

}
