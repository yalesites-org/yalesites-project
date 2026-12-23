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
   *
   * Dec 7 (pbe-yale-edu): some sites run a theme whose sidebars are
   * sidebar_left / sidebar_right (adminimal). Their homepage contact box sat
   * in sidebar_right and was never read, so it went missing.
   */
  public const SIDEBAR_REGIONS = ['sidebar_first', 'sidebar_second', 'sidebar_left', 'sidebar_right'];

  /**
   * Regions shown above the body, in the Yale themes.
   */
  public const ABOVE_REGIONS = ['preface_first', 'preface_second', 'preface_third', 'highlighted'];

  /**
   * Regions shown below the body, in the Yale themes.
   */
  public const BELOW_REGIONS = ['postscript_first', 'postscript_second', 'postscript_third', 'postscript_fourth', 'content_after'];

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
   * Whether D7's front page node redirects to node $nid.
   *
   * Cycle 1 (changlab): the live front is then $nid at its own path, so
   * "<front>" visibility rules don't match it.
   */
  public static function frontRedirectsTo(int $nid): bool {
    if (!preg_match('#^node/(\d+)$#', self::frontSystemPath(), $fm) || (int) $fm[1] === $nid) {
      return FALSE;
    }
    $db = self::db();
    if (!$db->schema()->tableExists('redirect')) {
      return FALSE;
    }
    $alias = static fn(string $src): string => (string) $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => $src])->fetchField();
    $from = array_filter([$fm[0], $alias($fm[0])]);
    $to = array_filter(["node/$nid", $alias("node/$nid")]);
    return (bool) $db->query('SELECT 1 FROM {redirect} WHERE status = 1 AND source IN (:f[]) AND TRIM(LEADING \'/\' FROM redirect) IN (:t[])', [':f[]' => $from, ':t[]' => $to])->fetchField();
  }

  /**
   * D7's site_frontpage as a system path (an alias resolved to node/N).
   */
  public static function frontSystemPath(): string {
    $front = trim((string) self::variable('site_frontpage'), '/');
    if ($front !== '' && !preg_match('#^node/\d+$#', $front)) {
      $front = (string) (self::db()->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $front])->fetchField() ?: $front);
    }
    return $front;
  }

  /**
   * Blocks the public sees on node $nid, in the given regions, in order.
   *
   * Follows D7 block visibility: listed pages (0 = all except, 1 = only),
   * content types, and roles (blocks limited to logged-in roles are skipped).
   * PHP visibility (2) can't be evaluated and is returned with php = TRUE.
   * $paths, when given, are the D7 paths of a page that isn't a node (a Views
   * page): $nid is 0 and $type '', so blocks limited to content types skip.
   *
   * @return object[]
   *   Rows with module, delta, title, region, php.
   */
  public static function blocksOn(int $nid, string $type, array $regions, bool $is_front, ?array $paths = NULL): array {
    $db = self::db();
    $theme = (string) self::variable('theme_default');
    if ($paths === NULL) {
      $alias = (string) $db->query("SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC", [':s' => "node/$nid"])->fetchField();
      $paths = array_filter(["node/$nid", $alias]);
      // Cycle 1 (changlab, 2026-12-22): D7's front page is another node that
      // redirects to this one, so the live page sits at its own path and
      // "<front>" never matches it (the contact box D7 hid on <front> shows).
      if ($is_front && $nid && self::frontRedirectsTo($nid)) {
        $is_front = FALSE;
      }
    }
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
   * People blocks of one view stacked in the content region of a Views page.
   *
   * Demo board (Michael, Dec 8, Archaeological Studies /people): D7 showed
   * the Faculty page as one block per department, each a display of the same
   * people view filtered by one people type, under its own heading. Each
   * becomes a profile View filtered by that type's affiliation term.
   *
   * @return array<int, array{heading: string, types: string[]}>
   *   In D7 block order, with any emeritus or retired group moved last.
   */
  public static function peopleGroupBlocks(string $view, string $path): array {
    $db = self::db();
    $theme = (string) self::variable('theme_default');
    $rows = $db->query("SELECT delta, title, pages FROM {block} WHERE module = 'views' AND theme = :t AND status = 1 AND region = 'content' AND visibility = 1 ORDER BY weight",
      [':t' => $theme])->fetchAll();
    $groups = [];
    foreach ($rows as $r) {
      $delta = self::viewDelta((string) $r->delta);
      [$v, $display] = explode('-', $delta, 2) + [1 => ''];
      if ($v !== $view || $display === '' || !self::matchPath([$path], (string) $r->pages, FALSE)) {
        continue;
      }
      $raw = $db->query("SELECT d.display_options FROM {views_display} d JOIN {views_view} vv ON vv.vid = d.vid WHERE vv.name = :v AND d.id = :d",
        [':v' => $view, ':d' => $display])->fetchField();
      $opts = @unserialize((string) $raw, ['allowed_classes' => FALSE]) ?: [];
      $types = [];
      foreach ((array) ($opts['filters'] ?? []) as $f) {
        if (preg_match('/people_type|affiliation|position|role/', (string) ($f['field'] ?? '')) && is_array($f['value'] ?? NULL)) {
          $types = array_merge($types, array_map('strval', array_keys($f['value'])));
        }
      }
      if ($types) {
        $groups[] = ['heading' => self::groupBlockHeading((string) $r->title, (string) ($opts['title'] ?? ''), $types), 'types' => $types];
      }
    }
    return self::emeritusLast($groups);
  }

  /**
   * A simple D7 Panels node's panes as page HTML, in region then pane order.
   *
   * Demo board (Michael, Dec 8, faculty.yale.edu): the homepage was a Panels
   * node, so the converter left an empty homepage. Its panes are read in
   * order: custom text, a custom block's body, and a views block or views
   * pane as an insert token (HtmlToLayoutBuilder::inlineBlockTokens() turns
   * it into the usual list). Pane titles D7 showed are h2 headings.
   *
   * @return array{html: string, skipped: string[]}
   *   skipped: the panes that couldn't be read ("type subtype").
   */
  public static function panelsHtml(int $nid): array {
    $db = self::db();
    if (!$db->schema()->tableExists('panels_node') || !$db->schema()->tableExists('panels_pane')) {
      return ['html' => '', 'skipped' => []];
    }
    $did = (int) $db->query('SELECT did FROM {panels_node} WHERE nid = :n', [':n' => $nid])->fetchField();
    if (!$did) {
      return ['html' => '', 'skipped' => []];
    }
    $theme = (string) self::variable('theme_default');
    $panes = $db->query('SELECT panel, type, subtype, configuration FROM {panels_pane} WHERE did = :d AND shown = 1 ORDER BY position', [':d' => $did])->fetchAll();
    $rows = [];
    foreach ($panes as $p) {
      $rows[] = [
        'panel' => (string) $p->panel,
        'type' => (string) $p->type,
        'subtype' => (string) $p->subtype,
        'conf' => @unserialize((string) $p->configuration, ['allowed_classes' => FALSE]) ?: [],
      ];
    }
    $html = '';
    $skipped = [];
    foreach (self::panelsOrder($rows) as $r) {
      $conf = $r['conf'];
      $override = !empty($conf['override_title']) ? trim((string) ($conf['override_title_text'] ?? '')) : NULL;
      $heading = static fn(string $t): string => $t !== '' && $t !== '<none>' ? '<h2>' . htmlspecialchars(trim(strip_tags(html_entity_decode($t))), ENT_NOQUOTES) . '</h2>' : '';
      if ($r['type'] === 'custom') {
        $body = trim((string) ($conf['body'] ?? ''));
        if ($body !== '') {
          $html .= $heading($override ?? (string) ($conf['title'] ?? '')) . $body;
          continue;
        }
      }
      elseif ($r['type'] === 'block' && preg_match('/^block-(\d+)$/', $r['subtype'], $m) && ($custom = self::customBlock($m[1]))) {
        $title = $override ?? (string) ($db->query("SELECT title FROM {block} WHERE module = 'block' AND delta = :d AND theme = :t", [':d' => $m[1], ':t' => $theme])->fetchField() ?: '');
        // Demo board round 3 (Michael, Dec 8, faculty "Faculty Data"): a pane
        // that is its title over one linked image is a tile: a card with the
        // image, the title as its heading, linking where the image did.
        if (($tile = self::paneTile((string) $custom->body, (string) $title)) !== NULL) {
          $html .= $tile;
          continue;
        }
        $html .= $heading($title) . (string) $custom->body;
        continue;
      }
      elseif (($r['type'] === 'block' && str_starts_with($r['subtype'], 'views-')) || in_array($r['type'], ['views', 'views_panes'], TRUE)) {
        $delta = $r['type'] === 'block' ? substr($r['subtype'], 6)
          : ($r['type'] === 'views_panes' ? $r['subtype'] : $r['subtype'] . '-' . (string) ($conf['display'] ?? 'default'));
        $title = $override;
        if ($title === NULL) {
          try {
            $title = self::viewDisplayTitle($delta);
          }
          catch (\Exception) {
            $title = '';
          }
        }
        [$view, $display] = explode('-', self::viewDelta($delta), 2) + [1 => 'default'];
        $html .= $heading((string) $title) . '<p>[view:' . $view . '=' . $display . ']</p>';
        continue;
      }
      $skipped[] = trim($r['type'] . ' ' . $r['subtype']);
    }
    return ['html' => $html, 'skipped' => $skipped];
  }

  /**
   * A pane's title over a single linked image as card HTML, or NULL.
   *
   * The card markup is the one cardPiece() reads (a data-spike-cards box of
   * one card): the image, then a paragraph with the link, whose words are
   * the pane title.
   */
  public static function paneTile(string $body, string $title): ?string {
    $title = trim(strip_tags(html_entity_decode($title)));
    if ($title === '' || $title === '<none>' || trim($body) === '') {
      return NULL;
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div id="r">' . $body . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $root = $doc->getElementById('r');
    if (!$root || $root->getElementsByTagName('img')->length !== 1 || $root->getElementsByTagName('a')->length !== 1
      || trim(str_replace("\u{a0}", ' ', $root->textContent)) !== '') {
      return NULL;
    }
    $img = $root->getElementsByTagName('img')->item(0);
    $a = $root->getElementsByTagName('a')->item(0);
    $inside = FALSE;
    for ($n = $img->parentNode; $n && $n !== $root; $n = $n->parentNode) {
      $inside = $inside || $n === $a;
    }
    $href = trim((string) $a->getAttribute('href'));
    if (!$inside || $href === '') {
      return NULL;
    }
    // A link by D7 node number goes by the page's address (node numbers
    // change in the migration; aliases come over).
    if (preg_match('#^/?node/(\d+)$#', $href, $nm)) {
      try {
        $alias = (string) self::db()->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/{$nm[1]}"])->fetchField();
        $href = $alias !== '' ? '/' . ltrim($alias, '/') : $href;
      }
      catch (\Exception) {
      }
    }
    return '<div data-spike-cards=""><div><img src="' . htmlspecialchars((string) $img->getAttribute('src'), ENT_QUOTES) . '" alt="' . htmlspecialchars((string) $img->getAttribute('alt'), ENT_QUOTES) . '">'
      . '<p><a href="' . htmlspecialchars($href, ENT_QUOTES) . '">' . htmlspecialchars($title, ENT_NOQUOTES) . '</a></p></div></div>';
  }

  /**
   * Panels panes in reading order: top, then the columns left to right, then
   * bottom; panes keep their position within a region.
   *
   * @param array $rows
   *   Each: panel (region), type, subtype, conf; already in position order.
   */
  public static function panelsOrder(array $rows): array {
    $rank = ['header' => 0, 'top' => 1, 'left' => 2, 'left_above' => 2, 'first' => 2, 'middle' => 3, 'center' => 3, 'second' => 3, 'right' => 4, 'right_above' => 4, 'third' => 4, 'bottom' => 5, 'footer' => 6];
    $i = 0;
    $keyed = array_map(static function ($r) use (&$i, $rank) {
      return [$rank[$r['panel']] ?? 3, $i++, $r];
    }, $rows);
    usort($keyed, static fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    return array_column($keyed, 2);
  }

  /**
   * Custom blocks D7 showed only on one Views page path, in block order.
   *
   * Demo board (Michael, Dec 8, CBB /calendar): the sidebar's "Other
   * Calendars" links were placed on the calendar path only; the page built
   * for that path had only its lists. Blocks shown site-wide or on a whole
   * section (a wildcard) are left to the site's own rules.
   *
   * @return array<int, array{title: string, html: string}>
   */
  public static function pathCustomBlocks(string $path): array {
    $db = self::db();
    $theme = (string) self::variable('theme_default');
    // Round 4 (Michael, Dec 9, Archaeology /people): where D7 drew the block.
    // Above the main content (the page's list) in a region above it, or in
    // the content region at a lower weight than the main block; else below.
    $main = $db->query("SELECT weight FROM {block} WHERE theme = :t AND module = 'system' AND delta = 'main'", [':t' => $theme])->fetchField();
    $rows = $db->query("SELECT delta, title, pages, region, weight FROM {block} WHERE module = 'block' AND theme = :t AND status = 1 AND region <> '-1' AND visibility = 1 ORDER BY weight",
      [':t' => $theme])->fetchAll();
    $out = [];
    foreach ($rows as $r) {
      $patterns = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $r->pages))));
      if (!in_array($path, $patterns, TRUE) || array_filter($patterns, static fn($p) => str_contains($p, '*') || $p === '<front>')) {
        continue;
      }
      $block = self::customBlock((string) $r->delta);
      if (!$block || trim(strip_tags((string) $block->body, '<img>')) === '') {
        continue;
      }
      $out[] = [
        'title' => self::shownBlockTitle((string) $r->title),
        'html' => (string) $block->body,
        'above' => self::blockAboveMain((string) $r->region, (int) $r->weight, $main === FALSE ? NULL : (int) $main),
      ];
    }
    return $out;
  }

  /**
   * The title D7 shows on a custom block: its block title, unless empty or
   * <none>. Never the block's admin description (block_custom.info): D7
   * shows no title for a custom block without one.
   */
  public static function shownBlockTitle(string $title): string {
    $title = trim($title);
    return $title === '<none>' ? '' : $title;
  }

  /**
   * Whether D7 draws a block above the page's main content.
   */
  public static function blockAboveMain(string $region, int $weight, ?int $main_weight): bool {
    if (in_array($region, self::ABOVE_REGIONS, TRUE)) {
      return TRUE;
    }
    return $region === 'content' && $main_weight !== NULL && $weight < $main_weight;
  }

  /**
   * A D7 block's heading: its block title, else its display's, else its type.
   */
  public static function groupBlockHeading(string $block_title, string $display_title, array $types): string {
    foreach ([$block_title, $display_title] as $t) {
      $t = trim(strip_tags(html_entity_decode($t)));
      if ($t !== '' && $t !== '<none>') {
        return $t;
      }
    }
    return implode(', ', $types);
  }

  /**
   * Emeritus and retired groups last, others in their given order.
   */
  public static function emeritusLast(array $groups): array {
    $is = static fn(array $g): bool => (bool) preg_match('/emerit|retired/i', $g['heading'] . ' ' . implode(' ', $g['types']));
    return array_merge(array_values(array_filter($groups, static fn($g) => !$is($g))), array_values(array_filter($groups, $is)));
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
  public static function contentBlocksOn(int $nid, string $type, bool $is_front, bool $live = FALSE): array {
    $theme = (string) self::variable('theme_default');
    $db = self::db();
    $main = $db->query("SELECT weight FROM {block} WHERE theme = :t AND module = 'system' AND delta = 'main'", [':t' => $theme])->fetchField();
    $out = ['above' => [], 'below' => [], 'other' => []];
    $body_regions = array_merge(self::ABOVE_REGIONS, ['content'], self::BELOW_REGIONS);
    // Holdout: where the live D7 page draws each block, around the body.
    // Region names don't say it (science's theme draws "preface" under it).
    $html = $live && self::liveBlockIds($nid) !== NULL ? (self::$liveHtml[$nid] ?? NULL) : NULL;
    foreach (self::blocksOn($nid, $type, array_unique(array_merge($body_regions, self::HEADER_REGIONS)), $is_front) as $b) {
      if ($b->module === 'system' || $b->module === 'sharethis') {
        continue;
      }
      if (!in_array($b->region, $body_regions, TRUE)) {
        // Holdout (titleix cards): a block D7 shows only on the front page,
        // in a header region, is homepage content. Slideshows and single
        // images there have their own rules (homepageSlides, headerImageBlocks).
        if (!$is_front || (int) $b->visibility !== 1 || !self::matchPath([], (string) $b->pages, TRUE)) {
          continue;
        }
        if ($b->module === 'panels_mini') {
          foreach (self::miniPanelBlocks((string) $b->delta) as $delta) {
            $out['above'][] = (object) ['module' => 'block', 'delta' => $delta, 'title' => '', 'region' => $b->region, 'weight' => $b->weight, 'pos' => self::livePosition($html, self::blockCssId('panels_mini', (string) $b->delta)), 'mini' => (string) $b->delta];
          }
          continue;
        }
        if ($b->module !== 'block' || self::isImageOnly((string) $b->delta)) {
          continue;
        }
      }
      $b->pos = self::livePosition($html, self::blockCssId((string) $b->module, (string) $b->delta));
      $main_pos = self::livePosition($html, 'block-system-main');
      // Round 1 (celebratewomen): a mini panel beside the body shows its
      // custom blocks there, like it does in a header region.
      if ($b->module === 'panels_mini') {
        $above = $b->pos !== NULL && $main_pos !== NULL ? $b->pos < $main_pos
          : (in_array($b->region, self::ABOVE_REGIONS, TRUE) || ($b->region === 'content' && (int) $b->weight < (int) $main));
        foreach (self::miniPanelBlocks((string) $b->delta) as $i => $delta) {
          $out[$above ? 'above' : 'below'][] = (object) ['module' => 'block', 'delta' => $delta, 'title' => '', 'region' => $b->region, 'weight' => $b->weight, 'pos' => $b->pos !== NULL ? $b->pos + $i : NULL, 'mini' => (string) $b->delta];
        }
        continue;
      }
      if ($b->module !== 'block') {
        $b->side = $b->pos !== NULL && $main_pos !== NULL ? ($b->pos < $main_pos ? 'above' : 'below') : NULL;
        $out['other'][] = $b;
        continue;
      }
      $above = $b->pos !== NULL && $main_pos !== NULL ? $b->pos < $main_pos
        : (!in_array($b->region, $body_regions, TRUE) || in_array($b->region, self::ABOVE_REGIONS, TRUE) || ($b->region === 'content' && (int) $b->weight < (int) $main));
      $out[$above ? 'above' : 'below'][] = $b;
    }
    // In the live page's order when it's known.
    foreach (['above', 'below', 'other'] as $k) {
      usort($out[$k], static fn ($a, $b) => ($a->pos ?? PHP_INT_MAX) <=> ($b->pos ?? PHP_INT_MAX));
    }
    return $out;
  }

  /**
   * Owner-log notes for menu links to a catalog list that got no collection.
   *
   * Dave's review (yalesites-org/d7-migration#51): the catalog step sets a
   * main-menu link to a catalog type's D7 list aside for the type's
   * collection page. When no collection page is made (no item came over, or
   * none is published and no page is at the old address), the link stays
   * as it was, pointing at the D7 path, as it did before the catalog rule,
   * with the same note a Views page with no YaleSites list kind gets.
   *
   * @param array $links
   *   Each ['label' => menu link text, 'path' => D7 path, 'view' => view name].
   *
   * @return string[]
   *   One note per link.
   */
  public static function catalogLinksLeftNotes(array $links): array {
    $notes = [];
    foreach ($links as $l) {
      $view = (string) ($l['view'] ?? '');
      $notes[] = "Menu link \"{$l['label']}\" points at the D7 Views page /" . ltrim((string) $l['path'], '/') . ($view !== '' ? " ($view)" : '') . ', which has no YaleSites list kind: left as is.';
    }
    return $notes;
  }

  /**
   * Whether D7 places this node field as an enabled field block.
   */
  public static function fieldIsFieldblock(string $bundle, string $field, array $regions = []): bool {
    $theme = (string) (@unserialize((string) self::db()->query("SELECT value FROM {variable} WHERE name = 'theme_default'")->fetchField(), ['allowed_classes' => FALSE]) ?: '');
    $deltas = array_flip($regions
      ? self::db()->query("SELECT delta FROM {block} WHERE module = 'fieldblock' AND status = 1 AND theme = :t AND region IN (:r[])", [':t' => $theme, ':r[]' => $regions])->fetchCol()
      : self::db()->query("SELECT delta FROM {block} WHERE module = 'fieldblock' AND status = 1 AND theme = :t", [':t' => $theme])->fetchCol());
    foreach (self::db()->query("SELECT name, value FROM {variable} WHERE name LIKE :n", [':n' => 'fieldblock-node-' . $bundle . '-%'])->fetchAll() as $v) {
      if (array_key_exists($field, (array) (@unserialize((string) $v->value, ['allowed_classes' => FALSE]) ?: [])) && isset($deltas[md5($v->name . '-' . $field)])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The field a D7 fieldblock block shows: [entity type, bundle, view mode, field].
   *
   * Day round 16 (andovernewton, 20 fleet sites): the fieldblock module shows
   * one field of the page's own node as a block. Its delta is
   * md5("fieldblock-{entity}-{bundle}-{view mode}-{field}"), listed in the
   * "fieldblock-{entity}-{bundle}-{view mode}" variables.
   */
  public static function fieldblockField(string $delta): ?array {
    foreach (self::db()->query("SELECT name, value FROM {variable} WHERE name LIKE 'fieldblock-%'")->fetchAll() as $v) {
      foreach (array_keys((array) (@unserialize((string) $v->value, ['allowed_classes' => FALSE]) ?: [])) as $field) {
        if (md5($v->name . '-' . $field) === $delta) {
          [, $entity, $bundle, $mode] = array_pad(explode('-', $v->name, 4), 4, '');
          return [$entity, $bundle, $mode, (string) $field];
        }
      }
    }
    return NULL;
  }

  /**
   * Whether a fieldblock's field (fieldblockField()) is the node's own body.
   *
   * Parity scan (2026-11-03, Film Studies): some D7 sites hide the body in
   * the node display and show it as a fieldblock block instead
   * (block-fieldblock-node-page-full-body). The body already comes over as
   * the page text, so the block is not placed again.
   */
  public static function fieldblockIsBody(?array $field): bool {
    return $field !== NULL && ($field[0] ?? '') === 'node' && ($field[3] ?? '') === 'body';
  }

  /**
   * Whether node $nid has a value in the field a fieldblock shows.
   *
   * Sidebar boxes ruling (yalesites-org/d7-migration#45): D7 places a
   * fieldblock on every page its visibility matches, but it shows nothing on
   * a node of another type or one with the field left empty.
   */
  public static function fieldblockHasValue(int $nid, string $delta): bool {
    $f = self::fieldblockField($delta);
    if (!$f || $f[0] !== 'node') {
      return FALSE;
    }
    $db = self::db();
    if ((string) $db->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $nid])->fetchField() !== $f[1]) {
      return FALSE;
    }
    $table = 'field_data_' . $f[3];
    return $db->schema()->tableExists($table)
      && (bool) $db->query("SELECT 1 FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $nid])->fetchField();
  }

  /**
   * A D7 node field's label on $bundle, or '' when it has none.
   */
  public static function fieldLabel(string $bundle, string $field): string {
    $data = self::db()->query("SELECT data FROM {field_config_instance} WHERE entity_type = 'node' AND bundle = :b AND field_name = :f AND deleted = 0", [':b' => $bundle, ':f' => $field])->fetchField();
    $data = $data ? (@unserialize((string) $data, ['allowed_classes' => FALSE]) ?: []) : [];
    return trim((string) ($data['label'] ?? ''));
  }

  /**
   * D7 link field values as the Quick Links marker splitHtml() reads.
   *
   * Sidebar boxes ruling (Michael, audit board 2026-12-18,
   * yalesites-org/d7-migration#45): a link field beside the body is a Quick
   * Links block under the block's D7 heading. A link with no title shows its
   * address, as D7 did. With no heading (the block's title set to <none>),
   * the links are a plain list: a Quick Links block needs a heading, and the
   * converter writes no new content.
   *
   * @param array $rows
   *   Each ['url' => ..., 'title' => ...], in D7 order.
   */
  public static function linkFieldHtml(array $rows, string $title = ''): string {
    $links = '';
    foreach ($rows as $r) {
      $url = trim((string) ($r['url'] ?? ''));
      if ($url === '') {
        continue;
      }
      $text = trim(html_entity_decode(strip_tags((string) ($r['title'] ?? '')), ENT_QUOTES | ENT_HTML5));
      $links .= '<li><a href="' . htmlspecialchars(LinkUri::uri($url), ENT_QUOTES) . '">' . htmlspecialchars($text !== '' ? $text : $url, ENT_NOQUOTES) . '</a></li>';
    }
    if ($links === '') {
      return '';
    }
    $heading = $title !== '<none>' ? trim($title) : '';
    if ($heading === '') {
      return "<ul>$links</ul>";
    }
    return '<div data-spike-quicklinks="' . htmlspecialchars($heading, ENT_QUOTES) . '"><ul>' . $links . '</ul></div>';
  }

  /**
   * A fieldblock's field on node $nid as HTML, the way D7 showed it.
   *
   * Referenced nodes become cards (teaser image, title, teaser text, link);
   * field collection items show their shown subfields in display order, the
   * first short one as the item's heading; text fields are their HTML.
   */
  public static function fieldblockHtml(int $nid, string $delta, string $title = ''): string {
    $f = self::fieldblockField($delta);
    if (!$f || $f[0] !== 'node') {
      return '';
    }
    $db = self::db();
    if ((string) $db->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $nid])->fetchField() !== $f[1]) {
      return '';
    }
    $field = $f[3];
    $type = (string) $db->query('SELECT type FROM {field_config} WHERE field_name = :f AND deleted = 0', [':f' => $field])->fetchField();
    $table = "field_data_$field";
    if (!$db->schema()->tableExists($table)) {
      return '';
    }
    $heading = $title !== '' && $title !== '<none>' ? '<h2>' . htmlspecialchars($title, ENT_NOQUOTES) . '</h2>' : '';
    $items = [];
    if ($type === 'entityreference' || $type === 'node_reference') {
      $col = $type === 'entityreference' ? "{$field}_target_id" : "{$field}_nid";
      $refs = $db->query("SELECT $col FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol();
      // Nursing-notes board (Michael, 2026-12-21, page-field-boxes-as-shown):
      // a reference D7 draws as the item itself (Nursing's contact box) comes
      // over in full, in that view mode, with no link D7 didn't show.
      $data = @unserialize((string) $db->query("SELECT data FROM {field_config_instance} WHERE entity_type = 'node' AND bundle = :b AND field_name = :f AND deleted = 0", [':b' => $f[1], ':f' => $field])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
      $shown = $data['display'][$f[2]] ?? $data['display']['default'] ?? [];
      if ($type === 'entityreference' && ($shown['type'] ?? '') === 'entityreference_entity_view') {
        return $heading . self::pickedHtml(array_map('intval', $refs), (string) ($shown['settings']['view_mode'] ?? 'default'), FALSE);
      }
      foreach ($refs as $ref) {
        $items[] = self::nodeCardHtml((int) $ref);
      }
    }
    elseif ($type === 'field_collection') {
      foreach ($db->query("SELECT {$field}_value FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol() as $item) {
        $items[] = self::collectionItemHtml($field, (int) $item);
      }
    }
    elseif (in_array($type, ['text', 'text_long', 'text_with_summary'], TRUE)) {
      $items = $db->query("SELECT {$field}_value FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol();
      return $heading . implode('', $items);
    }
    // Sidebar boxes ruling (yalesites-org/d7-migration#45): a link field is
    // Quick Links.
    elseif ($type === 'link_field') {
      $rows = $db->query("SELECT {$field}_url AS url, {$field}_title AS title FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchAll(\PDO::FETCH_ASSOC);
      // A block title left blank shows D7's own subject: the field's label.
      return self::linkFieldHtml($rows, $title === '' ? self::fieldLabel($f[1], $field) : $title);
    }
    $items = array_values(array_filter($items));
    if (!$items) {
      return '';
    }
    $doc = new \DOMDocument();
    $cards = count($items) >= 2;
    foreach ($items as $html) {
      @$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
      $cards = $cards && HtmlToLayoutBuilder::cardPiece($doc->getElementsByTagName('div')->item(0), 800);
    }
    $body = implode('', array_map(static fn($h) => "<div>$h</div>", $items));
    return $heading . ($cards ? '<div data-spike-cards="long">' . $body . '</div>' : $body);
  }

  /**
   * How a field shows in a view mode: [formatter, settings], or NULL if hidden.
   *
   * Nursing-notes board (Michael, 2026-12-21): a view mode with its own
   * settings on the bundle (any field has an entry for it) shows only the
   * fields set for it; any other view mode falls back to the default display,
   * as D7 does.
   */
  public static function fieldDisplay(array $data, string $view_mode, bool $customized): ?array {
    $d = $customized ? ($data['display'][$view_mode] ?? NULL) : ($data['display']['default'] ?? NULL);
    if (!is_array($d) || ($d['type'] ?? 'hidden') === 'hidden') {
      return NULL;
    }
    return [(string) $d['type'], (array) ($d['settings'] ?? []), (int) ($d['weight'] ?? 0)];
  }

  /**
   * A referenced D7 node the way D7 draws it in a view mode.
   *
   * Nursing-notes board (Michael, 2026-12-21, hand-picked-cards-placed and
   * page-field-boxes-as-shown): a picked item keeps D7's own words, photo
   * and link, from the fields that view mode shows, in their order.
   *
   * @return array|null
   *   ['title', 'html' (its shown text and boxes), 'img' => ['src', 'alt'] or
   *   NULL, 'href' (its link field, else the node)], or NULL when unpublished.
   */
  public static function viewModeItem(int $nid, string $view_mode): ?array {
    $db = self::db();
    $node = $db->query('SELECT nid, title, type, status FROM {node} WHERE nid = :n', [':n' => $nid])->fetchObject();
    if (!$node || !(int) $node->status) {
      return NULL;
    }
    $instances = $db->query("SELECT i.field_name, i.data, c.type FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
      WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0", [':b' => $node->type])->fetchAll();
    $datas = [];
    $customized = FALSE;
    foreach ($instances as $i) {
      $datas[$i->field_name] = @unserialize((string) $i->data, ['allowed_classes' => FALSE]) ?: [];
      $customized = $customized || ($view_mode !== 'default' && isset($datas[$i->field_name]['display'][$view_mode]));
    }
    $shown = [];
    $href = '';
    foreach ($instances as $i) {
      $f = (string) $i->field_name;
      if (!preg_match('/^[a-z0-9_]+$/', $f) || !$db->schema()->tableExists("field_data_$f")) {
        continue;
      }
      // The item's link: its own link or page-reference field, shown or not
      // (D7's templates link the card there; Nursing's redirect and card types).
      if ($href === '' && preg_match('/link|url|redirect/', $f)) {
        if ($i->type === 'link_field') {
          $href = trim((string) $db->query("SELECT {$f}_url FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField());
          $href = $href !== '' ? LinkUri::uri($href) : '';
        }
        elseif ($i->type === 'entityreference') {
          $ref = (int) $db->query("SELECT {$f}_target_id FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField();
          $href = $ref ? "/node/$ref" : '';
        }
        if ($href !== '') {
          continue;
        }
      }
      if ($display = self::fieldDisplay($datas[$f], $view_mode, $customized)) {
        $shown[] = [$display[2], $f, (string) $i->type, $display[0]];
      }
    }
    sort($shown);
    $img = NULL;
    $html = '';
    $where = "WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta";
    foreach ($shown as [, $f, $type, $formatter]) {
      if ($type === 'image') {
        $row = $img ? NULL : $db->query("SELECT {$f}_fid fid, {$f}_alt alt FROM {field_data_$f} $where", [':n' => $nid])->fetchObject();
        if ($row && ($uri = self::fileUri((int) $row->fid)) !== '') {
          $img = ['src' => preg_replace('#^public://#', '/sites/default/files/', $uri), 'alt' => (string) $row->alt];
        }
      }
      elseif (in_array($type, ['text', 'text_long', 'text_with_summary'], TRUE)) {
        foreach ($db->query("SELECT {$f}_value FROM {field_data_$f} $where", [':n' => $nid])->fetchCol() as $v) {
          $v = trim((string) $v);
          if ($v === '') {
            continue;
          }
          $html .= $formatter === 'text_plain' || !preg_match('/^\s*</', $v) ? '<p>' . htmlspecialchars(html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5), ENT_NOQUOTES) . '</p>' : $v;
        }
      }
      elseif ($type === 'field_collection') {
        foreach ($db->query("SELECT {$f}_value FROM {field_data_$f} $where", [':n' => $nid])->fetchCol() as $item) {
          $html .= self::collectionItemHtml($f, (int) $item);
        }
      }
    }
    return [
      'title' => HtmlToLayoutBuilder::trimSpace(html_entity_decode((string) $node->title, ENT_QUOTES | ENT_HTML5)),
      'html' => $html,
      'img' => $img,
      'href' => $href !== '' ? $href : "/node/$nid",
    ];
  }

  /**
   * Hand-picked D7 items as HTML the converter places as D7 showed them.
   *
   * Nursing-notes board (Michael, 2026-12-21, hand-picked-cards-placed;
   * replaces landing-featured-pages-view, 2026-11-13): each pick keeps its
   * own words, photo and link, in D7's order. Picks with photos (most of
   * them) are Custom Cards. Without photos each is its heading, its text and,
   * when D7 showed one, a button to it (a Content Spotlight needs a photo).
   *
   * @param int[] $refs
   *   Referenced node ids, in D7's order.
   */
  public static function pickedHtml(array $refs, string $view_mode, bool $buttons): string {
    return self::pickedItemsHtml(array_values(array_filter(array_map(static fn($r) => self::viewModeItem((int) $r, $view_mode), $refs))), $buttons);
  }

  /**
   * Picked items (viewModeItem() shape) as cards or a stack; see pickedHtml().
   */
  public static function pickedItemsHtml(array $items, bool $buttons): string {
    if (!$items) {
      return '';
    }
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_NOQUOTES);
    $with_img = count(array_filter($items, static fn($i) => $i['img'] !== NULL));
    if (count($items) >= 2 && $with_img * 2 >= count($items)) {
      $cards = '';
      foreach ($items as $i) {
        $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($i['html']), ENT_QUOTES | ENT_HTML5)));
        $cards .= '<div>' . ($i['img'] ? '<p><img src="' . htmlspecialchars($i['img']['src'], ENT_QUOTES) . '" alt="' . htmlspecialchars($i['img']['alt'], ENT_QUOTES) . '"></p>' : '')
          . '<h3>' . $esc($i['title']) . '</h3>' . ($text !== '' ? '<p>' . $esc($text) . '</p>' : '')
          . '<p><a href="' . htmlspecialchars($i['href'], ENT_QUOTES) . '">' . $esc($i['title']) . '</a></p></div>';
      }
      return '<div data-spike-cards="long">' . $cards . '</div>';
    }
    $out = [];
    foreach ($items as $i) {
      // A box (no button: Nursing's contact box) takes a small heading, as
      // D7 drew it; a stack of picks on the page takes section headings.
      $h = $buttons ? 'h2' : 'h3';
      $out[] = "<$h>" . $esc($i['title']) . "</$h>"
        . ($i['img'] ? '<p><img src="' . htmlspecialchars($i['img']['src'], ENT_QUOTES) . '" alt="' . htmlspecialchars($i['img']['alt'], ENT_QUOTES) . '"></p>' : '')
        . $i['html']
        . ($buttons ? '<p><a class="btn" href="' . htmlspecialchars($i['href'], ENT_QUOTES) . '">' . $esc($i['title']) . '</a></p>' : '');
    }
    return implode($buttons ? '<hr>' : '', $out);
  }

  /**
   * Image fields D7 shows as a block above a page's text: [['src', 'alt', 'shape']].
   *
   * Nursing-notes board (Michael, 2026-12-21, page-field-boxes-as-shown):
   * Nursing shows each page's Banner Images field as a field block at the
   * top of the content (56 pages). A banner-shaped one is the page banner, a
   * smaller one an image at the top, like a D7 header image block.
   */
  public static function pageFieldImages(int $nid, string $type, bool $is_front): array {
    $db = self::db();
    $theme = (string) self::variable('theme_default');
    $main = $db->query("SELECT weight FROM {block} WHERE theme = :t AND module = 'system' AND delta = 'main' AND status = 1", [':t' => $theme])->fetchField();
    $out = [];
    foreach (self::blocksOn($nid, $type, array_merge(['content'], self::HEADER_REGIONS, self::ABOVE_REGIONS), $is_front) as $b) {
      if ($b->module !== 'fieldblock' || ($b->region === 'content' && $main !== FALSE && (int) $b->weight >= (int) $main)) {
        continue;
      }
      $f = self::fieldblockField((string) $b->delta);
      if (!$f || $f[0] !== 'node' || !preg_match('/^[a-z0-9_]+$/', (string) $f[3])
        || (string) $db->query('SELECT type FROM {field_config} WHERE field_name = :f AND deleted = 0', [':f' => $f[3]])->fetchField() !== 'image'
        || (string) $db->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $nid])->fetchField() !== $f[1]) {
        continue;
      }
      $row = $db->query("SELECT {$f[3]}_fid fid, {$f[3]}_alt alt FROM {field_data_{$f[3]}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchObject();
      if (!$row || ($uri = self::fileUri((int) $row->fid)) === '') {
        continue;
      }
      $src = preg_replace('#^public://#', '/sites/default/files/', $uri);
      $out[] = ['src' => $src, 'alt' => (string) $row->alt, 'shape' => self::stagedImageShape($src) ?? 'photo', 'field' => (string) $f[3]];
    }
    return $out;
  }

  /**
   * D7 nodes a node already links to: its references and body links.
   *
   * Landing-children (loop-bucket board 2026-12-21): a landing page that
   * already leads to its child pages gets no second list of them.
   *
   * @return int[]
   */
  public static function linkedNids(int $nid): array {
    $db = self::db();
    $type = (string) $db->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $nid])->fetchField();
    $out = [];
    foreach ($db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type = 'entityreference'", [':b' => $type])->fetchCol() as $f) {
      if (preg_match('/^[a-z0-9_]+$/', $f)) {
        array_push($out, ...array_map('intval', $db->query("SELECT {$f}_target_id FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $nid])->fetchCol()));
      }
    }
    $body = $db->schema()->tableExists('field_data_body') ? (string) $db->query("SELECT body_value FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $nid])->fetchField() : '';
    preg_match_all('/href="([^"]+)"/i', $body, $m);
    $hrefs = $m[1];
    // A picked stand-in item (Nursing's redirect type) leads to its target.
    foreach ($out as $ref) {
      $item = self::viewModeItem($ref, 'default');
      if ($item && !str_starts_with($item['href'], '/node/')) {
        $hrefs[] = $item['href'];
      }
    }
    foreach ($hrefs as $href) {
      $path = trim((string) parse_url(html_entity_decode($href), PHP_URL_PATH), '/');
      if (preg_match('#^node/(\d+)$#', $path, $n)) {
        $out[] = (int) $n[1];
      }
      elseif ($path !== '' && ($src = (string) $db->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $path])->fetchField()) && preg_match('#^node/(\d+)$#', $src, $n)) {
        $out[] = (int) $n[1];
      }
    }
    return array_values(array_unique($out));
  }

  /**
   * A referenced D7 node as a card: teaser image, title, teaser text, link.
   */
  public static function nodeCardHtml(int $nid): string {
    $db = self::db();
    $node = $db->query('SELECT nid, title, type, status FROM {node} WHERE nid = :n', [':n' => $nid])->fetchObject();
    if (!$node || !(int) $node->status) {
      return '';
    }
    $plain = static fn(string $h): string => HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode(strip_tags($h), ENT_QUOTES | ENT_HTML5))));
    // D7 teasers: the type's own teaser field (andovernewton's news), else
    // the body summary, else the start of the body.
    $teaser = '';
    foreach ($db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
      WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type IN ('text', 'text_long') AND i.field_name REGEXP 'teaser|summary|blurb|dek'", [':b' => $node->type])->fetchCol() as $f) {
      $teaser = $plain((string) $db->query("SELECT {$f}_value FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField());
      if ($teaser !== '') {
        break;
      }
    }
    $body = $teaser === '' && $db->schema()->tableExists('field_data_body') ? $db->query("SELECT body_value, body_summary FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $nid])->fetchObject() : NULL;
    if ($body) {
      $teaser = $plain((string) $body->body_summary) !== '' ? $plain((string) $body->body_summary) : $plain((string) TeaserText::fromBody((string) $body->body_value, 600));
    }
    // The node's first image field, like the post teaser image.
    $img = '';
    foreach ($db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name WHERE i.entity_type = 'node' AND i.bundle = :b AND c.type = 'image' AND i.deleted = 0", [':b' => $node->type])->fetchCol() as $f) {
      $fid = $db->query("SELECT {$f}_fid FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField();
      if ($fid && ($uri = self::fileUri((int) $fid)) !== '') {
        $alt = (string) $db->query("SELECT {$f}_alt FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField();
        $img = '<p><img src="' . htmlspecialchars(preg_replace('#^public://#', '/sites/default/files/', $uri), ENT_QUOTES) . '" alt="' . htmlspecialchars($alt, ENT_QUOTES) . '"></p>';
        break;
      }
    }
    $title = htmlspecialchars((string) $node->title, ENT_NOQUOTES);
    return $img . "<h3>$title</h3>" . ($teaser !== '' ? '<p>' . htmlspecialchars($teaser, ENT_NOQUOTES) . '</p>' : '') . '<p><a href="/node/' . $nid . '">' . $title . '</a></p>';
  }

  /**
   * One D7 field collection item: its shown subfields in display order.
   */
  public static function collectionItemHtml(string $collection, int $item): string {
    $db = self::db();
    $subs = [];
    foreach ($db->query("SELECT i.field_name, i.data, c.type FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
      WHERE i.entity_type = 'field_collection_item' AND i.bundle = :b AND i.deleted = 0", [':b' => $collection])->fetchAll() as $i) {
      $data = @unserialize((string) $i->data, ['allowed_classes' => FALSE]) ?: [];
      if (FieldShown::shown($data)) {
        $subs[] = [(int) ($data['display']['default']['weight'] ?? 0), $i->field_name, $i->type];
      }
    }
    sort($subs);
    $out = '';
    foreach ($subs as $n => [, $f, $type]) {
      $t = "field_data_$f";
      $where = "WHERE entity_type = 'field_collection_item' AND entity_id = :i AND deleted = 0 ORDER BY delta";
      if ($type === 'link_field') {
        foreach ($db->query("SELECT {$f}_url url, {$f}_title title FROM {{$t}} $where", [':i' => $item])->fetchAll() as $l) {
          $a = '<a href="' . htmlspecialchars(self::collectionLinkHref((string) $l->url), ENT_QUOTES) . '">' . htmlspecialchars((string) ($l->title ?: $l->url), ENT_NOQUOTES) . '</a>';
          // The first shown subfield, when short, is the item's heading.
          $out .= $n === 0 && mb_strlen((string) $l->title) <= 60 ? "<h3>$a</h3>" : "<p>$a</p>";
        }
      }
      elseif ($type === 'image') {
        foreach ($db->query("SELECT {$f}_fid fid, {$f}_alt alt FROM {{$t}} $where", [':i' => $item])->fetchAll() as $im) {
          $uri = self::fileUri((int) $im->fid);
          $out .= $uri !== '' ? '<p><img src="' . htmlspecialchars(preg_replace('#^public://#', '/sites/default/files/', $uri), ENT_QUOTES) . '" alt="' . htmlspecialchars((string) $im->alt, ENT_QUOTES) . '"></p>' : '';
        }
      }
      elseif (in_array($type, ['text', 'text_long', 'text_with_summary'], TRUE)) {
        $out .= self::collectionTextHtml(array_map('strval', $db->query("SELECT {$f}_value FROM {{$t}} $where", [':i' => $item])->fetchCol()), $n === 0 && $type === 'text');
      }
    }
    return $out;
  }

  /**
   * A field collection text subfield's values as HTML.
   *
   * The item's first subfield, short and alone, is its heading. Parity scan
   * (2026-11-03, Green Chemistry /about): several plain values (a boxed
   * list's "Education Materials", "Courses", ...) are a bulleted list.
   */
  public static function collectionTextHtml(array $values, bool $heading_first): string {
    $values = array_values(array_filter(array_map('trim', $values), static fn($v) => $v !== ''));
    if (count($values) === 1 && $heading_first && mb_strlen($values[0]) <= 60) {
      return '<h3>' . htmlspecialchars($values[0], ENT_NOQUOTES) . '</h3>';
    }
    if (count($values) > 1 && !array_filter($values, static fn($v) => $v !== strip_tags($v))) {
      return '<ul>' . implode('', array_map(static fn($v) => '<li>' . htmlspecialchars($v, ENT_NOQUOTES) . '</li>', $values)) . '</ul>';
    }
    return implode('', array_map(static fn($v) => $v === strip_tags($v) ? '<p>' . nl2br(htmlspecialchars($v, ENT_NOQUOTES)) . '</p>' : $v, $values));
  }

  /**
   * A D7 link field URL as an href: a bare site path gets its leading slash.
   *
   * Green Chemistry's homepage tiles link to "node/336" and "education".
   */
  public static function collectionLinkHref(string $url): string {
    $url = trim($url);
    return $url === '' || preg_match('#^([a-z][a-z0-9+.\-]*:|/|\#)#i', $url) ? $url : '/' . $url;
  }

  /**
   * Where element id $css_id starts in the live page, or NULL.
   */
  public static function livePosition(?string $html, string $css_id): ?int {
    if ($html === NULL) {
      return NULL;
    }
    $pos = strpos($html, 'id="' . $css_id . '"');
    return $pos === FALSE ? NULL : $pos;
  }

  /**
   * The custom block deltas a D7 mini panel shows, in pane order.
   */
  public static function miniPanelBlocks(string $name): array {
    $db = self::db();
    if (!$db->schema()->tableExists('panels_mini') || !$db->schema()->tableExists('panels_pane')) {
      return [];
    }
    $did = $db->query('SELECT did FROM {panels_mini} WHERE name = :n', [':n' => $name])->fetchField();
    if (!$did) {
      return [];
    }
    $subtypes = $db->query("SELECT subtype FROM {panels_pane} WHERE did = :d AND type = 'block' AND shown = 1 ORDER BY panel, position", [':d' => $did])->fetchCol();
    $out = [];
    foreach ($subtypes as $s) {
      if (preg_match('/^block-(\d+)$/', (string) $s, $m)) {
        $out[] = $m[1];
      }
    }
    return $out;
  }

  /**
   * A staged D7 image's shape (see imageShape); "banner" when it can't be read.
   */
  public static function stagedImageShape(string $src): ?string {
    // Board 2026-10-24: how big live D7 draws it decides (the probe measures
    // the homepage). The file's size can't tell a photo D7 shows whole
    // (millerlab, 978x535) from one its theme crops to a strip (iedl, 1284x450).
    $name = rawurldecode(basename((string) parse_url($src, PHP_URL_PATH)));
    $shown = \Drupal::state()->get('ys_migrate_spike.shown_sizes', [])[$name] ?? NULL;
    if ($shown) {
      return self::shownShape((int) $shown[0], (int) $shown[1]);
    }
    // Not on the homepage: the round 1 rule (banner sized, or size unknown).
    return self::stagedImageIsBanner($src) ? 'banner' : NULL;
  }

  /**
   * The shape of an image as live D7 draws it.
   *
   * Under 80px tall or 300px wide is a logo or icon (englishinstitute's partner
   * logo, 363x43, stays out); 600px+ wide and twice as wide as tall is a banner
   * (iedl, 1284x450); anything else is a photo D7 shows whole (millerlab,
   * 978x535; englishinstitute's 480x172 campus photo).
   */
  public static function shownShape(int $width, int $height): ?string {
    if ($height < 80 || $width < 300) {
      return NULL;
    }
    return $width >= 600 && $width >= 2 * $height ? 'banner' : 'photo';
  }

  /**
   * "banner" (spans the page), "photo" (wide, not banner shaped) or NULL (a logo).
   */
  public static function imageShape(int $width, int $height, int $min = 700): ?string {
    if ($width < $min || $height <= 0) {
      return NULL;
    }
    return $width >= 2 * $height ? 'banner' : 'photo';
  }

  /**
   * TRUE when the staged D7 image is banner sized (or its size is unknown).
   */
  public static function stagedImageIsBanner(string $src): bool {
    $name = rawurldecode(basename((string) parse_url($src, PHP_URL_PATH)));
    $path = \Drupal::service('file_system')->realpath('public://d7_source/' . $name);
    $size = $path && is_file($path) ? @getimagesize($path) : FALSE;
    return !$size || self::bannerSized((int) $size[0], (int) $size[1]);
  }

  /**
   * A banner spans the page: at least 700px wide and twice as wide as tall.
   */
  public static function bannerSized(int $width, int $height): bool {
    return $width >= 700 && $height > 0 && $width >= 2 * $height;
  }

  /**
   * TRUE when a custom block is just one image (a header banner).
   */
  public static function isImageOnly(string $bid): bool {
    $custom = self::customBlock($bid);
    if (!$custom) {
      return FALSE;
    }
    $text = HtmlToLayoutBuilder::trimSpace(html_entity_decode(strip_tags((string) $custom->body)));
    return $text === '' && count(self::shownImages((string) $custom->body)) === 1;
  }

  /**
   * The <img> tags in D7 HTML a browser can load, as [tag, src] pairs.
   *
   * Round 10 (millerlab): the homepage header block also held an <img>
   * pointing at an editor's desktop (/Users/.../Desktop), which never showed.
   */
  public static function shownImages(string $html): array {
    preg_match_all('/<img\b[^>]*\bsrc="([^"]+)"[^>]*>/i', $html, $m, PREG_SET_ORDER);
    return array_values(array_filter(
      array_map(static fn($hit) => [$hit[0], html_entity_decode($hit[1])], $m),
      static fn($img) => !preg_match('#^(file:|[a-z]:\\\\|/(Users|home|private|var/folders)/)#i', $img[1]),
    ));
  }

  /**
   * The question and answer pairs of a node's D7 FAQ fields (faqfield).
   *
   * Michael's ruling (2026-10-23): FAQs are the Accordion block's job.
   *
   * @return array[]
   *   Each: ['q' => plain text, 'a' => HTML].
   */
  public static function faqItems(int $nid): array {
    $db = self::db();
    $items = [];
    foreach ($db->query("SELECT field_name FROM {field_config} WHERE type = 'faqfield' AND deleted = 0")->fetchCol() as $f) {
      if (!$db->schema()->tableExists("field_data_$f")) {
        continue;
      }
      foreach ($db->query("SELECT {$f}_question AS q, {$f}_answer AS a FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n ORDER BY delta", [':n' => $nid]) as $r) {
        if (trim((string) $r->q) !== '') {
          $items[] = ['q' => trim(html_entity_decode(strip_tags((string) $r->q))), 'a' => (string) $r->a];
        }
      }
    }
    return $items;
  }

  /**
   * Whether D7's user display shows a field (FALSE when its display is hidden).
   */
  public static function userFieldShown(string $field): bool {
    $data = self::db()->query("SELECT data FROM {field_config_instance} WHERE field_name = :f AND entity_type = 'user' AND deleted = 0", [':f' => $field])->fetchField();
    return $data !== FALSE && FieldShown::shown(@unserialize((string) $data, ['allowed_classes' => FALSE]) ?: []);
  }

  /**
   * Whether a D7 people view placed as a block shows a user field.
   *
   * Yalesites-org/d7-migration#56 (nelc, yalesite813): the Yale template
   * hides field_cv on the user display and shows it in the "people card",
   * a block of the users view in the sidebar of each person's page. Counts
   * a views block enabled in the default theme, on a view of D7 users,
   * whose display (or the view's default display) lists the field and
   * doesn't exclude it.
   */
  public static function userFieldInViewBlock(string $field): bool {
    $db = self::db();
    if (!$db->schema()->tableExists('views_view') || !$db->schema()->tableExists('views_display')) {
      return FALSE;
    }
    $deltas = $db->query("SELECT delta FROM {block} WHERE module = 'views' AND theme = :t AND status = 1 AND region <> '-1'",
      [':t' => (string) self::variable('theme_default')])->fetchCol();
    foreach ($deltas as $delta) {
      [$view, $display] = explode('-', self::viewDelta((string) $delta), 2) + [1 => 'default'];
      $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND v.base_table = 'users' AND d.id IN (:d[])",
        [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
      $fields = NULL;
      foreach ([$display, 'default'] as $id) {
        $o = isset($rows[$id]) ? (@unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) ?: []) : [];
        if ($fields === NULL && isset($o['fields'])) {
          $fields = (array) $o['fields'];
        }
      }
      foreach ($fields ?? [] as $f) {
        if (($f['field'] ?? '') === $field && empty($f['exclude'])) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Whether D7 showed a user field on a person's page, either way above.
   */
  public static function userFieldOnProfile(string $field): bool {
    return self::userFieldShown($field) || self::userFieldInViewBlock($field);
  }

  /**
   * A D7 managed file's URI, or ''.
   */
  public static function fileUri(int $fid): string {
    return (string) self::db()->query('SELECT uri FROM {file_managed} WHERE fid = :f', [':f' => $fid])->fetchField();
  }

  /**
   * A D7 event's speaker values: text fields labeled "Speaker" (any site).
   *
   * Applied.math calls it field_event_amath_speaker, csec "Speaker/Affiliation".
   */
  public static function speakers(int $nid): array {
    $db = self::db();
    $out = [];
    $q = $db->query("SELECT i.field_name, i.data FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
      WHERE i.entity_type = 'node' AND i.bundle = 'event' AND i.deleted = 0 AND c.type IN ('text', 'text_long')");
    foreach ($q as $r) {
      $data = @unserialize((string) $r->data, ['allowed_classes' => FALSE]) ?: [];
      if (!preg_match('/speaker/i', (string) ($data['label'] ?? '')) || ($data['display']['default']['type'] ?? '') === 'hidden') {
        continue;
      }
      $f = $r->field_name;
      foreach ($db->query("SELECT {$f}_value FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n ORDER BY delta", [':n' => $nid])->fetchCol() as $v) {
        if (trim(strip_tags((string) $v)) !== '') {
          $out[] = trim(strip_tags((string) $v));
        }
      }
    }
    return $out;
  }

  /**
   * Speakers as one "Speaker:" line.
   */
  public static function speakerHtml(array $speakers): string {
    if (!$speakers) {
      return '';
    }
    return '<p><strong>Speaker' . (count($speakers) > 1 ? 's' : '') . ':</strong> ' . htmlspecialchars(implode('; ', $speakers), ENT_NOQUOTES) . '</p>';
  }

  /**
   * A page's D7 "File Attachments" files (Yale template field_file_attachments).
   *
   * @return array
   *   ['label' => field label, 'files' => [['uri', 'description']]], or [].
   */
  public static function attachments(int $nid, string $type = 'page', bool $own_field = FALSE): array {
    $db = self::db();
    [$field, $bundle] = ['field_file_attachments', 'page'];
    // Dec 7 second pass: events and posts ($own_field) use their own type's
    // file field, never the page field.
    if ($own_field && $type !== 'page') {
      $bundle = $type;
      $field = (string) $db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type = 'file' ORDER BY i.id LIMIT 1", [':b' => $type])->fetchField();
    }
    // Ask-once-then-rule (2026-10-27): a page-like type (eeb's
    // academics_page "File Uploads") lists its file field's files the same
    // way. Other nodes (homepage types) keep the page field as before.
    elseif ($type !== 'page' && in_array($type, TypeMap::pageTypes((array) \Drupal::state()->get('ys_migrate_spike.type_map', [])), TRUE)) {
      $bundle = $type;
      $field = (string) $db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type = 'file' ORDER BY i.id LIMIT 1", [':b' => $type])->fetchField();
    }
    // Overnight Dec 16 (wearecalled): a site whose page type has no Yale
    // template field_file_attachments (wearecalled's misspelled
    // field_file_attachement, 14 PDFs on "PDF files development") lists its
    // page file field's files the same way, as the page-like rule above.
    elseif ($type === 'page') {
      $field = self::pageAttachmentField($db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = 'page' AND i.deleted = 0 AND c.type = 'file' ORDER BY i.id")->fetchCol());
    }
    if (!preg_match('/^field_[a-z0-9_]+$/', $field) || !$db->schema()->tableExists("field_data_$field")) {
      return [];
    }
    $instance = $db->query("SELECT data FROM {field_config_instance} WHERE field_name = :f AND entity_type = 'node' AND bundle = :b AND deleted = 0", [':f' => $field, ':b' => $bundle])->fetchField();
    $data = $instance ? (@unserialize((string) $instance, ['allowed_classes' => FALSE]) ?: []) : [];
    if (($data['display']['default']['type'] ?? '') === 'hidden') {
      return [];
    }
    $files = $db->query("SELECT fm.uri, a.{$field}_description AS description FROM {field_data_$field} a
      JOIN {file_managed} fm ON fm.fid = a.{$field}_fid
      WHERE a.entity_type = 'node' AND a.entity_id = :n AND a.{$field}_display = 1 AND fm.uri LIKE 'public://%' ORDER BY a.delta", [':n' => $nid])->fetchAll(\PDO::FETCH_ASSOC);
    return ['label' => (string) ($data['label'] ?? 'File Attachments'), 'files' => $files];
  }

  /**
   * The page type's attachments field: the Yale template field when the page
   * type has it, else its first file field (Overnight Dec 16, wearecalled).
   *
   * @param string[] $file_fields
   *   The page type's file-type fields, in instance order.
   */
  public static function pageAttachmentField(array $file_fields): string {
    if (!$file_fields || in_array('field_file_attachments', $file_fields, TRUE)) {
      return 'field_file_attachments';
    }
    return (string) reset($file_fields);
  }

  /**
   * The attachments as a heading and a list of links to the D7 files.
   */
  public static function attachmentsHtml(array $att): string {
    if (empty($att['files'])) {
      return '';
    }
    $items = '';
    foreach ($att['files'] as $f) {
      $rel = substr((string) $f['uri'], strlen('public://'));
      $text = trim((string) ($f['description'] ?? '')) ?: basename($rel);
      $items .= '<li><a href="/sites/default/files/' . htmlspecialchars(implode('/', array_map('rawurlencode', explode('/', $rel))), ENT_QUOTES) . '">' . htmlspecialchars($text, ENT_NOQUOTES) . '</a></li>';
    }
    return '<h2>' . htmlspecialchars($att['label'] ?: 'File Attachments', ENT_NOQUOTES) . '</h2><ul>' . $items . '</ul>';
  }

  /**
   * FAQ pairs as the accordion shortcode the converter already turns into an
   * Accordion block.
   */
  public static function faqHtml(array $items): string {
    if (!$items) {
      return '';
    }
    $html = '<p>[accordion]</p>';
    foreach ($items as $it) {
      $html .= '<h3>' . htmlspecialchars($it['q'], ENT_NOQUOTES) . '</h3>' . (preg_match('/^\s*</', $it['a']) ? $it['a'] : '<p>' . $it['a'] . '</p>');
    }
    return $html . '<p>[/accordion]</p>';
  }

  /**
   * A D7 custom block's body and its admin label.
   */
  /**
   * Which side a D7 block's theme draws its image on, from its CSS class.
   *
   * Hub feedback (2026-12-03, archaeology): the D7 themes' "feature-profile"
   * class (block_class module) puts a block's image beside its text, left by
   * default, right with "feature-profile-right".
   *
   * @return string|null
   *   'left', 'right', or NULL for a block without that class.
   */

  /**
   * A D7 node's hand-written metatags: ['description' => ..., 'title' => ...].
   *
   * Rule gaps (Michael, 2026-12-03, meta-teaser). Values with tokens
   * ("[node:title] | [site:name]") are the site's defaults, not hand-written,
   * and are left out.
   */
  public static function metatags(int $nid): array {
    $db = self::db();
    if (!$db->schema()->tableExists('metatag')) {
      return [];
    }
    $data = $db->query("SELECT data FROM {metatag} WHERE entity_type = 'node' AND entity_id = :n ORDER BY revision_id DESC LIMIT 1", [':n' => $nid])->fetchField();
    return self::metatagValues((string) $data);
  }

  /**
   * The description and title from a D7 metatag data blob.
   */
  public static function metatagValues(string $serialized): array {
    $data = @unserialize($serialized, ['allowed_classes' => FALSE]);
    $out = [];
    foreach (['description', 'title'] as $key) {
      $v = is_array($data) ? trim((string) ($data[$key]['value'] ?? '')) : '';
      if ($v !== '' && !str_contains($v, '[')) {
        $out[$key] = $v;
      }
    }
    return $out;
  }

  /**
   * The side the live D7 theme draws a sidebar region on: 'left' or 'right'.
   *
   * Section rules board (Michael, 2026-12-03, sidebars), from the homepage
   * probe (poc/d7probe.cjs, state ys_migrate_spike.sidebar_sides). A region
   * the probe didn't see stays on the right, as the converter always did.
   */
  public static function sidebarSide(string $region, ?array $sides = NULL): string {
    $sides ??= (array) \Drupal::state()->get('ys_migrate_spike.sidebar_sides', []);
    // A region named for its side (sidebar_left) is on that side when the
    // probe didn't see it. Loop-bucket board (Michael, 2026-12-21,
    // call-left-sidebar): so is D7's first sidebar, which Drupal themes draw
    // on the left (mbb's undergraduate page). The probe only measures the
    // homepage and list pages, so an interior page's left sidebar went right.
    return ($sides[$region] ?? (in_array($region, ['sidebar_left', 'sidebar_first'], TRUE) ? 'left' : 'right')) === 'left' ? 'left' : 'right';
  }

  /**
   * The background color the live D7 homepage draws a block with as a full
   * width band, or NULL.
   *
   * Section rules board (Michael, 2026-12-03, colors), from the homepage
   * probe (state ys_migrate_spike.bands, keyed by the block's CSS id).
   */
  public static function bandColor(string $css_id, ?array $bands = NULL): ?string {
    $bands ??= (array) \Drupal::state()->get('ys_migrate_spike.bands', []);
    $color = $bands[$css_id] ?? NULL;
    return is_string($color) && $color !== '' ? $color : NULL;
  }

  /**
   *
   */
  public static function blockImageSide(string $module, string $delta): ?string {
    $db = self::db();
    static $has;
    $has ??= $db->schema()->fieldExists('block', 'css_class');
    if (!$has) {
      return NULL;
    }
    $class = (string) $db->query('SELECT css_class FROM {block} WHERE module = :m AND delta = :d AND theme = :t',
      [':m' => $module, ':d' => $delta, ':t' => (string) self::variable('theme_default')])->fetchField();
    return self::imageSideForClass($class);
  }

  /**
   * The image side a "feature-profile" class names, or NULL.
   */
  public static function imageSideForClass(string $class): ?string {
    if (!preg_match('/(?:^|\s)feature-profile(?:-(left|right))?(?:\s|$)/', $class, $m)) {
      return NULL;
    }
    return ($m[1] ?? '') === 'right' ? 'right' : 'left';
  }

  /**
   *
   */
  public static function customBlock(string $bid): ?object {
    $block = self::db()->query('SELECT info, body, format FROM {block_custom} WHERE bid = :b', [':b' => $bid])->fetchObject() ?: NULL;
    // Day round 15 (urban): a block in the PHP code format showed what its
    // code printed, never the code. The code isn't carried over.
    if ($block && (string) $block->format === 'php_code') {
      $block->php = TRUE;
      $block->body = static::withoutPhp((string) $block->body);
    }
    // Loop round 7 (wggc): a block that is only a D7 login link (a "Login"
    // button image linking to /user) came over as a homepage image link to
    // the YaleSites login. Same ruling as footer login links: dropped.
    if ($block && self::loginOnly((string) $block->body)) {
      return NULL;
    }
    return $block;
  }

  /**
   * Whether HTML is nothing but links to the D7 login (user, user/login, cas).
   */
  public static function loginOnly(string $html): bool {
    $login = '#<a\b[^>]*\bhref\s*=\s*["\'](?:https?://[^/"\']+)?/?(?:user(?:/login)?|cas)/?(?:\?[^"\']*)?["\'][^>]*>.*?</a>#is';
    if (!preg_match($login, $html)) {
      return FALSE;
    }
    $rest = preg_replace($login, '', $html);
    return trim(html_entity_decode(strip_tags((string) $rest), ENT_QUOTES | ENT_HTML5), " \t\n\r\0\x0B\xC2\xA0") === '' && !preg_match('/<(img|iframe|video)\b/i', (string) $rest);
  }

  /**
   * The tabs of a D7 Quick Tabs block, in tab order.
   *
   * Gap board (Michael, 2026-10-30, tabs-quicktabs). Each tab is one of:
   * a list (a view, or a views block), a custom block or a node (its HTML),
   * or something else (another Quick Tabs set, a callback).
   *
   * @return array[]|null
   *   Each: label, source (view, html or other), view (view-display) or
   *   html. NULL when the Quick Tabs set isn't in the database.
   */
  public static function quicktabsTabs(string $machine): ?array {
    $db = self::db();
    if (!$db->schema()->tableExists('quicktabs')) {
      return NULL;
    }
    $row = $db->query('SELECT title, tabs FROM {quicktabs} WHERE machine_name = :m', [':m' => $machine])->fetchObject();
    if (!$row) {
      return NULL;
    }
    $tabs = (array) (@unserialize((string) $row->tabs, ['allowed_classes' => FALSE]) ?: []);
    uasort($tabs, static fn($a, $b) => (int) ($a['weight'] ?? 0) <=> (int) ($b['weight'] ?? 0));
    $out = [];
    foreach ($tabs as $t) {
      $tab = ['label' => trim(strip_tags(html_entity_decode((string) ($t['title'] ?? ''), ENT_QUOTES | ENT_HTML5))), 'source' => 'other', 'detail' => (string) ($t['type'] ?? '')];
      $bid = (string) ($t['bid'] ?? '');
      if (($t['type'] ?? '') === 'view' && !empty($t['vid'])) {
        $tab += ['view' => $t['vid'] . '-' . ($t['display'] ?? 'default')];
        $tab['source'] = 'view';
      }
      elseif (($t['type'] ?? '') === 'block' && str_starts_with($bid, 'views_delta_')) {
        $tab += ['view' => self::viewDelta(substr($bid, strlen('views_delta_')))];
        $tab['source'] = 'view';
      }
      elseif (($t['type'] ?? '') === 'block' && preg_match('/^block_delta_(\d+)$/', $bid, $m) && ($custom = self::customBlock($m[1]))) {
        $tab += ['html' => (string) $custom->body];
        $tab['source'] = 'html';
      }
      elseif (($t['type'] ?? '') === 'node' && !empty($t['nid'])) {
        $body = $db->schema()->tableExists('field_data_body') ? $db->query("SELECT body_value FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND delta = 0", [':n' => $t['nid']])->fetchField() : FALSE;
        if ($body !== FALSE) {
          $tab += ['html' => (string) $body];
          $tab['source'] = 'html';
        }
      }
      $tab['detail'] = $bid !== '' ? $bid : $tab['detail'];
      $out[] = $tab;
    }
    return $out;
  }

  /**
   * D7 HTML with its PHP code removed (D7 ran it; only the HTML around it showed).
   */
  public static function withoutPhp(string $html): string {
    $html = preg_replace('/<\?php.*?(\?>|$)/s', '', $html);
    return trim($html);
  }

  /**
   * The Yale D7 homepage slideshows: the views block, its slide content type,
   * and the slide's image, caption and link fields (first one that exists).
   *
   * Holdout test: 8 of 13 homepages lost their hero. Only rotating_feature was
   * known; rotating_header_image (6 sites, newest first),
   * yale_rotating_feature and the "Feature" view of rotating_feature were not.
   */
  /**
   * Homepage features a D7 homepage node picks by reference (custom sites).
   *
   * Michael (chat, 2026-12-14, yale.edu): yale.edu's homepage is a home_page
   * node whose field_main_content points at a home_page_feature (photo,
   * label, heading, sentence, link). That feature is the homepage slide, so
   * the homepage-slide-text ruling makes it a Grand Hero. A custom-site rule:
   * only a site with this content type and these fields reaches it.
   */
  /**
   * Yale.edu inside pages: the fields a page picks its sections with.
   *
   * Michael (chat, 2026-12-14, yale.edu): custom-site rule. Only on a site
   * with yale.edu's field_page_callouts (sectionSite()); five other sites
   * share field_sidebar_content alone and keep the old rule.
   */
  public const SECTION_FIELDS = ['field_page_callouts', 'field_in_content_components', 'field_sidebar_content'];

  /**
   * Section types whose node title shows on the page as a heading.
   *
   * Live check (2026-12-14): related links and facts titles are visible
   * h2s; accordion, callout pair, card pair, text callout and sidebar
   * titles are admin labels the theme never prints.
   */
  public const SECTION_TITLED = ['related_links', 'related_links_wide', 'related_links_compact', 'yale_facts', 'bold_visual_callout'];

  public const FEATURE_REFS = [
    ['ref' => 'field_main_content', 'type' => 'home_page_feature', 'image' => 'field_image', 'caption' => 'body', 'link' => 'field_link', 'label' => 'field_context'],
  ];

  /**
   * The Fellowships family's homepage slides (funding, light, studyabroad).
   *
   * Michael (chat, 2026-12-15, funding.yale.edu): the homepage node's own
   * slider field leads. A slide's image title is its heading and its alt text
   * holds the sentence and a "Learn more" link, so the first slide is a Grand
   * Hero; the rest are dropped and listed for the owner. A slide with no
   * title and no link (light's photo credits) has no text of its own.
   *
   * @return array[]
   *   Each: title, fid, uri, caption, link, link_text, kind, image_leads.
   */
  public static function homeSliderSlides(int $nid): array {
    $db = self::db();
    if (!$nid || !$db->schema()->tableExists('field_data_field_slider_image') || !$db->schema()->tableExists('field_data_field_mission_title')) {
      return [];
    }
    $rows = $db->query("SELECT f.field_slider_image_fid AS fid, f.field_slider_image_alt AS alt, f.field_slider_image_title AS title, fm.uri FROM {field_data_field_slider_image} f
      LEFT JOIN {file_managed} fm ON fm.fid = f.field_slider_image_fid
      WHERE f.entity_type = 'node' AND f.entity_id = :n AND f.deleted = 0 ORDER BY f.delta", [':n' => $nid])->fetchAll(\PDO::FETCH_ASSOC);
    $slides = [];
    foreach ($rows as $r) {
      $slides[] = self::homeSlide((string) $r['title'], (string) $r['alt']) + ['fid' => $r['fid'], 'uri' => $r['uri']];
    }
    return $slides;
  }

  /**
   * One Fellowships-family slide's words from its image title and alt text.
   *
   * @return array
   *   title, caption, link, link_text, kind, image_leads.
   */
  public static function homeSlide(string $title, string $alt): array {
    $title = trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5));
    $link = $link_text = '';
    if (preg_match('#<a\s[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)</a>#is', $alt, $m)) {
      $link = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
      $link_text = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5));
      if ($link !== '' && !preg_match('#^([a-z][a-z0-9+.-]*:|/|\#)#i', $link)) {
        $link = '/' . $link;
      }
      $alt = str_replace($m[0], '', $alt);
    }
    // The alt text is a caption only when the slide has words of its own;
    // otherwise it is the image's description (light: "Photo by ...").
    $caption = $title !== '' || $link !== '' ? trim(html_entity_decode(strip_tags($alt), ENT_QUOTES | ENT_HTML5)) : '';
    return ['title' => $title, 'caption' => $caption, 'link' => $link, 'link_text' => $link_text, 'kind' => 'home_slider', 'image_leads' => TRUE];
  }

  /**
   * The Fellowships family's homepage panels, or NULL on any other site.
   *
   * Michael (chat, 2026-12-15, funding.yale.edu): below the banner, the
   * mission statement is its own gray section with D7's button, the three
   * icon columns are a three-column section, and the "paths" boxes are
   * Custom Cards. A custom-site rule: only a homepage node with these fields.
   *
   * @return array|null
   *   ['mission' => [title, body], 'columns' => [[title, subtitle, text,
   *   link]], 'cards' => [[nid, title, teaser, fid, alias]]].
   */
  public static function homePanels(int $nid): ?array {
    $db = self::db();
    if (!$nid || !$db->schema()->tableExists('field_data_field_mission_title') || !$db->schema()->tableExists('field_data_field_title_1')) {
      return NULL;
    }
    $value = static function (string $field, string $col = 'value') use ($db, $nid): string {
      if (!$db->schema()->tableExists("field_data_$field")) {
        return '';
      }
      return (string) $db->query("SELECT {$field}_$col FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField();
    };
    $mission = ['title' => $value('field_mission_title'), 'body' => $value('field_mission_body')];
    if (trim(strip_tags($mission['title'] . $mission['body'])) === '' && $value('field_title_1') === '') {
      return NULL;
    }
    $columns = [];
    foreach ([1, 2, 3] as $i) {
      $col = ['title' => $value("field_title_$i"), 'subtitle' => $value("field_sub_title_$i"), 'text' => $value("field_text_$i"), 'link' => $value("field_link_$i")];
      if (trim(implode('', $col)) !== '') {
        $columns[] = $col;
      }
    }
    $cards = [];
    foreach (['field_narrative_block', 'field_narrative_block_2', 'field_narrative_block_3', 'field_narrative_block_4'] as $f) {
      $ref = (int) $value($f, 'target_id');
      if (!$ref || isset($cards[$ref])) {
        continue;
      }
      $n = $db->query('SELECT nid, title FROM {node} WHERE nid = :n AND status = 1', [':n' => $ref])->fetchAssoc();
      if (!$n) {
        continue;
      }
      $get = static function (string $field, string $col = 'value') use ($db, $ref): string {
        return $db->schema()->tableExists("field_data_$field")
          ? (string) $db->query("SELECT {$field}_$col FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $ref])->fetchField()
          : '';
      };
      $alias = (string) $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$ref"])->fetchField();
      $fid = $get('field_narrative_image', 'fid');
      $uri = $fid !== '' ? (string) $db->query('SELECT uri FROM {file_managed} WHERE fid = :f', [':f' => $fid])->fetchField() : '';
      $src = str_starts_with($uri, 'public://') ? '/sites/default/files/' . implode('/', array_map('rawurlencode', explode('/', substr($uri, 9)))) : '';
      $cards[$ref] = ['nid' => $ref, 'title' => (string) $n['title'], 'teaser' => $get('field_short_teaser'), 'fid' => $fid, 'src' => $src, 'alias' => $alias !== '' ? "/$alias" : "/node/$ref"];
    }
    return ['mission' => $mission, 'columns' => $columns, 'cards' => array_values($cards)];
  }

  /**
   * The mission button and path boxes the live Fellowships homepage shows.
   *
   * The button lives in the D7 theme, not in a field, and the theme shows
   * the path boxes on some sites only (funding 4, light 1, studyabroad 0).
   *
   * @return array|null
   *   ['button' => ['href', 'title']|null, 'cards' => int], or NULL when
   *   the live page wasn't fetched.
   */
  public static function homeLive(?string $html): ?array {
    if ($html === NULL || $html === '') {
      return NULL;
    }
    $button = NULL;
    // The theme's one button-styled link (funding "Search Fellowships",
    // light "Learn More"); studyabroad has none.
    if (preg_match('#<a\s[^>]*href="([^"]+)"[^>]*>\s*<span class="btn[ "][^"]*">\s*([^<]+?)\s*<#is', $html, $m)) {
      $button = ['href' => html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5), 'title' => trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5))];
    }
    return ['button' => $button, 'cards' => substr_count($html, 'front_path_wrap')];
  }

  /**
   * The published features homepage node $nid picks, in its order.
   *
   * @return array[]
   *   Each: nid, title, fid, uri, caption, link, link_text, label, kind.
   */
  public static function referencedFeatures(int $nid): array {
    $db = self::db();
    $schema = $db->schema();
    foreach (self::FEATURE_REFS as $r) {
      if (!$schema->tableExists("field_data_{$r['ref']}") || !$schema->tableExists("field_data_{$r['image']}")) {
        continue;
      }
      $join = '';
      $cols = '';
      foreach (['caption' => [$r['caption'], ['_value' => 'caption']], 'link' => [$r['link'], ['_url' => 'link', '_title' => 'link_text']], 'label' => [$r['label'], ['_value' => 'label']]] as $alias => [$field, $outs]) {
        if ($schema->tableExists("field_data_$field")) {
          $join .= " LEFT JOIN {field_data_$field} $alias ON $alias.entity_id = n.nid AND $alias.entity_type = 'node' AND $alias.delta = 0";
          foreach ($outs as $suffix => $as) {
            $cols .= ", $alias.$field$suffix AS $as";
          }
        }
        else {
          foreach ($outs as $as) {
            $cols .= ", NULL AS $as";
          }
        }
      }
      $rows = $db->query("SELECT n.nid, n.title, img.{$r['image']}_fid AS fid, fm.uri$cols, :type AS kind
        FROM {field_data_{$r['ref']}} ref
        JOIN {node} n ON n.nid = ref.{$r['ref']}_target_id AND n.type = :type AND n.status = 1
        JOIN {field_data_{$r['image']}} img ON img.entity_id = n.nid AND img.entity_type = 'node' AND img.delta = 0
        LEFT JOIN {file_managed} fm ON fm.fid = img.{$r['image']}_fid
        $join
        WHERE ref.entity_type = 'node' AND ref.entity_id = :nid ORDER BY ref.delta", [':nid' => $nid, ':type' => $r['type']])->fetchAll(\PDO::FETCH_ASSOC);
      if ($rows) {
        return $rows;
      }
    }
    return [];
  }

  /**
   * The nodes homepage node $nid picks in its FEATURE_REFS field, in order.
   *
   * @return array[]
   *   Each: nid, type, title.
   */
  public static function referencedSections(int $nid): array {
    $db = self::db();
    $out = [];
    foreach (array_unique(array_column(self::FEATURE_REFS, 'ref')) as $ref) {
      if (!$db->schema()->tableExists("field_data_$ref")) {
        continue;
      }
      $out = array_merge($out, $db->query("SELECT n.nid, n.type, n.title FROM {field_data_$ref} r
        JOIN {node} n ON n.nid = r.{$ref}_target_id AND n.status = 1
        WHERE r.entity_type = 'node' AND r.entity_id = :nid ORDER BY r.delta", [':nid' => $nid])->fetchAll(\PDO::FETCH_ASSOC));
    }
    return $out;
  }

  /**
   * The stories a yale.edu "explore_news" node lists: the lead story first.
   *
   * Michael (chat, 2026-12-14, yale.edu): the homepage's "The latest from
   * Yale News" isn't a feed; an editor picks a lead story (image, link,
   * date) and a list of headlines (a field collection of link and date).
   *
   * @return array[]
   *   Each: title, url, date (Y-m-d), fid, alt, lead (bool).
   */
  public static function newsStories(int $nid): array {
    $db = self::db();
    $schema = $db->schema();
    $out = [];
    if ($schema->tableExists('field_data_field_hero_link')) {
      $lead = $db->query("SELECT l.field_hero_link_url AS url, l.field_hero_link_title AS title, d.field_hero_date_value AS date,
          i.field_hero_image_fid AS fid, i.field_hero_image_alt AS alt
        FROM {field_data_field_hero_link} l
        LEFT JOIN {field_data_field_hero_date} d ON d.entity_id = l.entity_id AND d.entity_type = 'node' AND d.delta = 0
        LEFT JOIN {field_data_field_hero_image} i ON i.entity_id = l.entity_id AND i.entity_type = 'node' AND i.delta = 0
        WHERE l.entity_type = 'node' AND l.entity_id = :n AND l.delta = 0", [':n' => $nid])->fetchAssoc();
      if ($lead && trim((string) $lead['url']) !== '') {
        $out[] = ['lead' => TRUE] + $lead;
      }
    }
    if ($schema->tableExists('field_data_field_news_links') && $schema->tableExists('field_data_field_news_link')) {
      $date_join = $schema->tableExists('field_data_field_news_date')
        ? "LEFT JOIN {field_data_field_news_date} d ON d.entity_id = l.entity_id AND d.entity_type = 'field_collection_item' AND d.delta = 0"
        : '';
      $date_col = $date_join !== '' ? 'd.field_news_date_value' : 'NULL';
      foreach ($db->query("SELECT l.field_news_link_url AS url, l.field_news_link_title AS title, $date_col AS date
        FROM {field_data_field_news_links} r
        JOIN {field_data_field_news_link} l ON l.entity_id = r.field_news_links_value AND l.entity_type = 'field_collection_item' AND l.delta = 0
        $date_join
        WHERE r.entity_type = 'node' AND r.entity_id = :n ORDER BY r.delta", [':n' => $nid])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        if (trim((string) $row['url']) !== '') {
          $out[] = ['lead' => FALSE, 'fid' => NULL, 'alt' => ''] + $row;
        }
      }
    }
    foreach ($out as $i => $s) {
      $out[$i]['title'] = trim(html_entity_decode(strip_tags((string) $s['title']), ENT_QUOTES | ENT_HTML5));
      $out[$i]['date'] = $s['date'] ? substr((string) $s['date'], 0, 10) : NULL;
    }
    return $out;
  }

  /**
   * A yale.edu "single_image_callout" (photo beside a label, heading, text, links).
   *
   * Michael (chat, 2026-12-14, yale.edu homepage "Making a difference for
   * America").
   *
   * @return array|null
   *   title, label, text (HTML), fid, alt, width, height, links
   *   ([[href, title]]), or NULL.
   */
  public static function imageCallout(int $nid): ?array {
    $db = self::db();
    $schema = $db->schema();
    $one = static function (string $field, string $cols) use ($db, $schema, $nid): ?array {
      if (!$schema->tableExists("field_data_$field")) {
        return NULL;
      }
      return $db->query("SELECT $cols FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND delta = 0", [':n' => $nid])->fetchAssoc() ?: NULL;
    };
    $title = (string) $db->query('SELECT title FROM {node} WHERE nid = :n', [':n' => $nid])->fetchField();
    $image = $one('field_image', 'field_image_fid AS fid, field_image_alt AS alt, field_image_width AS width, field_image_height AS height');
    if ($title === '' || !$image) {
      return NULL;
    }
    $links = [];
    foreach (['field_link', 'field_secondary_link'] as $f) {
      $l = $one($f, "{$f}_url AS href, {$f}_title AS title");
      if ($l && trim((string) $l['href']) !== '') {
        $links[] = ['href' => trim((string) $l['href']), 'title' => trim((string) $l['title'])];
      }
    }
    $body = $one('body', 'body_value AS v');
    $label = $one('field_context', 'field_context_value AS v');
    return [
      'title' => $title,
      'label' => trim(strip_tags((string) ($label['v'] ?? ''))),
      'text' => trim((string) ($body['v'] ?? '')),
      'links' => $links,
    ] + $image;
  }

  /**
   * Whether the D7 site picks page sections the yale.edu way.
   */
  public static function sectionSite(): bool {
    static $site = NULL;
    return $site ??= self::db()->schema()->tableExists('field_data_field_page_callouts');
  }

  /**
   * The D7 person a yale.edu section stands for, or NULL.
   *
   * @return array|null
   *   person (D7 nid), title, other_links (titles of its other links).
   */
  public static function sectionPerson(int $nid): ?array {
    $db = self::db();
    $node = $db->query('SELECT type, title FROM {node} WHERE nid = :n', [':n' => $nid])->fetchAssoc();
    if (!$node) {
      return NULL;
    }
    if ($node['type'] === 'person') {
      return ['person' => $nid, 'title' => (string) $node['title'], 'position' => '', 'bio_link' => '', 'fid' => '', 'other_links' => []];
    }
    if ($node['type'] !== 'related_links' || !$db->schema()->tableExists('field_data_field_links')) {
      return NULL;
    }
    $person = NULL;
    $bio_link = '';
    $other = [];
    foreach ($db->query("SELECT field_links_url AS href, field_links_title AS title FROM {field_data_field_links} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid]) as $l) {
      $path = trim((string) preg_replace('#^https?://(www\.)?yale\.edu(?=/|$)#i', '', trim((string) $l->href)), '/');
      $target = NULL;
      if ($person === NULL && preg_match('/biograph/i', (string) $l->title) && $path !== '' && !preg_match('#^https?:#', $path)) {
        $source = (string) $db->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC LIMIT 1', [':a' => $path])->fetchField();
        $source = $source !== '' ? $source : $path;
        if (preg_match('#^node/(\d+)$#', $source, $m) && $db->query('SELECT type FROM {node} WHERE nid = :n', [':n' => (int) $m[1]])->fetchField() === 'person') {
          $target = (int) $m[1];
        }
      }
      if ($target !== NULL) {
        $person = $target;
      }
      elseif ($bio_link === '' && preg_match('/biograph/i', (string) $l->title)) {
        $bio_link = trim((string) $l->href);
        if ($bio_link !== '' && !preg_match('#^https?://#i', $bio_link)) {
          $bio_link = 'https://www.yale.edu/' . ltrim($bio_link, '/');
        }
      }
      else {
        $other[] = trim((string) $l->title);
      }
    }
    if ($person === NULL && $bio_link === '') {
      return NULL;
    }
    // The bold line under the name is their position.
    $body = (string) $db->query("SELECT body_value FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $nid])->fetchField();
    $fid = $db->schema()->tableExists('field_data_field_image') ? (string) $db->query("SELECT field_image_fid FROM {field_data_field_image} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 AND delta = 0", [':n' => $nid])->fetchField() : '';
    return [
      'person' => $person,
      'title' => trim(html_entity_decode((string) $node['title'], ENT_QUOTES | ENT_HTML5)),
      'position' => trim(html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5)),
      'bio_link' => $bio_link,
      'fid' => $fid,
      'other_links' => $other,
    ];
  }

  /**
   * A yale.edu section node: what its block needs.
   *
   * @return array|null
   *   type, title, body, footnote, color, image (fid, alt) or NULL, link
   *   (href, title) or NULL, links (href, title each), items (a field
   *   collection's items: title, text, number, label, context, href, fid,
   *   alt). NULL when the node is gone.
   */
  public static function sectionComponent(int $nid): ?array {
    $db = self::db();
    $schema = $db->schema();
    $node = $db->query('SELECT type, title FROM {node} WHERE nid = :n', [':n' => $nid])->fetchAssoc();
    if (!$node) {
      return NULL;
    }
    $rows = static function (string $field, string $cols, int $id, string $entity = 'node') use ($db, $schema): array {
      if (!$schema->tableExists("field_data_$field")) {
        return [];
      }
      return $db->query("SELECT $cols FROM {field_data_$field} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':e' => $entity, ':n' => $id])->fetchAll(\PDO::FETCH_ASSOC);
    };
    $value = static fn(string $field, int $id, string $entity = 'node'): string => trim((string) ($rows($field, "{$field}_value AS v", $id, $entity)[0]['v'] ?? ''));
    $image = static function (int $id, string $entity = 'node') use ($rows): ?array {
      $i = $rows('field_image', 'field_image_fid AS fid, field_image_alt AS alt', $id, $entity)[0] ?? NULL;
      return $i ? ['fid' => (string) $i['fid'], 'alt' => (string) $i['alt']] : NULL;
    };
    $links = [];
    foreach (['field_links', 'field_links_compact'] as $f) {
      foreach ($rows($f, "{$f}_url AS href, {$f}_title AS title", $nid) as $l) {
        if (trim((string) $l['href']) !== '') {
          $links[] = ['href' => trim((string) $l['href']), 'title' => trim((string) $l['title'])];
        }
      }
    }
    $link = $rows('field_link', 'field_link_url AS href, field_link_title AS title', $nid)[0] ?? NULL;
    $items = [];
    foreach (['field_facts', 'field_callout', 'field_card', 'field_pane'] as $f) {
      foreach ($rows($f, "{$f}_value AS id", $nid) as $r) {
        $id = (int) $r['id'];
        $items[] = [
          'title' => $value('field_title', $id, 'field_collection_item'),
          'text' => $value('field_description', $id, 'field_collection_item'),
          'number' => $value('field_number', $id, 'field_collection_item'),
          'label' => $value('field_label', $id, 'field_collection_item'),
          'context' => $value('field_context', $id, 'field_collection_item'),
          'href' => $value('field_link_url', $id, 'field_collection_item'),
        ] + ($image($id, 'field_collection_item') ?? ['fid' => '', 'alt' => '']);
      }
    }
    return [
      'type' => (string) $node['type'],
      'title' => trim((string) $node['title']),
      'body' => $value('body', $nid),
      'footnote' => $value('field_footnote', $nid),
      'color' => $value('field_color', $nid),
      'image' => $image($nid),
      'link' => $link && trim((string) $link['href']) !== '' ? ['href' => trim((string) $link['href']), 'title' => trim((string) $link['title'])] : NULL,
      'links' => $links,
      'items' => $items,
    ];
  }

  /**
   * Yale.edu's "A closer look for the curious" grid: which tiles come over.
   *
   * Michael (chat, 2026-12-14, yale.edu): live D7 draws 9 explore_yale_item
   * tiles at random from about 126 (with a topic filter and a shuffle). A
   * YaleSites Tiles block is fixed, so it takes 9: the newest of each topic
   * in turn (Places, Discoveries, Academics...), so the mix of topics stays.
   * Only when the views block explore_yale-block is placed (yale.edu).
   *
   * @return array[]
   *   Each: nid, title, label, text, fid, alt, href, link_text, topic.
   */
  public static function exploreTiles(int $count = 9): array {
    $db = self::db();
    $schema = $db->schema();
    $theme = (string) self::variable('theme_default');
    $placed = $db->query("SELECT 1 FROM {block} WHERE theme = :t AND status = 1 AND module = 'views' AND delta = 'explore_yale-block'", [':t' => $theme])->fetchField();
    foreach (['field_data_field_image', 'field_data_field_link', 'field_data_field_topic', 'taxonomy_term_data'] as $t) {
      if (!$schema->tableExists($t)) {
        return [];
      }
    }
    if (!$placed) {
      return [];
    }
    $body = $schema->tableExists('field_data_body') ? "LEFT JOIN {field_data_body} b ON b.entity_id = n.nid AND b.entity_type = 'node' AND b.bundle = 'explore_yale_item' AND b.delta = 0" : '';
    $label = $schema->tableExists('field_data_field_context') ? "LEFT JOIN {field_data_field_context} c ON c.entity_id = n.nid AND c.entity_type = 'node' AND c.bundle = 'explore_yale_item' AND c.delta = 0" : '';
    $rows = $db->query("SELECT n.nid, n.title, " . ($label ? 'c.field_context_value' : 'NULL') . " AS label, " . ($body ? 'b.body_value' : 'NULL') . " AS text,
        i.field_image_fid AS fid, i.field_image_alt AS alt, l.field_link_url AS href, l.field_link_title AS link_text, t.name AS topic
      FROM {node} n
      JOIN {field_data_field_image} i ON i.entity_id = n.nid AND i.entity_type = 'node' AND i.bundle = 'explore_yale_item' AND i.delta = 0
      JOIN {field_data_field_link} l ON l.entity_id = n.nid AND l.entity_type = 'node' AND l.bundle = 'explore_yale_item' AND l.delta = 0
      LEFT JOIN {field_data_field_topic} tp ON tp.entity_id = n.nid AND tp.entity_type = 'node' AND tp.delta = 0
      LEFT JOIN {taxonomy_term_data} t ON t.tid = tp.field_topic_tid
      $body $label
      WHERE n.type = 'explore_yale_item' AND n.status = 1 ORDER BY n.changed DESC, n.nid DESC")->fetchAll(\PDO::FETCH_ASSOC);
    return self::roundRobin($rows, $count);
  }

  /**
   * Up to $count rows, the first of each topic in turn (rows newest first).
   *
   * Topics take turns in the order their newest row appears.
   */
  public static function roundRobin(array $rows, int $count): array {
    $by = [];
    foreach ($rows as $r) {
      $by[(string) ($r['topic'] ?? '')][] = $r;
    }
    $out = [];
    while (count($out) < $count && $by) {
      foreach (array_keys($by) as $topic) {
        if (count($out) >= $count) {
          break;
        }
        $out[] = array_shift($by[$topic]);
        if (!$by[$topic]) {
          unset($by[$topic]);
        }
      }
    }
    return $out;
  }

  public const SLIDESHOWS = [
    ['deltas' => ['rotating_feature-%', 'Feature-%', 'home_page_rotating_feature-%'], 'type' => 'rotating_feature', 'image' => ['field_feature_image', 'field_feature_background_image'], 'caption' => ['field_caption'], 'link' => ['field_related_story_url', 'field_related_content_url'], 'order' => 'ASC'],
    ['deltas' => ['yale_rotating_feature-%'], 'type' => 'yale_rotating_feature', 'image' => ['field_yrf_feature_image'], 'caption' => ['field_yrf_caption'], 'link' => ['field_yrf_related_story_url'], 'order' => 'ASC'],
    ['deltas' => ['rotating_header_image-%'], 'type' => 'rotating_header_image', 'image' => ['field_header_image'], 'caption' => [], 'link' => [], 'order' => 'DESC'],
    // Hub feedback (2026-10-28, Yale-Smithsonian): the Slick "Feature
    // Carousel" view of feature_carousel nodes is a homepage slideshow too.
    ['deltas' => ['feature_carousel-%'], 'type' => 'feature_carousel', 'image' => ['field_carousel_image'], 'caption' => ['field_caption'], 'link' => ['field_related_story_url'], 'order' => 'ASC'],
  ];

  /**
   * A D7 view display's options, with the default display's filling gaps.
   *
   * Views keeps a section (sorts, relationships, pager) on the display only
   * when the display overrides it; otherwise the default display's applies.
   */
  public static function viewMergedOptions(string $view_delta): array {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $db = self::db();
    if (!$db->schema()->tableExists('views_display')) {
      return [];
    }
    $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    $own = isset($rows[$display]) ? (@unserialize((string) $rows[$display], ['allowed_classes' => FALSE]) ?: []) : [];
    $default = isset($rows['default']) ? (@unserialize((string) $rows['default'], ['allowed_classes' => FALSE]) ?: []) : [];
    return $own + $default;
  }

  /**
   * The hand-sorted queue a D7 view orders by, or NULL.
   *
   * Loop round 3 (Nursing): the homepage carousel lists only the slides in
   * its "feature_carousel" queue, in the queue's order (a nodequeue sort on a
   * required queue relationship), six at a time. Read oldest first, the
   * banner led with a 2016 slide that was no longer in the queue.
   *
   * @return array|null
   *   ['names' => queue machine names, 'qids' => queue ids, 'order' =>
   *   'ASC'|'DESC', 'limit' => int|null].
   */
  public static function queueOrder(array $options): ?array {
    $sort = NULL;
    foreach ((array) ($options['sorts'] ?? []) as $s) {
      if (($s['table'] ?? '') === 'nodequeue_nodes' && ($s['field'] ?? '') === 'position') {
        $sort = $s;
        break;
      }
    }
    if (!$sort) {
      return NULL;
    }
    $names = $qids = [];
    foreach ((array) ($options['relationships'] ?? []) as $rel) {
      if (($rel['field'] ?? '') === 'nodequeue_rel') {
        $names = array_merge($names, array_values(array_filter(array_map('strval', (array) ($rel['names'] ?? [])))));
        $qids = array_merge($qids, array_values(array_filter(array_map('intval', (array) ($rel['qids'] ?? [])))));
      }
    }
    if (!$names && !$qids) {
      return NULL;
    }
    $pager = (array) ($options['pager'] ?? []);
    $per = (int) ($pager['options']['items_per_page'] ?? 0);
    return [
      'names' => $names,
      'qids' => $qids,
      'order' => strtoupper((string) ($sort['order'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC',
      'limit' => in_array($pager['type'] ?? '', ['some', 'full', 'mini'], TRUE) && $per > 0 ? $per : NULL,
    ];
  }

  /**
   * Puts the slide whose file is $file (a basename) first; order otherwise kept.
   */
  public static function slideFirst(array $slides, ?string $file): array {
    if ($file === NULL || $file === '') {
      return $slides;
    }
    foreach ($slides as $i => $slide) {
      if (rawurldecode(basename((string) ($slide['uri'] ?? ''))) === $file) {
        unset($slides[$i]);
        array_unshift($slides, $slide);
        return array_values($slides);
      }
    }
    return $slides;
  }

  /**
   * The file name of the first image (img or CSS background) in a live block.
   */
  public static function liveFirstImage(int $nid, string $css_id): ?string {
    self::liveBlockIds($nid);
    return self::firstImageIn(self::$liveHtml[$nid] ?? NULL, $css_id);
  }

  /**
   * The first image file name inside element $css_id of $html, or NULL.
   */
  public static function firstImageIn(?string $html, string $css_id): ?string {
    if ($html === NULL || ($start = strpos($html, 'id="' . $css_id . '"')) === FALSE) {
      return NULL;
    }
    $chunk = substr($html, $start, 60000);
    if (!preg_match('#(?:<img\b[^>]*\bsrc="([^"]+)"|url\([\'"]?([^\'")]+))#i', $chunk, $m)) {
      return NULL;
    }
    $src = html_entity_decode($m[1] !== '' ? $m[1] : $m[2]);
    return rawurldecode(basename((string) parse_url($src, PHP_URL_PATH)));
  }

  /**
   * Which slideshow a D7 views block delta is, or NULL.
   */
  public static function slideshowFor(string $delta): ?array {
    // Hub feedback (2026-12-03, archaeology): a views block whose name runs
    // past 32 characters is stored under its md5 hash
    // ("home_page_rotating_feature-block"), so the homepage lost its banner.
    $delta = self::viewDelta($delta);
    foreach (self::SLIDESHOWS as $show) {
      foreach ($show['deltas'] as $pattern) {
        if (preg_match('#^' . str_replace('%', '.*', preg_quote($pattern, '#')) . '$#', $delta)) {
          return $show;
        }
      }
    }
    return NULL;
  }

  /**
   * A node's place (1, 2, ...) among the D7 main menu's top-level pages.
   *
   * Loop board call-inner-page-banners (Michael, 2026-12-22, top-level
   * section pages): NULL when the node isn't a visible top-level main menu
   * link.
   */
  public static function topMenuIndex(int $nid): ?int {
    $db = self::db();
    $menu = (string) (self::variable('menu_main_links_source') ?: 'main-menu');
    $paths = $db->query("SELECT link_path FROM {menu_links} WHERE menu_name = :m AND plid = 0 AND hidden = 0 AND link_path LIKE 'node/%' ORDER BY weight, link_title, mlid", [':m' => $menu])->fetchCol();
    $at = array_search("node/$nid", $paths, TRUE);
    return $at === FALSE ? NULL : $at + 1;
  }

  /**
   * The published slides of the first slideshow the D7 front page shows.
   *
   * In the D7 view's order (rotating_header_image: newest first, the others
   * oldest first). A slideshow placed on the front page with no published
   * slides shows nothing, so the next one counts (infantandchild had both).
   *
   * @return array[]
   *   Each: title, fid, link, caption.
   */
  public static function homepageSlides(int $nid = 0, string $type = 'page'): array {
    $db = self::db();
    // Michael (chat, 2026-12-14, yale.edu): a homepage node that picks a
    // feature by reference leads with that feature (FEATURE_REFS).
    if ($nid && ($features = self::referencedFeatures($nid))) {
      return $features;
    }
    // Michael (chat, 2026-12-15, funding.yale.edu): the Fellowships family's
    // homepage node carries its own slider.
    if ($nid && ($own = self::homeSliderSlides($nid))) {
      return $own;
    }
    // Round 10 (changlab): a slideshow node that is the homepage leads with
    // its own first image.
    if ($nid && $type === 'slideshow' && $db->schema()->tableExists('field_data_field_slideshow_image')) {
      $own = $db->query("SELECT n.title, f.field_slideshow_image_fid AS fid, fm.uri, f.field_slideshow_image_title AS caption, NULL AS link FROM {node} n
        JOIN {field_data_field_slideshow_image} f ON f.entity_id = n.nid AND f.entity_type = 'node'
        LEFT JOIN {file_managed} fm ON fm.fid = f.field_slideshow_image_fid
        WHERE n.nid = :n ORDER BY f.delta", [':n' => $nid])->fetchAll(\PDO::FETCH_ASSOC);
      if ($own) {
        return $own;
      }
    }
    $theme = (string) self::variable('theme_default');
    if ($nid) {
      $regions = $db->query('SELECT DISTINCT region FROM {block} WHERE theme = :t AND status = 1', [':t' => $theme])->fetchCol();
      $blocks = $regions ? self::blocksOn($nid, $type, $regions, TRUE) : [];
    }
    else {
      $blocks = $db->query("SELECT module, delta FROM {block} WHERE theme = :t AND status = 1 AND module = 'views'", [':t' => $theme])->fetchAll();
    }
    $first = static function (array $fields) use ($db): ?string {
      foreach ($fields as $f) {
        if ($db->schema()->tableExists("field_data_$f")) {
          return $f;
        }
      }
      return NULL;
    };
    foreach ($blocks as $b) {
      if ($b->module !== 'views' || !($show = self::slideshowFor((string) $b->delta)) || !($image = $first($show['image']))) {
        continue;
      }
      // Loop round 5 (wgss): a slideshow placed on the homepage that live D7
      // doesn't draw there (its view shows nothing) is no banner.
      if ($nid && !HtmlToLayoutBuilder::liveShowsBlock(self::liveBlockIds($nid), self::blockCssId('views', (string) $b->delta))) {
        continue;
      }
      $join = $cols = '';
      foreach (['caption' => '_value', 'link' => '_url'] as $key => $suffix) {
        if ($f = $first($show[$key])) {
          $join .= " LEFT JOIN {field_data_$f} $key ON $key.entity_id = n.nid AND $key.entity_type = 'node'";
          $cols .= ", $key.$f$suffix AS $key";
          // Gap board (homepage-slide-text): the link's own text, if any.
          $cols .= $key === 'link' ? ", link.{$f}_title AS link_text" : '';
        }
        else {
          $cols .= ", NULL AS $key" . ($key === 'link' ? ', NULL AS link_text' : '');
        }
      }
      $cols .= ", '" . $show['type'] . "' AS kind";
      // Loop round 3 (Nursing): a carousel sorted by a hand-sorted queue
      // shows only the queue's slides, in its order (queueOrder()).
      $queue = $db->schema()->tableExists('nodequeue_nodes') ? self::queueOrder(self::viewMergedOptions((string) $b->delta)) : NULL;
      if ($queue) {
        $qids = array_merge($queue['qids'], $queue['names'] ? array_map('intval', $db->query('SELECT qid FROM {nodequeue_queue} WHERE name IN (:n[])', [':n[]' => $queue['names']])->fetchCol()) : []);
        $slides = $qids ? $db->query("SELECT n.title, f.{$image}_fid AS fid, fm.uri$cols FROM {node} n
          JOIN {nodequeue_nodes} nq ON nq.nid = n.nid AND nq.qid IN (:q[])
          JOIN {field_data_$image} f ON f.entity_id = n.nid AND f.entity_type = 'node' AND f.delta = 0
          LEFT JOIN {file_managed} fm ON fm.fid = f.{$image}_fid
          $join WHERE n.type = :type AND n.status = 1 ORDER BY nq.position {$queue['order']}, n.nid ASC" . ($queue['limit'] ? ' LIMIT ' . (int) $queue['limit'] : ''),
          [':type' => $show['type'], ':q[]' => $qids])->fetchAll(\PDO::FETCH_ASSOC) : [];
      }
      else {
        $slides = $db->query("SELECT n.title, f.{$image}_fid AS fid, fm.uri$cols FROM {node} n
          JOIN {field_data_$image} f ON f.entity_id = n.nid AND f.entity_type = 'node' AND f.delta = 0
          LEFT JOIN {file_managed} fm ON fm.fid = f.{$image}_fid
          $join WHERE n.type = :type AND n.status = 1 ORDER BY n.created {$show['order']}, n.nid {$show['order']}",
          [':type' => $show['type']])->fetchAll(\PDO::FETCH_ASSOC);
      }
      if ($slides) {
        // Round 1: the slide live D7 shows first leads (cbic's newest slide
        // was a text logo; the page opened on an instrument photo).
        $first = $nid ? self::liveFirstImage($nid, self::blockCssId('views', (string) $b->delta)) : NULL;
        return self::slideFirst($slides, $first);
      }
    }
    return [];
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
      // Dec 7 second pass (Michael, yalesite170 /people): no Home link in
      // any migrated menu; the site title links home.
      if (self::isFrontPath((string) $r->link_path)) {
        continue;
      }
      $alias = $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => $r->link_path])->fetchField();
      $href = preg_match('#^(https?:|mailto:)#', $r->link_path) ? $r->link_path : '/' . ($alias ?: ($r->link_path === '<front>' ? '' : $r->link_path));
      $links[] = ['title' => $r->link_title, 'href' => $href];
    }
    return ['title' => $title, 'links' => $links, 'root_mlid' => $root_mlid ?? NULL];
  }

  /**
   * The D7 paths that are the front page: <front>, '', home, the front node
   * path and its aliases (Dec 7 second pass, Michael: no Home menu links).
   *
   * @return string[]
   *   Paths without a leading slash.
   */
  public static function frontPaths(): array {
    static $paths = NULL;
    if ($paths !== NULL) {
      return $paths;
    }
    $paths = ['<front>', '', 'home', 'node'];
    try {
      $front = trim((string) self::variable('site_frontpage'), '/');
      if ($front !== '') {
        $paths[] = $front;
        array_push($paths, ...self::db()->query('SELECT alias FROM {url_alias} WHERE source = :s', [':s' => $front])->fetchCol());
      }
    }
    catch (\Throwable) {
    }
    return $paths = array_values(array_unique(array_map('strtolower', $paths)));
  }

  /**
   * Whether a Display Suite layout shows the title right before a field.
   *
   * Loop board (Michael, 2026-12-21, call-home-cards-heading): Nursing's
   * homepage layout draws the node title ("Academic Programs") as the
   * heading of the program cards that follow it.
   *
   * @param array $settings
   *   The ds_layout_settings row's settings.
   */
  public static function dsTitleBefore(array $settings, string $field): bool {
    foreach ((array) ($settings['regions'] ?? []) as $fields) {
      $fields = array_values((array) $fields);
      $at = array_search($field, $fields, TRUE);
      if ($at !== FALSE && $at > 0 && $fields[$at - 1] === 'title') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * DsTitleBefore() for a D7 node type's full (or default) layout.
   */
  public static function dsTitleBeforeField(string $type, string $field): bool {
    try {
      $db = self::db();
      if (!$db->schema()->tableExists('ds_layout_settings')) {
        return FALSE;
      }
      foreach (['full', 'default'] as $mode) {
        $raw = $db->query('SELECT settings FROM {ds_layout_settings} WHERE id = :id', [':id' => "node|$type|$mode"])->fetchField();
        if ($raw !== FALSE) {
          return self::dsTitleBefore((array) @unserialize((string) $raw, ['allowed_classes' => FALSE]), $field);
        }
      }
    }
    catch (\Exception) {
    }
    return FALSE;
  }

  /**
   * Whether a D7 menu link path (or a URL on no host) is the front page.
   */
  public static function isFrontPath(string $path, ?array $front = NULL): bool {
    $path = strtolower(trim(preg_replace('#[?\#].*$#', '', $path)));
    if (preg_match('#^(https?:)?//#', $path)) {
      return FALSE;
    }
    return in_array(trim($path, '/'), $front ?? self::frontPaths(), TRUE);
  }

  /**
   * Which YaleSites list block a D7 view block stands for, or NULL.
   *
   * Queue ruling (POC round 2): news lists become Post Lists, event lists
   * Event Lists. "Reflections" and blogs migrate as posts.
   */
  public static function listKindFor(string $view_delta): ?string {
    $view_delta = self::viewDelta($view_delta);
    $kind = self::listBlockFor($view_delta);
    if ($kind === NULL) {
      // Hub feedback (2026-10-27, Title IX): a view of a person type that
      // became profiles is a profile list, whatever the view is called.
      // Batch-3 hub (2026-11-01, Global Justice /people): a view with no type
      // filter, only "People type is Director", lists the type that has that
      // field, or D7 accounts; those became profiles too.
      try {
        $types = self::viewDisplayTypes($view_delta) ?: self::viewFilterBundles($view_delta);
      }
      catch (\Exception) {
        return NULL;
      }
      $map = (array) \Drupal::state()->get('ys_migrate_spike.type_map', []);
      if (self::listsPeople($types, $map)) {
        return 'profiles';
      }
      // Demo board (Michael, Dec 8, Chubb "Fall 2026 Chubb Fellow"): a view
      // of a type that became posts (fellows) is a post list, whatever the
      // view is called.
      if (self::typesArePosts($types, $map)) {
        return 'post_list';
      }
      // Loop round 6 (psychology /events): a view of an event-like type that
      // became events (talks) is an event list, whatever the view is called.
      return self::typesAreEvents($types, $map) ? 'event_list' : NULL;
    }
    try {
      $types = self::viewDisplayTypes($view_delta);
    }
    catch (\Exception) {
      return $kind;
    }
    return self::kindMatchesTypes($kind, $types) ? $kind : NULL;
  }

  /**
   * How a D7 list display shows its items, beyond its type filter.
   *
   * Demo board (Michael, Dec 8, Chubb's Fellows pages): field filters (a
   * "current fellow" checkbox and its opposite), a name order, year groups
   * and a fixed item count.
   *
   * @param array $opts
   *   The display's options over the default display's.
   *
   * @return array
   *   field_filters (each field, column, values, not), order_field ('' or
   *   'title' or a D7 field name), group_field and group_label, limit.
   */
  public static function viewListShape(array $opts): array {
    $filters = [];
    foreach ((array) ($opts['filters'] ?? []) as $f) {
      $table = (string) ($f['table'] ?? '');
      $value = $f['value'] ?? NULL;
      if (!str_starts_with($table, 'field_data_') || !is_array($value) || !$value || array_key_exists('min', $value) || array_key_exists('max', $value) || !empty($f['exposed'])) {
        continue;
      }
      $field = substr($table, strlen('field_data_'));
      $column = preg_replace('/^' . preg_quote($field, '/') . '_/', '', (string) ($f['field'] ?? ''));
      if (!preg_match('/^field_[a-z0-9_]+$/', $field) || !in_array($column, ['value', 'tid'], TRUE)) {
        continue;
      }
      $filters[] = ['field' => $field, 'column' => $column, 'values' => array_map('strval', array_keys($value)), 'not' => in_array(strtolower((string) ($f['operator'] ?? '')), ['not', 'not in', '!='], TRUE)];
    }
    $order = '';
    foreach ((array) ($opts['sorts'] ?? []) as $sort) {
      $field = (string) ($sort['field'] ?? '');
      if (strtoupper((string) ($sort['order'] ?? 'ASC')) === 'ASC') {
        if ($field === 'title') {
          $order = 'title';
        }
        elseif (preg_match('/^(field_[a-z0-9_]*last_?name)_value$/', $field, $m)) {
          $order = $m[1];
        }
      }
      break;
    }
    $group = '';
    $first = ((array) ($opts['style_options']['grouping'] ?? []))[0] ?? NULL;
    if (is_array($first) && preg_match('/^field_[a-z0-9_]+$/', (string) ($first['field'] ?? ''))) {
      $group = (string) $first['field'];
    }
    $pager = (array) ($opts['pager'] ?? []);
    $limit = ($pager['type'] ?? '') === 'some' ? (int) ($pager['options']['items_per_page'] ?? 0) : 0;
    return [
      'field_filters' => $filters,
      'order_field' => $order,
      'group_field' => $group,
      'group_label' => $group !== '' ? (preg_match('/year|date/', $group) ? 'year' : str_replace('_', ' ', preg_replace('/^field_/', '', $group))) : '',
      'limit' => $limit,
    ];
  }

  /**
   * The items that pass a D7 display's field filters.
   *
   * @param object[] $items
   *   D7 node rows (nid, title).
   */
  public static function applyViewFieldFilters(array $items, array $filters): array {
    $db = self::db();
    foreach ($filters as $f) {
      $table = "field_data_{$f['field']}";
      $col = "{$f['field']}_{$f['column']}";
      if (!$db->schema()->tableExists($table) || !$db->schema()->fieldExists($table, $col)) {
        continue;
      }
      $hit = array_map('intval', $db->query("SELECT DISTINCT entity_id FROM {{$table}} WHERE entity_type = 'node' AND deleted = 0 AND $col IN (:v[])", [':v[]' => $f['values']])->fetchCol());
      $items = array_values(array_filter($items, static fn($it) => in_array((int) $it->nid, $hit, TRUE) !== $f['not']));
    }
    return $items;
  }

  /**
   * A D7 list sorted by name or grouped by a field, as linked HTML.
   *
   * @param object[] $items
   *   D7 node rows (nid, title).
   * @param array $shape
   *   From viewListShape().
   * @param callable $url
   *   D7 nid => the item's YaleSites URL, or NULL when it didn't come over.
   *
   * @return array{html: string, count: int}
   */
  public static function staticListHtml(array $items, array $shape, callable $url): array {
    $db = self::db();
    $value = static function (string $field, int $nid) use ($db): string {
      if (!preg_match('/^field_[a-z0-9_]+$/', $field) || !$db->schema()->tableExists("field_data_$field") || !$db->schema()->fieldExists("field_data_$field", "{$field}_value")) {
        return '';
      }
      return (string) $db->query("SELECT {$field}_value FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $nid])->fetchField();
    };
    $rows = [];
    foreach ($items as $it) {
      $href = $url((int) $it->nid);
      if ($href === NULL) {
        continue;
      }
      $title = trim(strip_tags(html_entity_decode((string) $it->title)));
      $key = $shape['order_field'] !== '' && $shape['order_field'] !== 'title' ? $value($shape['order_field'], (int) $it->nid) : '';
      $group = $shape['group_field'] !== '' ? $value($shape['group_field'], (int) $it->nid) : '';
      $rows[] = ['title' => $title, 'href' => $href, 'key' => mb_strtolower(trim($key) !== '' ? $key . ' ' . $title : $title), 'group' => $group];
    }
    $html = self::groupedLinksHtml($rows, $shape['group_field'] !== '');
    return ['html' => $html, 'count' => count($rows)];
  }

  /**
   * Linked rows under headings: groups (a date's year, newest first) or A to Z.
   *
   * @param array $rows
   *   Each: title, href, key (the sort key), group (the group field value).
   */
  public static function groupedLinksHtml(array $rows, bool $by_group): string {
    $groups = [];
    foreach ($rows as $r) {
      if ($by_group) {
        $g = preg_match('/^(\d{4})-\d\d-\d\d/', (string) $r['group'], $m) ? $m[1] : trim((string) $r['group']);
      }
      else {
        $g = mb_strtoupper(mb_substr(preg_replace('/^[^\p{L}\p{N}]+/u', '', (string) $r['key']), 0, 1));
      }
      $groups[$g !== '' ? $g : '-'][] = $r;
    }
    $by_group ? krsort($groups, SORT_NATURAL) : ksort($groups, SORT_NATURAL);
    $html = '';
    foreach ($groups as $g => $members) {
      usort($members, static fn($a, $b) => strnatcasecmp((string) $a['key'], (string) $b['key']));
      $html .= ($g !== '-' ? '<h2>' . htmlspecialchars((string) $g, ENT_NOQUOTES) . '</h2>' : '') . '<ul>';
      foreach ($members as $r) {
        $html .= '<li><a href="' . htmlspecialchars($r['href'], ENT_QUOTES) . '">' . htmlspecialchars($r['title'], ENT_NOQUOTES) . '</a></li>';
      }
      $html .= '</ul>';
    }
    return $html;
  }

  /**
   * What a D7 views display shows and offers, for the View block mapping.
   *
   * Demo board round 3 (Michael, Dec 8, findings 6 and 10): the display's
   * own options over the default display's: its style (grid, table, list),
   * whether a row shows an image, its pager and item count, its exposed
   * filters and its first sort. The live layout measured on the D7 page
   * (poc/d7probe.cjs viewsLayout, side-by-side rows) wins over the style.
   *
   * @return array
   *   style, image (bool), layout (grid, stack or ''), pager (none, some,
   *   full), per_page, exposed (each: field, column, label, search), sort
   *   (field, order) or NULL.
   */
  public static function viewDisplayShape(string $view_delta): array {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $rows = self::db()->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    $default = isset($rows['default']) ? (@unserialize((string) $rows['default'], ['allowed_classes' => FALSE]) ?: []) : [];
    $own = $display !== 'default' && isset($rows[$display]) ? (@unserialize((string) $rows[$display], ['allowed_classes' => FALSE]) ?: []) : [];
    $layouts = (array) \Drupal::state()->get('ys_migrate_spike.views_layout', []);
    $live = (array) ($layouts[$view_delta] ?? self::pageLayoutFallback($layouts, $view, $display));
    return self::shapeFromOptions($own + $default, $live);
  }

  /**
   * The live layout of a view's page displays, when they all agree.
   *
   * Loop board call-small-headshots (genderandsexuality): the Yale people
   * view is defined in code, so its list page is read as "people-page", while
   * the live page measured "people-page_1" and "people-page_5". When every
   * measured page display of the view looks the same, that look counts.
   * MB&B's /people (display page_5) was never measured while page_1, 2, 7
   * and 8 all measured a 4-per-row grid, so any unmeasured page display of
   * the view takes the shared look too.
   */
  public static function pageLayoutFallback(array $layouts, string $view, string $display): array {
    if (!preg_match('/^page(_\d+)?$/', $display)) {
      return [];
    }
    $found = [];
    foreach ($layouts as $key => $live) {
      if (preg_match('/^' . preg_quote($view, '/') . '-page(_\d+)?$/', (string) $key)) {
        $found[] = array_intersect_key((array) $live, ['layout' => 1, 'image' => 1, 'headshot' => 1, 'summary' => 1]);
      }
    }
    return $found && count(array_unique(array_map('serialize', $found))) === 1 ? $found[0] : [];
  }

  /**
   * The View display a D7 list showed on its live page, or NULL if unmeasured.
   *
   * List rule order (Michael, 2026-12-21). Level 1: a list of one content
   * type is a View. Level 2: its shape (grid or list, images or none) is what
   * a visitor saw on D7, measured on the live page (poc/d7probe.cjs), never
   * read from the D7 Views style. Level 3 details (lead people as a list,
   * contact cards, sparse teaser images) only choose among displays of that
   * shape. Side by side rows are the Card Grid; stacked rows with images
   * the List; stacked rows without, Condensed.
   */
  public static function liveListMode(string $view_delta, bool $people = FALSE): ?string {
    $layouts = (array) \Drupal::state()->get('ys_migrate_spike.views_layout', []);
    return self::modeForLayout((array) ($layouts[self::viewDelta($view_delta)] ?? []), $people);
  }

  /**
   * LiveListMode() for one measurement.
   *
   * Loop board call-small-headshots (Michael, 2026-12-22, count): in a list
   * of people, a small headshot (genderandsexuality's are about 45px) counts
   * as a photo. Other lists keep the 80px floor, so small icons don't count.
   */
  public static function modeForLayout(array $live, bool $people = FALSE): ?string {
    return match ($live['layout'] ?? '') {
      'grid' => 'card',
      'stack' => !empty($live['image']) || ($people && !empty($live['headshot'])) ? 'list_item' : 'condensed',
      default => NULL,
    };
  }

  /**
   * ViewDisplayShape() from merged display options and a live measurement.
   */
  public static function shapeFromOptions(array $o, array $live = []): array {
    $image = FALSE;
    foreach ((array) ($o['fields'] ?? []) as $name => $f) {
      if (!empty($f['exclude'])) {
        continue;
      }
      if (preg_match('/image/', (string) ($f['type'] ?? '')) || preg_match('/(^|_)(image|photo|picture|thumbnail)(_|$)/', (string) $name) || $name === 'picture') {
        $image = TRUE;
      }
    }
    if (($o['row_plugin'] ?? '') === 'node') {
      // A rendered teaser: the Yale D7 teaser shows the node's image.
      $image = TRUE;
    }
    if (isset($live['image'])) {
      $image = (bool) $live['image'];
    }
    // Loop board call-list-text-rows (Michael, 2026-12-22): rows that show a
    // summary. The live page decides when measured; otherwise a body,
    // summary or teaser field the view shows.
    $summary = FALSE;
    foreach ((array) ($o['fields'] ?? []) as $name => $f) {
      if (empty($f['exclude']) && (preg_match('/^(body|field_[a-z0-9_]*(summary|teaser|abstract|blurb|description)[a-z0-9_]*)$/', (string) $name) || preg_match('/text_(summary_or_trimmed|trimmed)/', (string) ($f['type'] ?? '')))) {
        $summary = TRUE;
      }
    }
    if (isset($live['summary'])) {
      $summary = (bool) $live['summary'];
    }
    // Loop cycle 17 (koleskelab): a view defined in code (a Yale feature
    // module) has no views_display row, so its pager is unknown, not "some
    // with no limit". applyD7Shape() then keeps the count read from the page.
    $pager = $o === [] ? 'unknown' : (string) ($o['pager']['type'] ?? 'some');
    $per = (int) ($o['pager']['options']['items_per_page'] ?? 0);
    $exposed = [];
    foreach ((array) ($o['filters'] ?? []) as $f) {
      if (empty($f['exposed'])) {
        continue;
      }
      $field = (string) ($f['field'] ?? '');
      $exposed[] = [
        'field' => preg_replace('/_(value|tid|target_id)$/', '', $field),
        'column' => preg_match('/_(value|tid|target_id)$/', $field, $m) ? $m[1] : '',
        'table' => (string) ($f['table'] ?? ''),
        'label' => trim((string) ($f['expose']['label'] ?? '')),
        'search' => in_array($field, ['keys', 'combine', 'title', 'search_api_views_fulltext'], TRUE),
      ];
    }
    $sort = NULL;
    foreach ((array) ($o['sorts'] ?? []) as $sf) {
      $sort = ['field' => (string) ($sf['field'] ?? ''), 'order' => strtoupper((string) ($sf['order'] ?? 'ASC'))];
      break;
    }
    return [
      'style' => (string) ($o['style_plugin'] ?? 'default'),
      'image' => $image,
      // Loop board call-small-headshots: a small headshot, for people lists.
      'headshot' => !empty($live['headshot']),
      'summary' => $summary,
      'layout' => (string) ($live['layout'] ?? ''),
      // List-cards-per-row (Michael, loop-bucket board 2026-12-21): how many
      // cards D7 showed side by side, measured on the live page (0 unknown).
      'per_row' => (int) ($live['perRow'] ?? 0),
      'pager' => $pager,
      'per_page' => $per,
      'exposed' => $exposed,
      'sort' => $sort,
    ];
  }

  /**
   * Whether every D7 type a list shows became events.
   */
  public static function typesAreEvents(array $types, array $map): bool {
    if (!$types) {
      return FALSE;
    }
    foreach ($types as $t) {
      if (($map[(string) $t] ?? ($t === 'event' ? 'event' : NULL)) !== 'event') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * TRUE when every listed D7 type migrates to posts.
   */
  public static function typesArePosts(array $types, array $map): bool {
    if (!$types) {
      return FALSE;
    }
    foreach ($types as $t) {
      if (($map[(string) $t] ?? ($t === 'news' ? 'post' : NULL)) !== 'post') {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The post types a D7 list shows, when the site has other post types too.
   *
   * Demo board (Michael, Dec 8, Chubb homepage News): the site's 306 fellows
   * and 22 news all became posts, so a "News" list showed fellows too. A list
   * of only some of the post types is filtered by a post category named
   * after them (postTypeCategories(), tagged in the post phase).
   *
   * @return string[]
   *   The D7 types, or [] when the list shows every post type.
   */
  public static function postTypeSubset(array $types, array $map, array $counts): array {
    if (!self::typesArePosts($types, $map)) {
      return [];
    }
    $all = array_keys(array_filter($map, static fn($b) => $b === 'post'));
    $all = array_values(array_filter($all, static fn($t) => ($counts[$t] ?? 0) > 0));
    $rest = array_diff($all, $types);
    return $rest ? array_values($types) : [];
  }

  /**
   * The post category term for a D7 list of some post types, or 0.
   *
   * Creates the term (named after the types' D7 names) and records it in the
   * ys_migrate_spike.post_type_categories state (tid => D7 types) for the
   * post phase to tag those posts.
   */
  public static function postTypeCategory(string $view_delta): int {
    try {
      $types = self::viewDisplayTypes(self::viewDelta($view_delta));
      $db = self::db();
      $counts = $db->query('SELECT type, COUNT(*) FROM {node} WHERE status = 1 GROUP BY type')->fetchAllKeyed();
      $subset = self::postTypeSubset($types, (array) \Drupal::state()->get('ys_migrate_spike.type_map', []), array_map('intval', $counts));
      if (!$subset) {
        return 0;
      }
      $names = $db->query('SELECT type, name FROM {node_type} WHERE type IN (:t[])', [':t[]' => $subset])->fetchAllKeyed();
      $name = mb_substr(implode(', ', array_map(static fn($t) => trim((string) ($names[$t] ?? ucfirst($t))), $subset)), 0, 255);
      $storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      $found = $storage->loadByProperties(['vid' => 'post_category', 'name' => $name]);
      $term = $found ? reset($found) : $storage->create(['vid' => 'post_category', 'name' => $name]);
      $term->isNew() && $term->save();
      $state = (array) \Drupal::state()->get('ys_migrate_spike.post_type_categories', []);
      $state[(int) $term->id()] = $subset;
      \Drupal::state()->set('ys_migrate_spike.post_type_categories', $state);
      return (int) $term->id();
    }
    catch (\Exception) {
      return 0;
    }
  }

  /**
   * A views block delta as "view-display".
   *
   * Hub feedback (2026-10-27, Title IX): D7 stores a block whose view and
   * display names run past 32 characters under an md5 hash, listed in the
   * views_block_hashes variable.
   */
  public static function viewDelta(string $delta): string {
    if (!preg_match('/^[0-9a-f]{32}$/', $delta)) {
      return $delta;
    }
    static $hashes;
    $hashes ??= (array) (self::variable('views_block_hashes') ?: []);
    return (string) ($hashes[$delta] ?? $delta);
  }

  /**
   * The role and section values a D7 people view filters on, as YaleSites
   * affiliation names, and how many D7 people it shows.
   *
   * @return array{0: string[], 1: int}
   */
  public static function personViewGroups(string $view_delta, ?array $types = NULL): array {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $db = self::db();
    $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    $filters = [];
    foreach (['default', $display] as $id) {
      $o = isset($rows[$id]) ? (@unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) ?: []) : [];
      if (isset($o['filters'])) {
        $filters = $o['filters'];
      }
    }
    $names = [];
    // Gap board (tabs-quicktabs, cie): a view of D7 user accounts (people
    // type as a user field) counts accounts; those became profiles.
    // Batch-3 hub (Global Justice /people): with no type filter, the type
    // holding the filtered field (or D7 accounts) is what the view lists.
    $types ??= self::viewDisplayTypes($view_delta) ?: self::viewFilterBundles($view_delta);
    $users = $types === ['user'];
    $query = $users
      ? $db->select('users', 'n')->condition('n.status', 1)->condition('n.uid', 0, '>')
      : $db->select('node', 'n')->condition('n.status', 1)->condition('n.type', $types ?: ['-'], 'IN');
    foreach ($filters as $f) {
      $field = preg_replace('/_(tid|value)$/', '', (string) ($f['field'] ?? ''));
      if (!str_starts_with($field, 'field_') || !is_array($f['value'] ?? NULL) || !$f['value']) {
        continue;
      }
      // Crash guard (rerun Dec 8, ycej): a filter on another column (such
      // as an entity reference _target_id) has no field_data_ table under
      // this name; skip it instead of failing the page migration.
      if (!$db->schema()->tableExists("field_data_$field")
        || (!$db->schema()->fieldExists("field_data_$field", "{$field}_tid") && !$db->schema()->fieldExists("field_data_$field", "{$field}_value"))) {
        continue;
      }
      $values = array_keys($f['value']);
      $group = [];
      foreach ($values as $v) {
        $group[] = PersonNode::groupName($field, $v);
      }
      $names[] = array_values(array_filter($group));
      $col = $db->schema()->fieldExists("field_data_$field", "{$field}_tid") ? "{$field}_tid" : "{$field}_value";
      $alias = $users ? $query->join("field_data_$field", NULL, "%alias.entity_id = n.uid AND %alias.entity_type = 'user'")
        : $query->join("field_data_$field", NULL, "%alias.entity_id = n.nid AND %alias.entity_type = 'node'");
      $query->condition("$alias.$col", $values, 'IN');
    }
    $count = (int) $query->countQuery()->execute()->fetchField();
    return [$names, $count];
  }

  /**
   * TRUE unless the view's types are known and none fits the list kind.
   */
  public static function kindMatchesTypes(string $kind, array $types): bool {
    if (!$types) {
      return TRUE;
    }
    $re = match ($kind) {
      'post_list' => '/news|blog|reflection|article|stor(y|ies)|post/',
      'resources' => '/publication|biblio|resource|book|paper|citation/',
      default => '/event|calendar/',
    };
    foreach ($types as $t) {
      if (preg_match($re, (string) $t)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The content types a D7 views block display filters on (its own filters,
   * or the default display's), or [] when the view isn't in the database.
   */

  /**
   * Whether a D7 views block draws a grid (cards), not a list (Dec 6).
   *
   * Ruling 5 (Michael, Dec 6): a homepage news list D7 drew as an image-left
   * list is the post List block; only a D7 grid stays a card grid.
   */
  public static function viewIsGrid(string $view_delta): bool {
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    try {
      $rows = self::db()->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
        [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    }
    catch (\Exception) {
      return FALSE;
    }
    foreach ([$display, 'default'] as $id) {
      $options = isset($rows[$id]) ? @unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) : NULL;
      if (is_array($options) && !empty($options['style_plugin'])) {
        return self::isGridStyle((string) $options['style_plugin']);
      }
    }
    return FALSE;
  }

  /**
   * A grid on the live D7 page (side-by-side rows), else by its style.
   */
  public static function viewLooksGrid(string $view_delta): bool {
    $layouts = (array) \Drupal::state()->get('ys_migrate_spike.views_layout', []);
    $live = (array) ($layouts[self::viewDelta($view_delta)] ?? []);
    return isset($live['layout']) ? $live['layout'] === 'grid' : self::viewIsGrid($view_delta);
  }

  /**
   * Whether a D7 views style plugin lays items out as a grid.
   */
  public static function isGridStyle(string $style): bool {
    return (bool) preg_match('/grid|bootstrap_grid|responsive_grid|jcarousel|masonry/i', $style);
  }

  /**
   * How many items a D7 views display shows ("some" or "full" pager), or 0.
   */
  public static function viewItemsPerPage(string $view_delta): int {
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $rows = self::db()->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    $options = static fn(string $id): array => isset($rows[$id]) ? (@unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) ?: []) : [];
    return self::itemsPerPage($display === 'default' ? [] : $options($display), $options('default'));
  }

  /**
   * How many items a D7 display shows, from its options and the default's.
   *
   * Parity scan (2026-11-03, WGSS /publications): a display with its own
   * pager settings uses them, even when they don't say how many ("display
   * all items" has only an offset). The default display's 10 a page cut
   * D7's 39 books to 10.
   */
  public static function itemsPerPage(array $display, array $default): int {
    foreach ([$display, $default] as $options) {
      if (isset($options['pager'])) {
        return in_array($options['pager']['type'] ?? '', ['none', ''], TRUE) && empty($options['pager']['options']['items_per_page'])
          ? 0 : (int) ($options['pager']['options']['items_per_page'] ?? 0);
      }
    }
    return 0;
  }

  /**
   * Resource categories a publications list leaves out.
   *
   * Loop round 11 (walpole /fellows-bookshelf): D7's list showed only its
   * own type (10 fellows' books), but the Resource View listed every
   * Resource, so 24 Resources the converter made from list pages (puzzles,
   * essays) came along. Those carry a category named after their page; the
   * View leaves out each category that only Resources the D7 list didn't
   * show carry.
   *
   * @param array $terms_by_node
   *   Every Resource node id => its category term ids.
   * @param array $listed
   *   The Resource node ids made from the D7 list's own types.
   *
   * @return array
   *   ['exclude' => sorted term ids, 'leaked' => node ids the D7 list didn't
   *   show that no excluded category catches].
   */
  public static function otherResourceTerms(array $terms_by_node, array $listed): array {
    $listed = array_flip(array_map('intval', $listed));
    $keep = [];
    $other = [];
    foreach ($terms_by_node as $nid => $tids) {
      foreach ((array) $tids as $t) {
        if (isset($listed[(int) $nid])) {
          $keep[(int) $t] = TRUE;
        }
        else {
          $other[(int) $t] = TRUE;
        }
      }
    }
    $exclude = array_keys(array_diff_key($other, $keep));
    sort($exclude);
    $leaked = [];
    foreach ($terms_by_node as $nid => $tids) {
      if (!isset($listed[(int) $nid]) && !array_intersect(array_map('intval', (array) $tids), $exclude)) {
        $leaked[] = (int) $nid;
      }
    }
    return ['exclude' => $exclude, 'leaked' => $leaked];
  }

  /**
   * The Resource View field options for what a D7 publications list showed.
   *
   * Parity scan (2026-11-03, WGSS /publications): D7 showed each book's
   * cover, author and year; YaleSites' Resource View shows them in its
   * Portrait Grid (cover, authors, publish date, journal). Only fields D7
   * drew (not excluded) count.
   *
   * @return array
   *   [view mode, field options]: Portrait Grid with the matching options
   *   when D7 showed an image per item, else Condensed and [].
   */
  public static function resourceListShows(array $view_options): array {
    $shown = [];
    // Loop round 11 (walpole): an excluded field D7 drew through another
    // field's rewrite ("[field_first_name] [field_last_name] (... Fellow)")
    // was shown too.
    $rewrites = '';
    foreach ((array) ($view_options['fields'] ?? []) as $f) {
      if (empty($f['exclude']) && !empty($f['alter']['alter_text'])) {
        $rewrites .= ' ' . (string) ($f['alter']['text'] ?? '');
      }
    }
    foreach ((array) ($view_options['fields'] ?? []) as $id => $f) {
      if (!empty($f['exclude']) && !str_contains($rewrites, '[' . $id . ']')) {
        continue;
      }
      $name = (string) ($f['field'] ?? $id);
      $type = (string) ($f['type'] ?? '');
      if ($type === 'image' || preg_match('/image|cover|thumbnail/', $name)) {
        $shown['show_thumbnail'] = 'show_thumbnail';
      }
      elseif (preg_match('/author|professor|editor|(first|last)_?name/', $name)) {
        // Loop round 11 (walpole Fellows' Bookshelf): D7 drew each fellow's
        // first and last name fields; those people are the Resource's
        // authors (TypeMap::resourcePicks() author_names).
        $shown['show_authors'] = 'show_authors';
      }
      elseif (preg_match('/year|publication_date/', $name)) {
        $shown['show_publish_date'] = 'show_publish_date';
      }
      elseif (preg_match('/journal|publisher/', $name)) {
        $shown['show_journal_name'] = 'show_journal_name';
      }
    }
    return isset($shown['show_thumbnail']) ? ['portrait_grid', $shown] : ['condensed', []];
  }

  /**
   * D7 publication fields that hold the year (spike_resources reads them).
   */
  public const PUBLICATION_YEAR_FIELDS = ['field_year_of_publication', 'field_year', 'field_publication_year', 'field_publication_date'];

  /**
   * Whether a D7 type's records only ever show inside other pages.
   *
   * Loop board (Michael, 2026-12-21, call-contact-info-pages): Nursing's
   * contact boxes are their own D7 records, but visitors only see them as
   * boxes on the pages that reference them. Such records get no pages of
   * their own. TRUE when at least 80 percent of its published records are is referenced by another
   * node's reference field and no menu link opens one.
   */
  public static function onlyShownInside(string $type): bool {
    $db = self::db();
    $nids = array_map('intval', $db->query('SELECT nid FROM {node} WHERE type = :t AND status = 1', [':t' => $type])->fetchCol());
    if (!$nids) {
      return FALSE;
    }
    $paths = array_map(static fn(int $n): string => "node/$n", $nids);
    if ($db->query("SELECT COUNT(*) FROM {menu_links} WHERE hidden = 0 AND link_path IN (:p[])", [':p[]' => $paths])->fetchField() > 0) {
      return FALSE;
    }
    $referenced = [];
    $fields = $db->query("SELECT field_name, type FROM {field_config} WHERE deleted = 0 AND type IN ('entityreference', 'node_reference')")->fetchAllKeyed();
    foreach ($fields as $field => $ftype) {
      $table = "field_data_$field";
      $col = $field . ($ftype === 'node_reference' ? '_nid' : '_target_id');
      if (!$db->schema()->tableExists($table) || !$db->schema()->fieldExists($table, $col)) {
        continue;
      }
      foreach ($db->query("SELECT DISTINCT f.$col FROM {" . $table . "} f JOIN {node} n ON n.nid = f.entity_id AND n.status = 1 WHERE f.entity_type = 'node' AND f.bundle <> :t AND f.$col IN (:n[])", [':t' => $type, ':n[]' => $nids])->fetchCol() as $hit) {
        $referenced[(int) $hit] = TRUE;
      }
    }
    return count($referenced) >= 0.8 * count($nids);
  }

  /**
   * The D7 accounts a people view's filters list, or NULL when unsure.
   *
   * Loop board (Michael, 2026-12-21, call-title-filter-lists): psychology's
   * Lecturers and Research Scientists lists filter on "job title contains",
   * which a YaleSites list can't. The accounts D7 listed are worked out here
   * so they can get an Affiliation of their own. Supports the users status
   * filter and field value filters (one of, contains, equals, starts with),
   * all required (no filter groups); anything else is NULL.
   */
  public static function userViewMatches(array $options): ?array {
    if (!empty($options['filter_groups']['groups']) && count((array) $options['filter_groups']['groups']) > 1) {
      return NULL;
    }
    $db = self::db();
    $q = $db->select('users', 'u')->fields('u', ['uid'])->condition('u.uid', 0, '>');
    $n = 0;
    foreach ((array) ($options['filters'] ?? []) as $f) {
      if (!is_array($f) || !empty($f['exposed'])) {
        continue;
      }
      $table = (string) ($f['table'] ?? '');
      $field = (string) ($f['field'] ?? '');
      $op = (string) ($f['operator'] ?? '=');
      $value = $f['value'] ?? '';
      if ($table === 'users' && $field === 'status') {
        $q->condition('u.status', (int) $value);
        continue;
      }
      if (!preg_match('/^field_data_(field_\w+)$/', $table, $m) || !str_starts_with($field, $m[1] . '_') || !$db->schema()->tableExists($table)) {
        return NULL;
      }
      $alias = 'f' . $n++;
      $q->join($table, $alias, "$alias.entity_id = u.uid AND $alias.entity_type = 'user' AND $alias.deleted = 0");
      if (in_array($op, ['or', 'in'], TRUE) && is_array($value) && $value) {
        $q->condition("$alias.$field", array_values(array_map('strval', $value)), 'IN');
      }
      elseif ($op === 'contains' && is_string($value) && $value !== '') {
        $q->condition("$alias.$field", '%' . $db->escapeLike($value) . '%', 'LIKE');
      }
      elseif ($op === 'starts' && is_string($value) && $value !== '') {
        $q->condition("$alias.$field", $db->escapeLike($value) . '%', 'LIKE');
      }
      elseif ($op === '=' && is_string($value) && $value !== '') {
        $q->condition("$alias.$field", $value);
      }
      else {
        return NULL;
      }
    }
    return array_values(array_unique(array_map('intval', $q->execute()->fetchCol())));
  }

  /**
   * The Yale D7 template's code-defined homepage news block (view-display).
   */
  public const TEMPLATE_NEWS_BLOCK = 'news-block';

  /**
   * The title a D7 views block display shows when its block title is blank.
   *
   * Gap board (Michael, 2026-10-30, homepage-list-headings): D7 shows the
   * view display's own title ("Lab News") over a block whose title is left
   * blank; '' when the view has none.
   */
  public static function viewDisplayTitle(string $view_delta): string {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $db = self::db();
    if (!$db->schema()->tableExists('views_display')) {
      return '';
    }
    $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    // Cycle 9 (tpg, bctn, odonnelllab): the Yale D7 template's news block is
    // defined in code (no views_display rows), and live D7 shows its title
    // "News" over the homepage list. The rebuild had no heading there.
    if (!$rows && $view_delta === self::TEMPLATE_NEWS_BLOCK) {
      return 'News';
    }
    $options = [];
    foreach (['default', $display] as $id) {
      $options[$id] = isset($rows[$id]) ? (@unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) ?: []) : [];
    }
    return self::displayTitle($options['default'], $options[$display]);
  }

  /**
   * A views display's title: its own when it overrides one, else the default's.
   */
  public static function displayTitle(array $default, array $display): string {
    $title = array_key_exists('title', $display) ? $display['title'] : ($default['title'] ?? '');
    return trim(strip_tags(html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5)));
  }

  /**
   * The content types holding the fields a D7 views display filters on.
   *
   * Gap board (tabs-quicktabs, cie): a people view with no type filter,
   * only "People type is Faculty", lists the type that has that field
   * (["user"] for a view of D7 accounts).
   */
  public static function viewFilterBundles(string $view_delta): array {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $db = self::db();
    $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    $options = [];
    foreach (['default', $display] as $id) {
      $options[$id] = isset($rows[$id]) ? (@unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) ?: []) : [];
    }
    $fields = self::filterFields($options['default'], $options[$display] ?? []);
    if (!$fields) {
      return [];
    }
    // A users view filters on user fields: "user" stands for D7 accounts.
    $base = (string) $db->query('SELECT base_table FROM {views_view} WHERE name = :v', [':v' => $view])->fetchField();
    $entity = $base === 'users' ? 'user' : 'node';
    return $db->query("SELECT DISTINCT bundle FROM {field_config_instance} WHERE entity_type = :e AND deleted = 0 AND field_name IN (:f[])", [':e' => $entity, ':f[]' => $fields])->fetchCol();
  }

  /**
   * The fields a D7 views display filters on (its own filters, else the
   * default display's), without their _value or _tid column.
   *
   * @return string[]
   *   Field names, e.g. ['field_people_type'].
   */
  public static function filterFields(array $default, array $display): array {
    $filters = isset($display['filters']) ? (array) $display['filters'] : (array) ($default['filters'] ?? []);
    $fields = [];
    foreach ($filters as $f) {
      $field = preg_replace('/_(tid|value)$/', '', (string) ($f['field'] ?? ''));
      if (str_starts_with($field, 'field_')) {
        $fields[] = $field;
      }
    }
    return array_values(array_unique($fields));
  }

  /**
   * Whether a D7 view of these types lists people that became profiles.
   *
   * @param string[] $types
   *   The view's node types, or ['user'] for a view of D7 accounts.
   * @param array<string, string> $map
   *   D7 type => YaleSites type (the ys_migrate_spike.type_map state).
   */
  public static function listsPeople(array $types, array $map): bool {
    if (!$types) {
      return FALSE;
    }
    // D7 accounts with a people type became profiles (spike_profiles).
    return $types === ['user'] || !array_diff(array_map(static fn($t) => $map[$t] ?? '', $types), ['profile']);
  }

  /**
   * The field value filters of a D7 views display: [field, column, values].
   *
   * Batch-3 hub feedback (2026-11-01, Environmental Humanities /grant-news
   * and /publications): D7 listed only the news with "Type" set to "Public
   * Humanities Grant" (or "Publications"), but the YaleSites View listed
   * every post. A display's own filters replace the default display's.
   * Only "is one of" filters on a field count (not type, status or "is not").
   *
   * @param array $default
   *   The default display's options.
   * @param array $display
   *   The page display's options.
   *
   * @return array[]
   *   Each ['field' => 'field_type', 'column' => 'value' or 'tid',
   *   'values' => string[]].
   */
  public static function viewFieldFilters(array $default, array $display): array {
    $filters = isset($display['filters']) ? (array) $display['filters'] : (array) ($default['filters'] ?? []);
    $out = [];
    foreach ($filters as $f) {
      if (!preg_match('/^(field_[a-z0-9_]+)_(value|tid)$/', (string) ($f['field'] ?? ''), $m)) {
        continue;
      }
      if (!in_array((string) ($f['operator'] ?? 'or'), ['or', 'in', '='], TRUE) || !empty($f['exposed'])) {
        continue;
      }
      $value = $f['value'] ?? NULL;
      $values = is_array($value) ? array_keys(array_filter($value, static fn($v) => $v !== 0 && $v !== '0' && $v !== '')) : ((string) $value !== '' ? [$value] : []);
      $values = array_values(array_map('strval', $values));
      if ($values) {
        $out[] = ['field' => $m[1], 'column' => $m[2], 'values' => $values];
      }
    }
    return $out;
  }

  /**
   * The field a wildcard Views page takes from its path, or NULL.
   *
   * Parity scan (2026-11-03, greenchemistry): people-page_2 at people/%
   * takes "field_people_type_value" from the path word (/people/students
   * lists "Students"). Only a display whose path has a % counts; its own
   * arguments replace the default display's.
   *
   * @param array $display
   *   The page display's options.
   * @param array $default
   *   The default display's options.
   *
   * @return string|null
   *   The argument's field without its _value or _tid column, e.g.
   *   "field_people_type".
   */
  public static function pathArgumentField(array $display, array $default = []): ?string {
    if (!str_contains((string) ($display['path'] ?? ''), '%')) {
      return NULL;
    }
    $arguments = isset($display['arguments']) ? (array) $display['arguments'] : (array) ($default['arguments'] ?? []);
    $first = array_values($arguments)[0] ?? NULL;
    $field = is_array($first) ? (string) ($first['field'] ?? '') : '';
    return $field !== '' ? preg_replace('/_(tid|value)$/', '', $field) : NULL;
  }

  /**
   *
   */
  public static function viewDisplayTypes(string $view_delta): array {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $db = self::db();
    if (!$db->schema()->tableExists('views_display')) {
      return [];
    }
    $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    foreach ([$display, 'default'] as $id) {
      $options = isset($rows[$id]) ? @unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) : NULL;
      $value = $options['filters']['type']['value'] ?? NULL;
      if (is_array($value) && $value) {
        return array_values(array_map('strval', array_keys($value)));
      }
    }
    return [];
  }

  /**
   * A D7 list of one type narrowed to fixed terms: [types, tids], or NULL.
   *
   * Loop board (Michael, 2026-12-21, call-collection-lists "a View"):
   * YRIHS's research guides list research items one subcategory at a time
   * (a node type filter and one taxonomy filter with fixed terms). Lists
   * with exposed filters, contextual arguments or other filters are not.
   *
   * @param array $display
   *   The display's options.
   * @param array $default
   *   The default display's options.
   */
  public static function termListFilter(array $display, array $default = []): ?array {
    $filters = isset($display['filters']) ? (array) $display['filters'] : (array) ($default['filters'] ?? []);
    $arguments = isset($display['arguments']) ? (array) $display['arguments'] : (array) ($default['arguments'] ?? []);
    if ($arguments) {
      return NULL;
    }
    $types = [];
    $tids = NULL;
    foreach ($filters as $key => $f) {
      if (!is_array($f) || !empty($f['exposed'])) {
        return NULL;
      }
      $field = (string) ($f['field'] ?? $key);
      if ($field === 'status') {
        continue;
      }
      if ($field === 'type') {
        $types = array_values(array_map('strval', array_keys((array) ($f['value'] ?? []))));
        continue;
      }
      if (($field === 'tid' || str_ends_with($field, '_tid')) && $tids === NULL && in_array((string) ($f['operator'] ?? 'or'), ['or', 'in'], TRUE)) {
        $tids = array_values(array_unique(array_map('intval', array_filter(array_values((array) ($f['value'] ?? []))))));
        continue;
      }
      return NULL;
    }
    return count($types) === 1 && $tids ? ['types' => $types, 'tids' => $tids] : NULL;
  }

  /**
   * TermListFilter() for a D7 view block or page, from the D7 database.
   */
  public static function termListFor(string $view_delta): ?array {
    $view_delta = self::viewDelta($view_delta);
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    $db = self::db();
    if (!$db->schema()->tableExists('views_display')) {
      return NULL;
    }
    $rows = $db->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
      [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    $opts = static fn($id) => isset($rows[$id]) ? ((array) @unserialize((string) $rows[$id], ['allowed_classes' => FALSE])) : [];
    return self::termListFilter($opts($display), $opts('default'));
  }

  /**
   * A category name for D7 terms: each name, its parent's in front when
   * another term of the vocabulary has the same name.
   *
   * YRIHS has "Personal Papers" under both Manuscripts & Archives and
   * Microform Collections; one category for both would mix the two lists.
   */
  public static function termListLabel(array $tids): string {
    $db = self::db();
    $names = [];
    foreach ($tids as $tid) {
      $row = $db->query('SELECT t.name, t.vid, p.name AS parent FROM {taxonomy_term_data} t LEFT JOIN {taxonomy_term_hierarchy} h ON h.tid = t.tid LEFT JOIN {taxonomy_term_data} p ON p.tid = h.parent WHERE t.tid = :t', [':t' => (int) $tid])->fetchAssoc();
      if (!$row) {
        continue;
      }
      $name = trim(html_entity_decode((string) $row['name']));
      $twins = (int) $db->query('SELECT COUNT(*) FROM {taxonomy_term_data} WHERE vid = :v AND name = :n', [':v' => $row['vid'], ':n' => $row['name']])->fetchField();
      $names[] = $twins > 1 && trim((string) $row['parent']) !== '' ? trim(html_entity_decode((string) $row['parent'])) . ': ' . $name : $name;
    }
    return implode(', ', $names);
  }

  /**
   * The Affiliation filter for a D7 list of people-like types, or ''.
   *
   * People records ruling (Michael, 2026-12-18): a D7 list of types the
   * recovery rule mapped to profiles is a Profiles View of their Affiliation
   * terms. Only when every type the list shows is one of them.
   *
   * @param string[] $view_types
   *   The node types the D7 view lists (viewDisplayTypes()).
   * @param array $affiliations
   *   Type => Affiliation name (ys_migrate_spike.people_affiliation state).
   * @param callable $tids
   *   Affiliation names => term ids.
   */
  public static function affiliationFilter(array $view_types, array $affiliations, callable $tids): string {
    if (!$view_types || array_diff($view_types, array_map('strval', array_keys($affiliations)))) {
      return '';
    }
    $names = array_values(array_unique(array_map(static fn($t) => (string) $affiliations[$t], $view_types)));
    $ids = array_map('intval', $tids($names));
    sort($ids);
    return implode(',', $ids);
  }

  /**
   * D7 Views pages that list only the given types: path => title.
   *
   * Unmigrated-content audit (2026-12-18): the old list page of a type a
   * recovery rule mapped (a site's FAQ list, a catalog type's list). Paths
   * with an argument (%) are left out; shortest path first.
   *
   * @param string[] $types
   *   D7 node types.
   */
  public static function typeViewPages(array $types): array {
    return array_map(static fn(array $d) => $d['title'], self::typeViewDisplays($types));
  }

  /**
   * D7 Views pages that list only the given types, with their view.
   *
   * As typeViewPages(), shortest path first.
   *
   * @param string[] $types
   *   D7 node types.
   *
   * @return array
   *   Path => ['title' => page title, 'view' => "view-display"].
   */
  public static function typeViewDisplays(array $types): array {
    $db = self::db();
    if (!$types || !$db->schema()->tableExists('views_display')) {
      return [];
    }
    $types = array_map('strval', $types);
    $pages = [];
    $defaults = $db->query("SELECT v.name, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE d.id = 'default'")->fetchAllKeyed();
    foreach ($db->query("SELECT v.name, d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE d.display_plugin = 'page'")->fetchAll() as $r) {
      $o = @unserialize((string) $r->display_options, ['allowed_classes' => FALSE]) ?: [];
      $path = trim((string) ($o['path'] ?? ''), '/');
      $listed = self::viewDisplayTypes("{$r->name}-{$r->id}");
      if ($path === '' || str_contains($path, '%') || !$listed || array_diff($listed, $types)) {
        continue;
      }
      $d = @unserialize((string) ($defaults[$r->name] ?? ''), ['allowed_classes' => FALSE]) ?: [];
      $pages[$path] = ['title' => trim(strip_tags(html_entity_decode((string) ($o['title'] ?? $d['title'] ?? '')))), 'view' => "{$r->name}-{$r->id}"];
    }
    $ordered = [];
    foreach (self::coursesRootOrder(array_keys($pages)) as $path) {
      $ordered[$path] = $pages[$path];
    }
    return $ordered;
  }

  /**
   * Whether a D7 list shows only publications: a Resource View with filters.
   *
   * Publications ruling (2026-12-18): a list of only the types the
   * publications rule took. Michael (approvals board, 2026-12-19): the
   * "publications" type that migrated before the ruling counts too.
   *
   * @param string[] $view_types
   *   The node types the D7 view lists (viewDisplayTypes()).
   * @param string[] $resource_types
   *   The types the publications rule took.
   */
  public static function isPublicationsList(array $view_types, array $resource_types): bool {
    return $view_types && !array_diff(array_map('strval', $view_types), ['publications', ...array_map('strval', $resource_types)]);
  }

  /**
   * Old D7 list pages to build where the main menu doesn't link to them.
   *
   * Michael (approvals board, 2026-12-19): "Yes, build it at the old
   * address". A D7 Views page that lists only types a recovery rule took
   * (people-like types, videos, podcasts, publications) gets its list at
   * its old path even when no main-menu link points there; the menu-linked
   * ones were built already. Photo items are left out (they stay listed as
   * not migrated, same ruling). Admin paths, and paths something already
   * sits at, are skipped.
   *
   * @param array $groups
   *   List kind ('profiles', 'video', 'podcast', 'resources') => D7 types.
   * @param callable $displays
   *   D7 types => typeViewDisplays() for them.
   * @param callable $taken
   *   Path => whether a page or route already answers it.
   *
   * @return array
   *   Path => ['kind' => list kind, 'title' => ..., 'view' => ...].
   */
  public static function offMenuListPages(array $groups, callable $displays, callable $taken): array {
    $out = [];
    foreach ($groups as $kind => $types) {
      if ($kind === 'photo' || !$types) {
        continue;
      }
      foreach ($displays(array_values(array_map('strval', $types))) as $path => $d) {
        $path = trim((string) $path, '/');
        if ($path === '' || str_starts_with($path, 'admin/') || $path === 'admin' || isset($out[$path]) || $taken($path)) {
          continue;
        }
        $out[$path] = ['kind' => (string) $kind] + (array) $d;
      }
    }
    return $out;
  }

  /**
   * The block an off-menu list page (offMenuListPages()) holds.
   *
   * Approvals board (Michael, 2026-12-19): a people list is a Profiles View
   * of their Affiliation terms, shaped like the D7 display; a video or
   * podcast list is a Pages View of that page Category; anything else (the
   * publication-like types) is a Resource View with Year and Category
   * filters. Only Resource Views use the resource_view block type.
   *
   * @param string $kind
   *   'profiles', 'video', 'podcast' or 'resources'.
   * @param string $title
   *   The page and block title.
   * @param array $in
   *   What the run read for it: 'tids' (affiliation term IDs) and 'shape'
   *   (viewDisplayShape(), NULL when unreadable) for profiles; 'media_tid'
   *   (page Category term, NULL when none) and 'count' for video/podcast;
   *   'options' (the D7 display's options over its default's) and
   *   'per_page' for resources.
   *
   * @return array
   *   ['bundle' => block_content type, 'params' => View params JSON, ''
   *   when there is nothing to list, 'values' => block_content values].
   */
  public static function offMenuListBlock(string $kind, string $title, array $in): array {
    $bundle = 'view';
    if ($kind === 'profiles') {
      $tids = array_map('intval', (array) ($in['tids'] ?? []));
      sort($tids);
      $params = HtmlToLayoutBuilder::viewParams('profiles', implode(',', $tids));
      if (isset($in['shape'])) {
        try {
          $params = json_encode(HtmlToLayoutBuilder::applyD7Shape(json_decode($params, TRUE) ?: [], (array) $in['shape']));
        }
        catch (\Exception) {
        }
      }
    }
    elseif (in_array($kind, ['video', 'podcast'], TRUE)) {
      $params = isset($in['media_tid']) ? HtmlToLayoutBuilder::mediaListParams((string) $in['media_tid'], (int) ($in['count'] ?? 0)) : '';
    }
    else {
      $opts = (array) ($in['options'] ?? []);
      [$mode, $fields] = self::resourceListShows($opts);
      $params = HtmlToLayoutBuilder::withYearAndCategory(HtmlToLayoutBuilder::resourceViewParams('', (int) ($in['per_page'] ?? 0), 'field_publish_date:DESC', in_array($opts['pager']['type'] ?? '', ['full', 'mini'], TRUE), $mode, $fields));
      // Loop board fix-resource-card-details (Michael, 2026-12-22, change):
      // D7's keyword search on the list (walpole's Fellows' Bookshelf) turns
      // on the Resource View's search box, as on menu-linked list pages.
      $search = HtmlToLayoutBuilder::listSearchOptions($opts)['options'];
      if (isset($search['show_search_filter'])) {
        $pp = json_decode($params, TRUE) ?: [];
        $pp['exposed_filter_options'] = (array) ($pp['exposed_filter_options'] ?? []) + ['show_search_filter' => 'show_search_filter'];
        $params = json_encode($pp);
      }
      $bundle = 'resource_view';
    }
    $field = $bundle === 'resource_view' ? 'field_view_resource_params' : 'field_view_params';
    return [
      'bundle' => $bundle,
      'params' => $params,
      'values' => ['type' => $bundle, 'info' => $title, 'reusable' => FALSE, $field => ['params' => $params]],
    ];
  }

  /**
   * D7 pages that showed a list of FAQs in their content, as node paths.
   *
   * Michael (approvals board, 2026-12-19, light.yale.edu's three audience
   * pages): FAQs move to the one FAQ page (FAQ ruling), so a page that showed
   * a Views block of only FAQ types beside its body gets a link to the FAQ
   * page instead. Only blocks D7 placed on listed pages (visibility 1) in a
   * region that isn't a sidebar; wildcard lines are left out.
   *
   * @param string[] $faq_types
   *   The site's FAQ node types.
   *
   * @return string[]
   *   D7 sources ("node/503"), in block order.
   */
  public static function faqListBlockPages(array $faq_types): array {
    $db = self::db();
    if (!$faq_types || !$db->schema()->tableExists('block')) {
      return [];
    }
    $theme = (string) (self::variable('theme_default') ?: '');
    $out = [];
    foreach ($db->query("SELECT delta, region, pages FROM {block} WHERE module = 'views' AND theme = :t AND status = 1 AND region <> '-1' AND visibility = 1 ORDER BY region, weight", [':t' => $theme])->fetchAll() as $b) {
      if (in_array((string) $b->region, self::SIDEBAR_REGIONS, TRUE)) {
        continue;
      }
      $listed = self::viewDisplayTypes(self::viewDelta((string) $b->delta));
      if (!$listed || array_diff($listed, array_map('strval', $faq_types))) {
        continue;
      }
      foreach (preg_split('/[\r\n]+/', (string) $b->pages) ?: [] as $line) {
        $line = trim($line, " \t/");
        if ($line === '' || str_contains($line, '*') || $line === '<front>') {
          continue;
        }
        $source = preg_match('#^node/\d+$#', $line) ? $line : (string) $db->query('SELECT source FROM {url_alias} WHERE alias = :a', [':a' => $line])->fetchField();
        if (preg_match('#^node/\d+$#', $source) && !in_array($source, $out, TRUE)) {
          $out[] = $source;
        }
      }
    }
    return $out;
  }

  /**
   * FAQ groups by D7 category: [heading, [indexes]] in page order.
   *
   * FAQ ruling (Michael, 2026-12-18): one FAQ page, grouped by the D7 FAQ
   * category when there is one. With one category or none, a single group
   * with no heading. Otherwise FAQs with no category first (no heading),
   * then each category A to Z; FAQs keep their order inside a group.
   *
   * @param string[] $categories
   *   Each FAQ's category name ('' for none), in D7's order.
   */
  public static function faqGroups(array $categories): array {
    $categories = array_values(array_map(static fn($c) => trim((string) $c), $categories));
    if (!$categories) {
      return [];
    }
    $by = [];
    foreach ($categories as $i => $c) {
      $by[$c][] = $i;
    }
    if (count($by) === 1) {
      return [['', array_keys($categories)]];
    }
    uksort($by, static fn($a, $b) => ((string) $a === '' ? 0 : 1) <=> ((string) $b === '' ? 0 : 1) ?: strnatcasecmp((string) $a, (string) $b));
    $groups = [];
    foreach ($by as $c => $indexes) {
      $groups[] = [(string) $c, $indexes];
    }
    return $groups;
  }

  /**
   * The paths of D7 Views pages that list only courses, shortest first.
   *
   * Courses ruling (Michael, night-calls board 2026-10-25): the "Courses"
   * content collection's landing page takes the path of D7's course list
   * (eeb's /courses, cie's /education/course-list).
   */
  public static function courseViewPaths(): array {
    $db = self::db();
    if (!$db->schema()->tableExists('views_display')) {
      return [];
    }
    $paths = [];
    foreach ($db->query("SELECT v.name, d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE d.display_plugin = 'page'")->fetchAll() as $r) {
      $o = @unserialize((string) $r->display_options, ['allowed_classes' => FALSE]) ?: [];
      $path = trim((string) ($o['path'] ?? ''), '/');
      if ($path !== '' && !str_contains($path, '%') && self::viewDisplayTypes("{$r->name}-{$r->id}") === ['course']) {
        $paths[] = $path;
      }
    }
    return self::coursesRootOrder($paths);
  }

  /**
   * Course list paths, the collection's landing page candidate first.
   *
   * The shortest path wins (eeb: /courses over /courses/graduate), then
   * alphabetical. With none, "courses".
   */
  public static function coursesRootOrder(array $paths): array {
    $paths = array_values(array_unique(array_filter(array_map(static fn($p) => trim((string) $p, '/'), $paths))));
    usort($paths, static fn($a, $b) => [substr_count($a, '/'), strlen($a), $a] <=> [substr_count($b, '/'), strlen($b), $b]);
    return $paths;
  }

  /**
   * The query that reads one course's "Course Type" group, or FALSE.
   *
   * Field_course_type is a list (value) on most D7 sites and a term
   * reference (tid) on some; a tid is read as the term's name.
   *
   * @param string[] $columns
   *   Columns that exist on field_data_field_course_type (empty when the
   *   table is missing).
   * @param bool $term_table
   *   Whether taxonomy_term_data exists.
   */
  public static function courseTypeGroupQuery(array $columns, bool $term_table = TRUE): string|false {
    if (in_array('field_course_type_value', $columns, TRUE)) {
      return "SELECT field_course_type_value FROM {field_data_field_course_type} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1";
    }
    if (in_array('field_course_type_tid', $columns, TRUE) && $term_table) {
      return "SELECT t.name FROM {field_data_field_course_type} f INNER JOIN {taxonomy_term_data} t ON t.tid = f.field_course_type_tid WHERE f.entity_type = 'node' AND f.entity_id = :n AND f.deleted = 0 ORDER BY f.delta LIMIT 1";
    }
    return FALSE;
  }

  /**
   * The "Courses" landing page's list: a link to every course page.
   *
   * Courses ruling (2026-10-25). D7's course list grouped courses by their
   * "Course Type" (eeb: Undergraduate, Graduate); groups keep D7's order and
   * get a heading when there is more than one. Titles sort naturally (EALL
   * 203 before EALL 1105).
   *
   * @param array $courses
   *   Each ['title' => string, 'path' => string, 'group' => string].
   * @param string[] $group_order
   *   Group labels in D7's order.
   */
  public static function courseListHtml(array $courses, array $group_order = []): string {
    if (!$courses) {
      return '';
    }
    $groups = [];
    foreach ($courses as $c) {
      $groups[trim((string) ($c['group'] ?? ''))][] = $c;
    }
    $rank = array_flip(array_values($group_order));
    uksort($groups, static fn($a, $b) => [$a === '' ? 1 : 0, $rank[$a] ?? PHP_INT_MAX, $a] <=> [$b === '' ? 1 : 0, $rank[$b] ?? PHP_INT_MAX, $b]);
    $html = '';
    foreach ($groups as $label => $items) {
      usort($items, static fn($a, $b) => strnatcasecmp((string) $a['title'], (string) $b['title']));
      if (count($groups) > 1) {
        $html .= '<h2>' . htmlspecialchars($label !== '' ? $label : 'Other courses', ENT_NOQUOTES) . '</h2>';
      }
      $html .= '<ul>';
      foreach ($items as $c) {
        $html .= '<li><a href="' . htmlspecialchars('/' . ltrim((string) $c['path'], '/'), ENT_QUOTES) . '">' . htmlspecialchars((string) $c['title'], ENT_NOQUOTES) . '</a></li>';
      }
      $html .= '</ul>';
    }
    return $html;
  }

  /**
   * Which events a D7 events list showed: "future", "past" or "all".
   *
   * Day round 13 (directedstudies): its homepage list filtered on a fixed
   * date (events since 2017), so it showed recent past events; a YaleSites
   * "future" list was empty. A filter relative to now keeps upcoming (or
   * past) events; a fixed date or no date filter shows all.
   */
  public static function eventPeriod(string $view_delta): string {
    [$view, $display] = explode('-', $view_delta, 2) + [1 => 'default'];
    try {
      $rows = self::db()->query("SELECT d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id IN (:d[])",
        [':v' => $view, ':d[]' => [$display, 'default']])->fetchAllKeyed();
    }
    catch (\Exception) {
      return 'future';
    }
    foreach ([$display, 'default'] as $id) {
      $options = isset($rows[$id]) ? @unserialize((string) $rows[$id], ['allowed_classes' => FALSE]) : NULL;
      // Sample-30 (Dec 6): a mini calendar (month grid) has no date filter;
      // YaleSites has no month grid, so it becomes an upcoming list.
      if (is_array($options) && (($options['style_plugin'] ?? '') === 'calendar_style' || ($options['pager']['type'] ?? '') === 'date_views_pager')) {
        return 'future';
      }
      if (!is_array($options) || !isset($options['filters'])) {
        continue;
      }
      return self::periodFromFilters((array) $options['filters']);
    }
    return 'future';
  }

  /**
   * The event period a D7 view's filters describe.
   */
  public static function periodFromFilters(array $filters): string {
    foreach ($filters as $f) {
      if (!is_array($f) || !preg_match('/date/', (string) ($f['id'] ?? '') . ($f['field'] ?? '') . ($f['table'] ?? ''))) {
        continue;
      }
      $value = $f['value'] ?? [];
      $v = strtolower(trim((string) (is_array($value) ? ($value['value'] ?? $value['min'] ?? '') : $value)));
      // Sample-30 (Dec 6, yalesite187): the Date module's date_filter keeps
      // "now" in default_date, not in value, so an Upcoming Events block read
      // as "all" and listed past events.
      if ($v === '' && !empty($f['default_date'])) {
        $v = strtolower(trim((string) $f['default_date']));
      }
      $relative = ($value['type'] ?? '') === 'offset' || $v === 'now' || str_contains($v, 'now') || str_starts_with($v, '+') || str_starts_with($v, '-');
      $op = (string) ($f['operator'] ?? '>=');
      if ($relative) {
        return str_contains($op, '<') ? 'past' : 'future';
      }
      // Loop board (Michael, 2026-12-21, call-dated-talk-lists "upcoming,
      // soonest first"): a recent fixed start date (psychology's colloquia
      // since the start of this academic year) was D7's way to say "this
      // year's talks"; YaleSites lists can't start at a date, so it is an
      // upcoming list. An old one (directedstudies, since 2017) still shows all.
      $since = $v !== '' && !str_contains($op, '<') ? strtotime($v) : FALSE;
      if ($since && $since >= strtotime('-18 months') && $since <= time()) {
        return 'future';
      }
      if ($v !== '') {
        return 'all';
      }
    }
    return 'all';
  }

  /**
   * The YaleSites list a D7 views block becomes, from its name only.
   */
  public static function listBlockFor(string $view_delta): ?string {
    $name = strtolower(explode('-', $view_delta)[0]);
    return match (TRUE) {
      (bool) preg_match('/news|blog|reflection|article|stor(y|ies)/', $name) => 'post_list',
      (bool) preg_match('/calendar|event/', $name) => 'event_list',
      // Day round 18 (bell-lab): a publications list is a Resource View.
      (bool) preg_match('/publication|biblio/', $name) => 'resources',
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
          if ($found = self::fieldVideoUrls($v)) {
            array_push($urls, ...$found);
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
   * The YouTube and Vimeo URLs in one D7 field value, as oEmbed watch URLs.
   *
   * Parity scan (2026-11-03, epe yalesite268): video_embed_field stored
   * http://youtu.be/ID and http://www.youtube.com/watch?v=ID, and core's
   * oEmbed providers only match https, so the video media said "No matching
   * provider found" and rendered empty.
   *
   * @return string[]
   *   Canonical https watch URLs, in the order found.
   */
  public static function fieldVideoUrls(string $value): array {
    $urls = [];
    if (preg_match_all('#https?://(?:www\.)?(?:youtube\.com/watch\?v=[\w-]+|youtu\.be/[\w-]+|vimeo\.com/\d+)#i', $value, $m)) {
      foreach ($m[0] as $raw) {
        if ($url = HtmlToLayoutBuilder::videoUrl($raw)) {
          $urls[] = $url;
        }
      }
    }
    return $urls;
  }

  /**
   * What kind of media a D7 file is, by its extension: audio, video or NULL.
   *
   * Media ruling (Michael, 2026-12-18, yalesites-org/d7-migration#44): an
   * audio file goes in an Audio Player; a video file YaleSites can't host
   * is listed for the owner to re-upload to YouTube or Vimeo.
   */
  public static function mediaFileKind(string $uri): ?string {
    $path = strtolower((string) (parse_url($uri, PHP_URL_PATH) ?: $uri));
    return match (TRUE) {
      (bool) preg_match('/\.(mp3|m4a|wav|aac|oga|ogg)$/', $path) => 'audio',
      (bool) preg_match('/\.(mp4|m4v|mov|webm|avi|wmv|flv|mpe?g|ogv)$/', $path) => 'video',
      default => NULL,
    };
  }

  /**
   * A media item's audio and video files and SoundCloud links, by kind.
   *
   * Media ruling (Michael, 2026-12-18): from the node's file fields (public
   * files only) and its SoundCloud fields (D7 soundcloud module, *_url).
   *
   * @return array
   *   ['audio' => [uri], 'video' => [uri], 'soundcloud' => [url]].
   */
  public static function mediaFiles(int $nid): array {
    $db = self::db();
    $out = ['audio' => [], 'video' => [], 'soundcloud' => []];
    $fields = $db->query("SELECT DISTINCT i.field_name, c.type FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name JOIN {node} n ON n.type = i.bundle
      WHERE n.nid = :n AND i.entity_type = 'node' AND i.deleted = 0 AND c.type IN ('file', 'soundcloud')", [':n' => $nid])->fetchAllKeyed();
    foreach ($fields as $field => $ftype) {
      $table = "field_data_$field";
      if (!preg_match('/^field_[a-z0-9_]+$/', (string) $field) || !$db->schema()->tableExists($table)) {
        continue;
      }
      if ($ftype === 'soundcloud') {
        if ($db->schema()->fieldExists($table, "{$field}_url")) {
          foreach ($db->query("SELECT {$field}_url FROM {{$table}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol() as $url) {
            if (preg_match('#^https?://(www\.)?soundcloud\.com/\S+#i', trim((string) $url))) {
              $out['soundcloud'][] = trim((string) $url);
            }
          }
        }
        continue;
      }
      foreach ($db->query("SELECT fm.uri FROM {{$table}} f JOIN {file_managed} fm ON fm.fid = f.{$field}_fid WHERE f.entity_type = 'node' AND f.entity_id = :n AND f.deleted = 0 ORDER BY f.delta", [':n' => $nid])->fetchCol() as $uri) {
        if (($kind = self::mediaFileKind((string) $uri)) !== NULL) {
          $out[$kind][] = (string) $uri;
        }
      }
    }
    return array_map(static fn($l) => array_values(array_unique($l)), $out);
  }

  /**
   * The SoundCloud track or playlist in a SoundCloud oEmbed answer.
   *
   * SoundCloud's oEmbed "html" names it as api.soundcloud.com/tracks/123
   * (URL-encoded or not).
   *
   * @return array|null
   *   ['tracks' or 'playlists', id], or NULL.
   */
  public static function soundcloudTrack(string $html): ?array {
    $html = rawurldecode(rawurldecode(html_entity_decode($html)));
    return preg_match('#api\.soundcloud\.com/(tracks|playlists)/(\d+)#', $html, $m) ? [$m[1], $m[2]] : NULL;
  }

  /**
   * The SoundCloud player embed code the YaleSites Embed block accepts.
   *
   * The shape of ys_embed's SoundCloud example (Share, Embed, Code).
   */
  public static function soundcloudEmbedCode(string $kind, string $id, string $title = ''): string {
    return '<iframe width="100%" height="166" scrolling="no" frameborder="no" allow="autoplay"'
      . ($title !== '' ? ' title="' . htmlspecialchars($title, ENT_QUOTES) . '"' : '')
      . ' src="https://w.soundcloud.com/player/?url=https%3A//api.soundcloud.com/' . $kind . '/' . $id
      . '&color=%23ff5500&auto_play=false&hide_related=false&show_comments=true&show_user=true&show_reposts=false&show_teaser=true"></iframe>';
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
   * Whether the live D7 homepage draws the front node's body, or NULL.
   *
   * Loop round 6 (psychology): the front node held "Hello World!", but the
   * live homepage shows only its blocks (no main content block), so the
   * text never showed. NULL when the page can't be read.
   */
  public static function liveFrontShowsBody(): ?bool {
    static $shows = FALSE;
    if ($shows !== FALSE) {
      return $shows;
    }
    $host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
    if ($host === '') {
      return $shows = NULL;
    }
    try {
      $html = (string) \Drupal::httpClient()->get("https://$host/", ['timeout' => 30, 'headers' => ['User-Agent' => 'YaleSites D7 migration POC (read-only)']])->getBody();
    }
    catch (\Exception) {
      return $shows = NULL;
    }
    return $shows = HtmlToLayoutBuilder::pageDrawsMain($html, (string) \Drupal::state()->get('ys_migrate_spike.front_nid', ''));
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
   * The live D7 page's HTML for node $nid, once liveBlockIds() fetched it.
   */
  public static function liveHtml(int $nid): string {
    return self::$liveHtml[$nid] ?? '';
  }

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
    // Round 10 (iedl, hindulife): each list row's title comes along (the
    // podcast episodes and video clips came over as bare thumbnails).
    $rows = [];
    foreach ($el->getElementsByTagName('*') as $node) {
      if (preg_match('/(^|\s)views-row(\s|$)/', (string) $node->getAttribute('class'))) {
        $rows[] = $node;
      }
    }
    $videos = [];
    $titles = [];
    foreach ($rows ?: [$el] as $row) {
      $title = $rows ? self::rowTitle($row) : '';
      preg_match_all('#(?:youtube\.com/(?:embed/|watch\?v=)|youtu\.be/)([\w-]{11})|vimeo\.com/(?:video/)?(\d+)#', self::playerUrls($row), $m, PREG_SET_ORDER);
      foreach ($m as $hit) {
        $url = !empty($hit[1]) ? "https://www.youtube.com/watch?v={$hit[1]}" : "https://vimeo.com/{$hit[2]}";
        if (!in_array($url, $videos, TRUE)) {
          $videos[] = $url;
          $titles[$url] = $title;
        }
      }
    }
    $images = [];
    foreach ($el->getElementsByTagName('img') as $img) {
      $src = (string) $img->getAttribute('src');
      if ($src !== '' && !preg_match('#(spacer|icon|logo|\.svg)#i', $src)) {
        $row = $img->parentNode;
        while ($row instanceof \DOMElement && !in_array($row, $rows, TRUE)) {
          $row = $row->parentNode;
        }
        $row = $row instanceof \DOMElement ? $row : NULL;
        $images[] = ['src' => $src, 'alt' => trim((string) $img->getAttribute('alt')), 'title' => $row ? self::rowTitle($row) : ''];
      }
    }
    return ['videos' => $videos, 'images' => $images, 'titles' => $titles];
  }

  /**
   * The video addresses a list row plays, one per line.
   *
   * Dec 7 second pass (yalesite561 books): a YouTube link in a book's
   * write-up made the row a video. Only embedded players (iframe, video,
   * embed, object) count, and a thumbnail image linked to a video (a video
   * field's teaser); a text link in the prose does not.
   */
  public static function playerUrls(\DOMElement $row): string {
    $urls = [];
    foreach (['iframe' => 'src', 'embed' => 'src', 'source' => 'src', 'video' => 'src', 'object' => 'data'] as $tag => $attr) {
      foreach ($row->getElementsByTagName($tag) as $el) {
        $urls[] = (string) $el->getAttribute($attr);
      }
    }
    foreach ($row->getElementsByTagName('a') as $a) {
      if ($a->getElementsByTagName('img')->length && trim($a->textContent) === '') {
        $urls[] = (string) $a->getAttribute('href');
      }
    }
    return implode("\n", $urls);
  }

  /**
   * A D7 views accordion block on the live page, as its title and items.
   *
   * Parity scan (2026-11-03, WGSS /academics): D7 lists of a custom type
   * drawn as a views accordion (each row's title field is the header, the
   * other fields the panel) carried nothing over, as they have no images or
   * videos. They become an Accordion (faq-content, menu-linked-views-pages).
   *
   * @return array
   *   ['title' => the block's heading, 'items' => [['q', 'a']]]; no items
   *   when the block isn't a views accordion.
   */

  /**
   * The rows of a live D7 views block that read as cards, as card HTML.
   *
   * Hub feedback (2026-12-03, archaeology): a homepage list of a custom type
   * (heading, a line of text, one button link per row, no image) is a
   * Custom Cards block, the same as the mini-panel cards (Title IX). The
   * heading's own link is dropped when the row has a separate button link.
   *
   * @return string
   *   '<div data-spike-cards="1"><div>...</div>...</div>', or '' when the
   *   block isn't 2 or more card-shaped rows.
   */
  public static function liveBlockCards(string $html, string $css_id): string {
    if ($html === '' || !str_contains($html, 'views-row')) {
      return '';
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $el = $doc->getElementById($css_id);
    if (!$el) {
      return '';
    }
    $clean = static fn(string $t): string => HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', $t));
    $esc = static fn(string $t): string => htmlspecialchars($t, ENT_NOQUOTES);
    $cards = [];
    foreach ($el->getElementsByTagName('div') as $row) {
      if (!preg_match('/(^|\s)views-row(\s|$)/', (string) $row->getAttribute('class'))) {
        continue;
      }
      $heading = '';
      $heading_node = NULL;
      foreach (['h2', 'h3', 'h4'] as $h) {
        if ($row->getElementsByTagName($h)->length === 1) {
          $heading_node = $row->getElementsByTagName($h)->item(0);
          $heading = $clean($heading_node->textContent);
          break;
        }
      }
      if ($heading === '' || $row->getElementsByTagName('img')->length) {
        return '';
      }
      $button = NULL;
      $heading_link = NULL;
      foreach ($row->getElementsByTagName('a') as $a) {
        if ($heading_node && $heading_node->contains($a)) {
          $heading_link = $a;
        }
        elseif ($button) {
          return '';
        }
        else {
          $button = $a;
        }
      }
      $a = $button ?? $heading_link;
      if (!$a) {
        return '';
      }
      $rest = $row->textContent;
      // The button first: its words can contain the heading's.
      // Loop round 6 (psychology): only the first match goes; the heading's
      // words in the text stay ("The Clinical Psychology area is").
      foreach (array_filter([$button, $heading_node]) as $n) {
        $rest = HtmlToLayoutBuilder::withoutFirst($rest, $n->textContent);
      }
      $text = $clean(html_entity_decode($rest, ENT_QUOTES | ENT_HTML5));
      // Loop round 6 (psychology /research): rows with long text are full
      // teasers, not cards; the card step would drop them (4 of 5 areas lost).
      if (mb_strlen($text) > 300) {
        return '';
      }
      $label = $clean($a->textContent);
      $cards[] = '<div><h3>' . $esc($heading) . '</h3>' . ($text !== '' ? '<p>' . $esc($text) . '</p>' : '')
        . '<p><a href="' . htmlspecialchars((string) $a->getAttribute('href'), ENT_QUOTES) . '">' . $esc($button ? $label : 'Learn more') . '</a></p></div>';
    }
    return count($cards) >= 2 ? '<div data-spike-cards="1">' . implode('', $cards) . '</div>' : '';
  }

  /**
   *
   */
  public static function liveBlockAccordion(string $html, string $css_id): array {
    $none = ['title' => '', 'items' => []];
    if ($html === '' || !str_contains($html, 'views-accordion-header')) {
      return $none;
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $el = $doc->getElementById($css_id);
    if (!$el) {
      return $none;
    }
    $clean = static fn(string $t): string => HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', $t));
    $title = '';
    $items = [];
    foreach ($el->getElementsByTagName('*') as $node) {
      $cls = ' ' . $node->getAttribute('class') . ' ';
      if ($title === '' && preg_match('/^h[2-4]$/i', $node->tagName) && str_contains($cls, ' block-title ')) {
        $title = $clean($node->textContent);
      }
      if (!str_contains($cls, ' views-row ')) {
        continue;
      }
      $q = '';
      $a = '';
      foreach ($node->childNodes as $field) {
        if (!$field instanceof \DOMElement) {
          continue;
        }
        if (str_contains(' ' . $field->getAttribute('class') . ' ', ' views-accordion-header ')) {
          $q = $clean($field->textContent);
          continue;
        }
        // The panel: each field's content, without the views wrappers.
        $content = $field;
        foreach ($field->getElementsByTagName('*') as $inner) {
          if (preg_match('/(^|\s)field-content(\s|$)/', (string) $inner->getAttribute('class'))) {
            $content = $inner;
            break;
          }
        }
        $part = '';
        foreach ($content->childNodes as $c) {
          $part .= $doc->saveHTML($c);
        }
        $part = trim($part);
        if ($clean(strip_tags($part)) !== '') {
          $a .= preg_match('/^</', $part) ? $part : '<p>' . $part . '</p>';
        }
      }
      if ($q !== '') {
        $items[] = ['q' => $q, 'a' => $a];
      }
    }
    return ['title' => $title, 'items' => $items];
  }

  /**
   * A D7 list row's title: its heading or title field, or short row text.
   */
  public static function rowTitle(\DOMElement $row): string {
    $clean = static fn(string $t): string => HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', $t));
    foreach ($row->getElementsByTagName('*') as $node) {
      $tag = strtolower($node->tagName);
      if (in_array($tag, ['h2', 'h3', 'h4', 'h5'], TRUE) || preg_match('/views-field-title\b/', (string) $node->getAttribute('class'))) {
        if (($t = $clean($node->textContent)) !== '') {
          return mb_substr($t, 0, 250);
        }
      }
    }
    $t = $clean($row->textContent);
    return mb_strlen($t) <= 120 ? $t : '';
  }

  /**
   * A D7 list block's own "more" link on the live page ("More news", "View
   * calendar"), as ['href' => ..., 'text' => ...], or NULL.
   */
  public static function moreLink(int $nid, string $css_id): ?array {
    $html = self::$liveHtml[$nid] ?? NULL;
    if (!$html) {
      return NULL;
    }
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $el = $doc->getElementById($css_id);
    return $el ? self::moreLinkIn($el) : NULL;
  }

  /**
   * The "more" link inside a D7 views block element.
   */
  public static function moreLinkIn(\DOMElement $el): ?array {
    $last = NULL;
    foreach ($el->getElementsByTagName('a') as $a) {
      $parent = $a->parentNode;
      $cls = ($parent instanceof \DOMElement ? (string) $parent->getAttribute('class') : '') . ' ' . (string) $a->getAttribute('class');
      $text = HtmlToLayoutBuilder::trimSpace(preg_replace('/\s+/u', ' ', $a->textContent));
      if (str_contains($cls, 'more-link') || preg_match('/^(more|view all|see all|all)\b/i', $text)) {
        $last = ['href' => (string) $a->getAttribute('href'), 'text' => rtrim($text, '. ')];
      }
    }
    return $last && $last['href'] !== '' && $last['text'] !== '' ? $last : NULL;
  }

  /**
   *
   */
  public static function blockCssId(string $module, string $delta): string {
    // Fieldblock names its blocks after the field, not the hashed delta.
    if ($module === 'fieldblock') {
      try {
        if ($f = self::fieldblockField($delta)) {
          return 'block-fieldblock-' . strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', implode('-', $f)));
        }
      }
      catch (\Exception) {
      }
    }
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
  public static function headerImageBlocks(int $nid, string $type, bool $is_front, ?array $paths = NULL): array {
    $out = [];
    foreach (self::blocksOn($nid, $type, self::HEADER_REGIONS, $is_front, $paths) as $b) {
      if ($b->module !== 'block' || !($custom = self::customBlock((string) $b->delta))) {
        continue;
      }
      $text = HtmlToLayoutBuilder::trimSpace(html_entity_decode(strip_tags((string) $custom->body)));
      // Round 1 (englishinstitute): a partner logo in the header is not a
      // banner. Only an image wide enough to span the D7 page counts.
      // Board 2026-10-24 (Michael): a header photo that isn't banner shaped
      // (millerlab's group photo) is shown whole, the way D7 showed it.
      $imgs = self::shownImages((string) $custom->body);
      $shape = $text === '' && count($imgs) === 1 ? self::stagedImageShape($imgs[0][1]) : NULL;
      if ($shape) {
        preg_match('/\balt="([^"]*)"/i', $imgs[0][0], $alt);
        $out[] = ['bid' => (string) $b->delta, 'src' => $imgs[0][1], 'alt' => $alt[1] ?? '', 'info' => (string) $custom->info, 'shape' => $shape];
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
