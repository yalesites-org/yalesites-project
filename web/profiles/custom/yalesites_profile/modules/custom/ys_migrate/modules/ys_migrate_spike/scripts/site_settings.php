<?php

/**
 * @file
 * SPIKE (POC round 2): D7 site-level settings to YaleSites settings.
 *
 * Run by the POC runner around the migration:
 *   drush scr <module>/scripts/site_settings.php -- pre  <host> <files_path>
 *   drush scr <module>/scripts/site_settings.php -- post <host> <files_path>
 *
 * pre:  site name, slogan, email, global theme (from the D7 accent color),
 *       social links, Google Analytics, and the D7 front page nid (in state,
 *       for the converter).
 * post: front page, header (basic or mega, from the menu levels the live D7
 *       header shows) and footer (mega when the D7 footer has content, mapped
 *       onto the mega footer's text, link columns and logos).
 *
 * Prints one JSON line: what was set, and why, for the run report.
 *
 * Michael's rulings (2026-10-23): theme and palette are automated (low risk);
 * the footer is sensed: content in the D7 footer means a mega footer, mapped
 * as closely as it can be.
 */

use Drupal\Core\Cache\Cache;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FieldShown;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonNode;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;
use Drupal\layout_builder\Section;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Database\Database;
use Drupal\Component\Serialization\Yaml;
use Drupal\layout_builder\SectionComponent;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\DocumentUsed;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExternalRedirect;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ListLabel;
use Drupal\ys_views_basic\ViewsBasicManager;

$phase = $extra[0] ?? 'pre';
$host = $extra[1] ?? '';
// Front-end signals from the live D7 homepage (poc/d7probe.cjs), base64 JSON.
$probe = json_decode(base64_decode($extra[3] ?? '') ?: '{}', TRUE) ?: [];
$d7 = Database::getConnection('default', 'd7_spike');
$out = ['phase' => $phase, 'set' => [], 'notes' => []];

$var = static function (string $name) use ($d7) {
  $v = $d7->query('SELECT value FROM {variable} WHERE name = :n', [':n' => $name])->fetchField();
  return $v === FALSE ? NULL : @unserialize($v, ['allowed_classes' => FALSE]);
};
$set = static function (string $config, string $key, $value, string $why = '') use (&$out) {
  $c = \Drupal::configFactory()->getEditable($config);
  if ($c->isNew()) {
    // Start from the module's install defaults: saving one key into a new
    // config dropped the rest (board: site search vanished from the header).
    $module = explode('.', $config)[0];
    $file = \Drupal::service('extension.list.module')->getPath($module) . "/config/install/$config.yml";
    if (is_file($file)) {
      $c->setData(Yaml::decode(file_get_contents($file)));
    }
  }
  $c->set($key, $value)->save();
  $out['set']["$config:$key"] = ['value' => $value, 'why' => $why];
};

/**
 * Hex to [h, s, l] (h 0-360, s and l 0-1).
 */
$hsl = static function (string $hex): array {
  $hex = ltrim($hex, '#');
  [$r, $g, $b] = array_map(static fn($c) => hexdec($c) / 255, str_split(strlen($hex) === 3 ? preg_replace('/(.)/', '$1$1', $hex) : $hex, 2));
  $max = max($r, $g, $b);
  $min = min($r, $g, $b);
  $l = ($max + $min) / 2;
  $d = $max - $min;
  if ($d == 0) {
    return [0, 0, $l];
  }
  $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
  $h = match ($max) {
    $r => fmod(($g - $b) / $d + 6, 6),
    $g => ($b - $r) / $d + 2,
    default => ($r - $g) / $d + 4,
  } * 60;
  return [$h, $s, $l];
};

if ($phase === 'pre') {
  \Drupal::state()->set('ys_migrate_spike.host', $host);
  \Drupal::state()->delete('ys_migrate_spike.collections');
  \Drupal::state()->delete('ys_migrate_spike.reusable');
  \Drupal::state()->delete('ys_migrate_spike.footer_contact');
  \Drupal::state()->delete('ys_migrate_spike.footer_logos');
  // Rule gaps (Michael, 2026-12-03, terms): which D7 vocabularies went where.
  \Drupal::state()->delete('ys_migrate_spike.vocab_targets');
  // Local POC only: PHP warnings stay in the log, not on the page, so board
  // screenshots show what visitors see (production hides them too). The atomic
  // resource-thumbnail warning they showed is platform ticket 01.
  \Drupal::configFactory()->getEditable('system.logging')->set('error_level', 'hide')->save();
  // Per-type image float read from a sample live D7 page (poc/d7probe.cjs).
  \Drupal::state()->set('ys_migrate_spike.lead_float', array_filter($probe['leadFloat'] ?? []));
  // Round 4 (urbanization): per type, whether the full D7 page shows the image
  // field at all (FALSE when D7 hides it).
  \Drupal::state()->set('ys_migrate_spike.lead_shown', $probe['leadShown'] ?? []);
  // Board 2026-10-24: image sizes as live D7 draws them on the homepage.
  \Drupal::state()->set('ys_migrate_spike.shown_sizes', $probe['shownSizes'] ?? []);
  // Rule gaps (Michael, 2026-12-03, linked-documents-only): the documents
  // something on the site uses: file fields on nodes (file_usage), links in
  // node text (every text field, by files path or public:// URI) and menu
  // links. spike_files and spike_documents skip the others (DocumentUsed).
  $files_path = trim((string) ($extra[2] ?? 'sites/default/files'), '/');
  $used = ['fids' => [], 'uris' => []];
  if ($d7->schema()->tableExists('file_usage')) {
    // Dec 7 (bug review finding 2): every entity type, not only nodes (a file
    // field inside a field collection or paragraph is used by that item).
    // Michael (approvals board, 2026-12-19): files people uploaded through a
    // D7 site form (webform submissions, yalesite471's 56 senior essays) are
    // left behind, so a webform's use doesn't count; text linking to one
    // still does. They're listed with the documents nothing links to.
    $used['fids'] = DocumentUsed::usageFids($d7);
    // Images uploaded through a form stay behind too (DocumentUsed::keep()).
    $used['form_only'] = DocumentUsed::formOnlyFids($d7);
  }
  $text_tables = $d7->query("SELECT field_name FROM {field_config} WHERE type IN ('text_long', 'text_with_summary', 'text') AND deleted = 0")->fetchCol();
  foreach ($text_tables as $f) {
    if (!preg_match('/^[a-z0-9_]+$/', $f) || !$d7->schema()->tableExists("field_data_$f") || !$d7->schema()->fieldExists("field_data_$f", "{$f}_value")) {
      continue;
    }
    // Dec 7 (bug review finding 2): text in any entity (field collections and
    // paragraphs are rendered into page bodies), not only nodes and blocks.
    foreach ($d7->query("SELECT {$f}_value FROM {field_data_$f} WHERE {$f}_value LIKE '%files/%' OR {$f}_value LIKE '%public://%'")->fetchCol() as $html) {
      array_push($used['uris'], ...DocumentUsed::linkedUris((string) $html, $files_path));
    }
  }
  // Dec 7 (bug review finding 2): D7 link fields that hold a file URL.
  foreach ($d7->query("SELECT field_name FROM {field_config} WHERE type = 'link_field' AND deleted = 0")->fetchCol() as $f) {
    if (!preg_match('/^[a-z0-9_]+$/', $f) || !$d7->schema()->tableExists("field_data_$f") || !$d7->schema()->fieldExists("field_data_$f", "{$f}_url")) {
      continue;
    }
    foreach ($d7->query("SELECT {$f}_url FROM {field_data_$f} WHERE {$f}_url LIKE '%files/%' OR {$f}_url LIKE '%public://%'")->fetchCol() as $url) {
      $url = (string) $url;
      array_push($used['uris'], ...DocumentUsed::linkedUris(preg_match('#^(https?:)?//#i', $url) ? $url : '/' . ltrim($url, '/'), $files_path));
    }
  }
  if ($d7->schema()->tableExists('block_custom')) {
    foreach ($d7->query("SELECT body FROM {block_custom} WHERE body LIKE '%files/%'")->fetchCol() as $html) {
      array_push($used['uris'], ...DocumentUsed::linkedUris((string) $html, $files_path));
    }
  }
  foreach ($d7->query("SELECT link_path FROM {menu_links} WHERE link_path LIKE '%files/%' AND hidden = 0")->fetchCol() as $link) {
    array_push($used['uris'], ...DocumentUsed::linkedUris('/' . ltrim((string) $link, '/'), $files_path));
  }
  $used['uris'] = array_values(array_unique($used['uris']));
  \Drupal::state()->set('ys_migrate_spike.used_documents', $used);
  // Section rules board (Michael, 2026-12-03): which side each D7 sidebar
  // region is drawn on (sidebars), whether a rule divides it from the main
  // column (dividers), and blocks drawn as full-width colored bands (colors).
  \Drupal::state()->set('ys_migrate_spike.sidebar_sides', array_filter((array) ($probe['sidebarSides'] ?? [])));
  \Drupal::state()->set('ys_migrate_spike.sidebar_rule', !empty($probe['sidebarRule']));
  \Drupal::state()->set('ys_migrate_spike.bands', array_filter((array) ($probe['bands'] ?? [])));
  // Per-site overrides Michael approved (poc/overrides.json), passed in by the runner.
  \Drupal::state()->set('ys_migrate_spike.banner_heading', (string) ($probe['override']['banner_heading'] ?? ''));
  // Demo board round 3 (Michael, Dec 8): which styled lines on which pages
  // are headings and which are emphasized text, decided before the run
  // (poc/overrides.json "styled_lines": D7 path => [{match, as}]). No model
  // runs during the migration; this is a recorded decision list.
  \Drupal::state()->set('ys_migrate_spike.styled_lines', (array) ($probe['override']['styled_lines'] ?? []));
  // Demo board round 3 (finding 6): how each homepage view was laid out on
  // the live D7 page (side by side or stacked), for its View block display.
  \Drupal::state()->set('ys_migrate_spike.views_layout', (array) ($probe['viewsLayout'] ?? []));

  // --- Which D7 types become posts (board: "Reflections" are blog posts).
  $types = $d7->query('SELECT type, COUNT(*) n FROM {node} WHERE status = 1 GROUP BY type')->fetchAllKeyed();
  $map = [];
  $people_landing = [];
  // Open-calls board (Michael, 2026-10-29, babysitting-directory): types the
  // board left out for this site (poc/overrides.json) don't migrate.
  $left_out = TypeMap::leftOut($types, $probe['override'] ?? []);
  // Michael (approvals board, 2026-12-19, light.yale.edu's fellows): types
  // D7 hid from the public (poc/overrides.json "unpublish_types") migrate as
  // usual, every item unpublished (post phase).
  \Drupal::state()->set('ys_migrate_spike.unpublish_types', TypeMap::unpublishedTypes($types, $probe['override'] ?? []));
  foreach ($types as $type => $n) {
    if (isset($left_out[$type])) {
      continue;
    }
    if (preg_match('/^(news|blog|blogs?_post|reflections?|articles?|stor(y|ies))$/', $type)) {
      $map[$type] = 'post';
    }
    // Michael's ruling R3 (hub feedback 2026-10-27, Title IX coordinators): a
    // node type for people becomes profiles, when it has a person's fields.
    // Overnight regression (2026-10-28): the prefix rule also caught
    // faculty_interest_groups (yalesite801, affinity groups) and
    // faculty_staff_and_families_overv (yalesite48, overview pages).
    elseif (preg_match('/^(person|persons|people|staff|faculty|team|members?|directory|profiles?)$|_(person|people|staff|faculty|coordinators?|members?|directory)(_\d{4})?$|^(staff|faculty|people)_/', $type)
      && !preg_match('/group|overv|interest|page|resource|news|event|program|course|landing|info/', $type)) {
      // Michael (chat 2026-11-13, andovernewton faculty_and_staff): a people
      // type that holds a list of people (paragraphs or a field collection)
      // is a people landing page: a Page with a profile View, never a Profile.
      $lists = $d7->query("SELECT COUNT(*) FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type IN ('paragraphs', 'field_collection')", [':b' => $type])->fetchField();
      if ($lists) {
        $people_landing[$type] = TRUE;
        continue;
      }
      $pick = PersonNode::picks($type);
      if ($pick['position'] || $pick['email'] || $pick['photo']) {
        $map[$type] = 'profile';
      }
    }
  }
  // Courses ruling (Michael, night-calls board 2026-10-25): D7 courses come
  // over as pages, in a "Courses" content collection (post phase).
  // Ask-once-then-rule (Michael, 2026-10-27): page-like custom types
  // (academics_page, name_use_page, landing_page, book) become pages too.
  $type_fields = [];
  foreach ($d7->query("SELECT i.bundle, i.field_name, c.type FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
    WHERE i.entity_type = 'node' AND i.deleted = 0")->fetchAll() as $fi) {
    $type_fields[$fi->bundle][$fi->field_name] = $fi->type;
  }
  $page_map = array_diff_key(TypeMap::pageMap($types, $type_fields), $map, $left_out);
  $page_body = [];
  foreach (array_keys($people_landing) as $ptype) {
    $page_map[$ptype] = 'page';
    // Its one long text field (a page blurb) is the body, when it has one.
    $long = array_keys(array_filter($type_fields[$ptype] ?? [], static fn($t) => in_array($t, ['text_with_summary', 'text_long'], TRUE)));
    if (!isset($type_fields[$ptype]['body']) && count($long) === 1) {
      $page_body[$ptype] = $long[0];
    }
    $out['notes'][] = sprintf('People landing type "%s" came over as pages with its people list under the body (Michael, chat 2026-11-13).', $ptype);
  }
  foreach (array_keys($page_map) as $ptype) {
    if ($ptype === 'course' || isset($people_landing[$ptype])) {
      continue;
    }
    $body_field = (string) TypeMap::pageLikeBody($ptype, $type_fields[$ptype] ?? []);
    if ($body_field !== 'body') {
      $page_body[$ptype] = $body_field;
    }
    $dropped = array_keys(array_filter($type_fields[$ptype] ?? [], static fn($t, $f) => $f !== $body_field && !in_array($t, ['text', 'text_long', 'text_with_summary', 'link_field', 'email', 'list_text', 'list_integer', 'number_integer', 'datetime', 'date', 'datestamp', 'taxonomy_term_reference', 'entityreference', 'file'], TRUE), ARRAY_FILTER_USE_BOTH));
    $out['notes'][] = sprintf('Page-like D7 type "%s" (%d published) came over as pages, each at its D7 URL (ask-once-then-rule)%s%s%s.', $ptype, $types[$ptype],
      $body_field !== 'body' ? ", with \"$body_field\" as the body" : '',
      $ptype === 'book' ? '; the D7 book outline (its page order and parent pages) was not kept' : '',
      $dropped ? '; fields not carried over: ' . implode(', ', $dropped) : '');
  }
  \Drupal::state()->set('ys_migrate_spike.page_body', $page_body);
  $map += $page_map;
  // Batch-3 calls board (Michael, 2026-11-02, menu-linked-views-pages): a D7
  // type no rule maps, listed by a Views page the main menu links to
  // (greenchemistry's research, education and outreach; eall's galleries),
  // comes over to match what D7 showed. An accordion list: no nodes, the
  // list page becomes an Accordion (post phase). Items with a multi-image
  // field: no nodes either, the list page holds a Gallery per item
  // (eall-galleries-one-page, Michael, Nov 2 evening board). Items with an
  // image and a date: posts. Anything else: pages. The list page is built in
  // post.
  $listed = [];
  $menu_paths = array_flip($d7->query("SELECT link_path FROM {menu_links} WHERE menu_name = 'main-menu' AND hidden = 0")->fetchCol());
  $cardinality = $d7->query("SELECT field_name, cardinality FROM {field_config} WHERE deleted = 0")->fetchAllKeyed();
  foreach ($d7->query("SELECT v.name, d.id, d.display_options, (SELECT d2.display_options FROM {views_display} d2 WHERE d2.vid = v.vid AND d2.id = 'default') AS default_options
    FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE d.display_plugin = 'page' AND v.base_table = 'node'")->fetchAll() as $vd) {
    $vopts = (@unserialize((string) $vd->display_options, ['allowed_classes' => FALSE]) ?: []) + (@unserialize((string) $vd->default_options, ['allowed_classes' => FALSE]) ?: []);
    if (!isset($menu_paths[(string) ($vopts['path'] ?? '')]) || D7Context::listBlockFor((string) $vd->name . '-' . $vd->id) || D7Context::listBlockFor((string) $vd->name)
      || preg_match('/people|faculty|staff|directory|profile|faq|question|course/', $vd->name . ' ' . ($vopts['path'] ?? ''))) {
      continue;
    }
    foreach (array_keys((array) ($vopts['filters']['type']['value'] ?? [])) as $vtype) {
      if (isset($map[$vtype]) || isset($left_out[$vtype]) || isset($listed[$vtype]) || !isset($types[$vtype])
        || in_array($vtype, ['page', 'event', 'publications', 'rotating_feature', 'rotating_header_image', 'webform', 'course'], TRUE)) {
        continue;
      }
      $tf = $type_fields[$vtype] ?? [];
      $images = array_keys(array_filter($tf, static fn($t) => $t === 'image'));
      $multi = array_filter($images, static fn($f) => (int) ($cardinality[$f] ?? 1) !== 1);
      $dated = array_filter($tf, static fn($t) => in_array($t, ['datetime', 'date', 'datestamp'], TRUE));
      $listed[$vtype] = ($vopts['style_plugin'] ?? '') === 'views_accordion' ? 'accordion' : ($multi ? 'galleries' : ($images && $dated ? 'post' : 'page'));
      // Loop round 7 (naturewalk): the one-page-of-galleries rule is for
      // photo items. Trees with long write-ups each became a Gallery on one
      // page (their text lost), and 200 Galleries overflowed the page's
      // layout so the build stopped. Items with their own text get a page
      // each with their Gallery, and a list page (call-galleries).
      if ($listed[$vtype] === 'galleries' && $d7->schema()->tableExists('field_data_body')) {
        $bodies = $d7->query("SELECT b.body_value FROM {node} n JOIN {field_data_body} b ON b.entity_type = 'node' AND b.entity_id = n.nid AND b.deleted = 0 AND b.delta = 0
          WHERE n.type = :t AND n.status = 1", [':t' => $vtype])->fetchCol();
        if (HtmlToLayoutBuilder::itemsCarryText(array_map(static fn($b) => str_word_count(strip_tags((string) $b)), $bodies), (int) ($types[$vtype] ?? 0))) {
          $listed[$vtype] = 'gallery';
        }
      }
      if (!in_array($listed[$vtype], ['accordion', 'galleries'], TRUE)) {
        $map[$vtype] = $listed[$vtype] === 'post' ? 'post' : 'page';
      }
      $out['notes'][] = sprintf('D7 type "%s" (%d published) is listed by the menu-linked Views page /%s: %s (menu-linked-views-pages ruling).', $vtype, $types[$vtype], $vopts['path'],
        ['accordion' => 'D7 showed it as an accordion, so the list page becomes an Accordion and each item\'s URL redirects there', 'gallery' => 'its items carry their own text, so each came over as a page with its images as a Gallery, and the list page lists them (call-galleries)', 'galleries' => 'no item pages; the list page holds a Gallery per item, newest first under its title and date, and each item\'s URL redirects there (eall-galleries-one-page)', 'post' => 'items came over as posts, and the list page is a Post View of their category', 'page' => 'each item came over as a page, and the list page shows them as cards'][$listed[$vtype]]);
    }
  }
  // The same for a main menu link straight to one node of such a type
  // (environmentalhumanities' Resources link to a single gallery): it comes
  // over as a page (with its Gallery) or a post, so the link has a target.
  $bare_host = preg_quote(preg_replace('/^www\./', '', strtolower($host)), '#');
  foreach (array_keys($menu_paths) as $mpath) {
    $mpath = trim(preg_replace('#^https?://(?:www\.)?' . $bare_host . '#i', '', (string) $mpath), '/');
    $source = preg_match('#^node/\d+$#', $mpath) ? $mpath : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a', [':a' => $mpath])->fetchField();
    $mtype = preg_match('#^node/(\d+)$#', $source, $nm) ? (string) $d7->query('SELECT type FROM {node} WHERE nid = :n AND status = 1', [':n' => $nm[1]])->fetchField() : '';
    if ($mtype === '' || isset($map[$mtype]) || isset($left_out[$mtype]) || isset($listed[$mtype])
      || in_array($mtype, ['page', 'event', 'publications', 'rotating_feature', 'rotating_header_image', 'webform', 'course'], TRUE)) {
      continue;
    }
    $tf = $type_fields[$mtype] ?? [];
    $images = array_keys(array_filter($tf, static fn($t) => $t === 'image'));
    $multi = array_filter($images, static fn($f) => (int) ($cardinality[$f] ?? 1) !== 1);
    $dated = array_filter($tf, static fn($t) => in_array($t, ['datetime', 'date', 'datestamp'], TRUE));
    $listed[$mtype] = $multi ? 'gallery' : ($images && $dated ? 'post' : 'page');
    $map[$mtype] = $listed[$mtype] === 'post' ? 'post' : 'page';
    $out['notes'][] = sprintf('D7 type "%s" (%d published) has a main menu link to one of its items (/%s): its items came over as %s (menu-linked-views-pages ruling).', $mtype, $types[$mtype] ?? 0, $mpath,
      ['gallery' => 'pages, each with its images as a Gallery', 'post' => 'posts', 'page' => 'pages'][$listed[$mtype]]);
  }
  // Call-galleries (Michael, loop-bucket board 2026-12-21, "a page per
  // gallery plus a list page"): the Yale template's photo galleries
  // ("slideshow" posts its code-defined /galleries view lists) come over as
  // a page per gallery, each with its photos as a Gallery, at its D7 URL;
  // /galleries lists them as cards (post phase). A site whose homepage is a
  // slideshow node keeps the front-only rule (changlab).
  if (!empty($types['slideshow']) && !isset($map['slideshow']) && !isset($listed['slideshow']) && $d7->schema()->tableExists('menu_router')) {
    $groute = $d7->query("SELECT page_callback, page_arguments FROM {menu_router} WHERE path = 'galleries'")->fetchObject();
    $front_src = (string) $var('site_frontpage');
    $landed_src = trim((string) ($probe['landedPath'] ?? ''), '/');
    $landed_src = $landed_src === '' || preg_match('#^node/\d+$#', $landed_src) ? $landed_src : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $landed_src])->fetchField();
    $front_slideshow = FALSE;
    foreach ([$front_src, $landed_src] as $fsrc) {
      if (preg_match('#^node/(\d+)$#', $fsrc, $fm) && $d7->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $fm[1]])->fetchField() === 'slideshow') {
        $front_slideshow = TRUE;
      }
    }
    if ($groute && !$front_slideshow && HtmlToLayoutBuilder::isTemplateGalleriesRoute((string) $groute->page_callback, (string) $groute->page_arguments)) {
      $listed['slideshow'] = 'gallery';
      $map['slideshow'] = 'page';
      $out['notes'][] = sprintf('D7 photo galleries ("slideshow", %d published) came over as a page per gallery at its D7 URL, each with its photos as a Gallery; /galleries lists them as cards (call-galleries).', $types['slideshow']);
    }
  }
  // Unmigrated-content audit (Michael's rulings, 2026-12-18): types no rule
  // above takes go through the recovery rules (TypeMap::recoveryRule), each
  // type in exactly one. People records: profiles, one Affiliation per type.
  $type_labels = $d7->query('SELECT type, name FROM {node_type}')->fetchAllKeyed();
  $recovery_taken = array_merge(['page', 'event', 'publications', 'rotating_feature', 'rotating_header_image', 'slideshow', 'webform'],
    array_map('strval', array_keys($map)), array_map('strval', array_keys($left_out)), array_map('strval', array_keys($listed)));
  $people_affiliation = [];
  $faq_recovered = [];
  $link_out = [];
  $catalog = [];
  $resource_types = [];
  $media_types = [];
  $event_dates = [];
  foreach (TypeMap::recoveryRules($types, $type_fields, $recovery_taken) as $rtype => $rule) {
    if ($rule === 'people') {
      $map[$rtype] = 'profile';
      $people_affiliation[$rtype] = TypeMap::affiliationName($rtype, (string) ($type_labels[$rtype] ?? ''));
      $out['notes'][] = sprintf('People-like D7 type "%s" (%d published) came over as profiles, each with the Affiliation "%s"; fields with no profile home are lines in the body (people records ruling).',
        $rtype, $types[$rtype], $people_affiliation[$rtype]);
    }
    // FAQ ruling (Michael, 2026-12-18): FAQ items are Accordion items on one
    // FAQ page per site (post phase), not nodes of their own.
    elseif ($rule === 'faq') {
      $faq_recovered[$rtype] = (string) TypeMap::affiliationName($rtype, (string) ($type_labels[$rtype] ?? ''));
      $out['notes'][] = sprintf('FAQ D7 type "%s" (%d published) comes over as Accordion items on one FAQ page (FAQ ruling).', $rtype, $types[$rtype]);
    }
    // News-like and feed-copy rulings (Michael, 2026-12-18): posts. A feed
    // copy links out to its original; a news item only when it is just a link.
    elseif ($rule === 'news' || $rule === 'feed') {
      $map[$rtype] = 'post';
      $link_field = TypeMap::linkField($type_fields[$rtype] ?? []);
      if ($link_field !== NULL) {
        $link_out[$rtype] = ['field' => $link_field, 'always' => $rule === 'feed'];
      }
      $out['notes'][] = $rule === 'feed'
        ? sprintf('Feed copy D7 type "%s" (%d published) came over as posts%s (feed copies ruling).', $rtype, $types[$rtype], $link_field !== NULL ? ", each linking out to its original (\"$link_field\")" : '; it has no link field, so they don\'t link out')
        : sprintf('News-like D7 type "%s" (%d published) came over as posts%s (news-like ruling).', $rtype, $types[$rtype], $link_field !== NULL ? "; items that are only a link go straight to it (\"$link_field\" as External Source)" : '');
    }
    // Catalog records ruling (Michael, 2026-12-18): the courses rule made
    // general. One page per item at its D7 URL, its fields as lines under the
    // description, and its D7 list page a content collection (post phase).
    elseif ($rule === 'catalog' && D7Context::onlyShownInside((string) $rtype)) {
      // Loop board (Michael, 2026-12-21, call-contact-info-pages "no pages
      // for them"): records D7 only showed as boxes inside other pages get
      // no pages; the boxes still come over on the pages that had them.
      $left_out[$rtype] = sprintf('D7 type "%s" (%d published) only showed as boxes inside other pages: no pages made for its records; the boxes come over on those pages (call-contact-info-pages).', $rtype, $types[$rtype]);
    }
    elseif ($rule === 'catalog') {
      $map[$rtype] = 'page';
      $catalog[$rtype] = TypeMap::affiliationName($rtype, (string) ($type_labels[$rtype] ?? ''));
      $body_field = TypeMap::recoveryBody($type_fields[$rtype] ?? []);
      if ($body_field !== NULL && $body_field !== 'body') {
        $page_body[$rtype] = $body_field;
      }
      // Event-like ruling (Michael, 2026-12-18): an event-like type whose
      // date is free text stays pages, as catalog records.
      $out['notes'][] = sprintf('Catalog D7 type "%s" (%d published) came over as pages, each at its D7 URL, with its fields as lines under the description%s (catalog records ruling).',
        $rtype, $types[$rtype], TypeMap::eventLike($rtype) ? '; event-like, but with no date field, so not events' : '');
    }
    // Publications ruling (Michael, 2026-12-18, yalesites-org/d7-migration#42):
    // a Resource per item with Publication Info from the type's own fields
    // (TypeMap::resourcePicks); a Bibliography module entry also reads the
    // module's tables (spike_resources source). Fields with no Resource home
    // are listed.
    elseif ($rule === 'resource') {
      $map[$rtype] = 'resource';
      $resource_types[$rtype] = TypeMap::resourcePicks($type_fields[$rtype] ?? []);
      $unhomed = TypeMap::unhomed($type_fields[$rtype] ?? [], $resource_types[$rtype]);
      if ($rtype === 'biblio' && $d7->schema()->tableExists('biblio')) {
        $sample = (array) ($d7->query('SELECT * FROM {biblio} LIMIT 1')->fetchAssoc() ?: []);
        foreach (array_keys($sample) as $col) {
          if (in_array($col, ResourceInfo::BIBLIO_MAPPED, TRUE) || in_array($col, ResourceInfo::BIBLIO_SYSTEM, TRUE) || !preg_match('/^[a-z0-9_]+$/', (string) $col)) {
            continue;
          }
          if ($d7->query("SELECT 1 FROM {biblio} b JOIN {node} n ON n.vid = b.vid WHERE n.status = 1 AND b.$col IS NOT NULL AND b.$col <> '' AND b.$col <> '0' LIMIT 1")->fetchField()) {
            $unhomed[] = (string) $col;
          }
        }
        // Michael (approvals board, 2026-12-19): the publication type
        // (biblio_type) is the Resource's Category now, so it has a home.
        if ($d7->schema()->tableExists('biblio_keyword') && $d7->query('SELECT 1 FROM {biblio_keyword} LIMIT 1')->fetchField()) {
          $unhomed[] = 'keywords (biblio_keyword)';
        }
      }
      // Michael (approvals board, 2026-12-19): long text fields with no
      // Resource home are labeled sections under the body (ExtraFields).
      // A field D7 hid on the page stays listed (ExtraFields skips it).
      $sectioned = array_values(array_filter(TypeMap::sectionFields($type_fields[$rtype] ?? [], $resource_types[$rtype]), static fn($sf) => FieldShown::shown(
        @unserialize((string) $d7->query("SELECT data FROM {field_config_instance} WHERE entity_type = 'node' AND bundle = :b AND field_name = :f AND deleted = 0", [':b' => $rtype, ':f' => $sf])->fetchField(), ['allowed_classes' => FALSE]) ?: [])));
      $unhomed = array_values(array_diff($unhomed, $sectioned));
      $out['notes'][] = sprintf('Publication D7 type "%s" (%d published) came over as resources, with Publication Info where D7 had it (publications ruling)%s%s.',
        $rtype, $types[$rtype], $sectioned ? '; long text fields as labeled sections under the body: ' . implode(', ', $sectioned) : '',
        $unhomed ? '; fields with no Resource home, not carried over: ' . implode(', ', $unhomed) : '');
    }
    // Media ruling (Michael, 2026-12-18, yalesites-org/d7-migration#44): a
    // video or podcast item is a page at its D7 URL with its Video block
    // (YouTube, Vimeo) or audio, its description as text, in the page
    // Category "Video" or "Podcast"; a main-menu list of them is a Pages View
    // of that Category (post phase). A video file YaleSites can't host is
    // listed for the owner to re-upload to YouTube or Vimeo.
    elseif ($rule === 'video' || $rule === 'podcast') {
      $map[$rtype] = 'page';
      $media_types[$rtype] = $rule;
      $listed[$rtype] = 'media_view';
      $body_field = TypeMap::recoveryBody($type_fields[$rtype] ?? []);
      if ($body_field !== NULL && $body_field !== 'body') {
        $page_body[$rtype] = $body_field;
      }
      $out['notes'][] = sprintf('%s D7 type "%s" (%d published) came over as pages, each at its D7 URL with its %s and its description as text, in the page Category "%s" (media ruling).',
        $rule === 'video' ? 'Video' : 'Podcast', $rtype, $types[$rtype], $rule === 'video' ? 'video in a Video block' : 'audio in an Audio Player or SoundCloud Embed', $rule === 'video' ? 'Video' : 'Podcast');
      $self_hosted = [];
      foreach ($d7->query('SELECT nid, title FROM {node} WHERE type = :t AND status = 1 ORDER BY nid', [':t' => $rtype])->fetchAllKeyed() as $mnid => $mtitle) {
        $files = D7Context::mediaFiles((int) $mnid);
        if ($files['video'] && !D7Context::videoUrls((int) $mnid, 0)) {
          $self_hosted[] = sprintf('"%s" (%s)', trim(strip_tags(html_entity_decode((string) $mtitle))), implode(', ', array_map(static fn($u) => rawurldecode(basename((string) $u)), $files['video'])));
        }
      }
      if ($self_hosted) {
        $out['notes'][] = sprintf('Self-hosted video (media ruling): %d "%s" item(s) had a video file stored on the old site, which YaleSites can\'t host; listed for re-upload to YouTube or Vimeo: %s.',
          count($self_hosted), $rtype, implode('; ', $self_hosted));
      }
    }
    // Photo items (media ruling): no pages of their own; their images are a
    // Gallery on the main-menu list page that showed them (post phase).
    elseif ($rule === 'photo') {
      $media_types[$rtype] = 'photo';
      $listed[$rtype] = 'photos';
    }
    // Event-like ruling (Michael, 2026-12-18): Events, the start from the
    // type's date field. Fields with no Event home are lines under the
    // description; images other than the event image don't come over.
    elseif ($rule === 'event') {
      $map[$rtype] = 'event';
      $event_dates[$rtype] = (string) TypeMap::eventDateField($type_fields[$rtype] ?? []);
      $out['notes'][] = sprintf('Event-like D7 type "%s" (%d published) came over as events, each starting at its "%s" date (event-like ruling).',
        $rtype, $types[$rtype], $event_dates[$rtype]);
    }
    // Page-like ruling (Michael, 2026-12-18): ordinary pages at their D7
    // URLs, with no cap on extra fields (they are lines under the body).
    elseif ($rule === 'page') {
      $map[$rtype] = 'page';
      $body_field = TypeMap::recoveryBody($type_fields[$rtype] ?? []);
      if ($body_field !== NULL && $body_field !== 'body') {
        $page_body[$rtype] = $body_field;
      }
      $out['notes'][] = sprintf('Page-like D7 type "%s" (%d published) came over as pages, each at its D7 URL%s; its other fields are lines under the body (page-like ruling).',
        $rtype, $types[$rtype], $body_field === NULL ? ', with no body field' : ($body_field !== 'body' ? ", with \"$body_field\" as the body" : ''));
    }
  }
  // Publications ruling (Michael, 2026-12-18): a type whose items a Resource
  // type names as its authors (JIE's book_author) folds into those
  // Resources as their authors; no items of its own.
  $folded_authors = [];
  foreach ($resource_types as $rtype => $picks) {
    foreach ((array) ($picks['authors'] ?? []) as $af) {
      if (($type_fields[$rtype][$af] ?? '') !== 'entityreference' || !preg_match('/^[a-z0-9_]+$/', (string) $af) || !$d7->schema()->tableExists("field_data_$af")) {
        continue;
      }
      $refs = $d7->query("SELECT n.type, COUNT(DISTINCT n.nid) FROM {field_data_$af} f JOIN {node} n ON n.nid = f.{$af}_target_id
        WHERE f.entity_type = 'node' AND f.bundle = :b AND f.deleted = 0 GROUP BY n.type", [':b' => $rtype])->fetchAllKeyed();
      foreach (TypeMap::foldedAuthorTypes($refs, array_merge(array_map('strval', array_keys($map)), array_map('strval', array_keys($left_out)))) as $atype) {
        $folded_authors[$atype] = $rtype;
        $out['notes'][] = sprintf('D7 type "%s" (%d published) folded into "%s": the %d people named on them are their authors, not items of their own (publications ruling).',
          $atype, $types[$atype] ?? 0, $rtype, $refs[$atype]);
      }
    }
  }
  \Drupal::state()->set('ys_migrate_spike.resource_types', $resource_types);
  // Loop board (Michael, 2026-12-21, call-people-types): when a site has
  // more than one D7 people type (Nursing's faculty, staff and person), each
  // gets its own Affiliation, so a list of one type shows only its people.
  $profile_types = array_keys(array_filter($map, static fn($b) => $b === 'profile'));
  if (count($profile_types) > 1) {
    foreach ($profile_types as $pt) {
      $people_affiliation[$pt] ??= TypeMap::affiliationName((string) $pt, (string) ($type_labels[$pt] ?? ''));
    }
    $out['notes'][] = sprintf('People types: %d D7 people types became profiles, each with its own Affiliation (%s) (call-people-types).', count($profile_types),
      implode(', ', array_map(static fn($t) => "$t: " . $people_affiliation[$t], $profile_types)));
  }
  \Drupal::state()->set('ys_migrate_spike.people_affiliation', $people_affiliation);
  \Drupal::state()->set('ys_migrate_spike.faq_types', $faq_recovered);
  \Drupal::state()->set('ys_migrate_spike.link_out', $link_out);
  \Drupal::state()->set('ys_migrate_spike.catalog_types', $catalog);
  \Drupal::state()->set('ys_migrate_spike.media_types', $media_types);
  \Drupal::state()->set('ys_migrate_spike.event_date_fields', $event_dates);
  \Drupal::state()->set('ys_migrate_spike.page_body', $page_body);
  \Drupal::state()->set('ys_migrate_spike.listed_types', $listed);
  \Drupal::state()->set('ys_migrate_spike.type_map', $map + ['news' => 'post']);
  $out['set']['state:type_map'] = ['value' => $map, 'why' => 'D7 types that read as posts, profiles or pages'];
  $out['notes'] = array_merge($out['notes'], array_values($left_out));
  // Open-calls board (Michael, 2026-10-29, webforms): D7 webforms aren't
  // rebuilt. Each published one is listed for the owner: its fields and who
  // it emailed (links to them lose the link in post, text kept).
  $webforms = [];
  if ($d7->schema()->tableExists('webform_component') && $d7->schema()->tableExists('webform_emails')) {
    $required = $d7->schema()->fieldExists('webform_component', 'required') ? 'required' : 'mandatory';
    $enabled = $d7->schema()->fieldExists('webform_emails', 'status') ? ' AND status = 1' : '';
    foreach ($d7->query("SELECT nid, title FROM {node} WHERE type = 'webform' AND status = 1 ORDER BY nid")->fetchAllKeyed() as $wnid => $wtitle) {
      $alias = (string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$wnid"])->fetchField();
      $components = $d7->query("SELECT cid, name, type, $required AS required FROM {webform_component} WHERE nid = :n ORDER BY weight, cid", [':n' => $wnid])->fetchAll(\PDO::FETCH_ASSOC);
      $emails = $d7->query("SELECT email FROM {webform_emails} WHERE nid = :n$enabled ORDER BY eid", [':n' => $wnid])->fetchCol();
      $webforms[] = HtmlToLayoutBuilder::webformNote((string) $wtitle, '/' . ($alias !== '' ? $alias : "node/$wnid"), $components, $emails);
    }
  }
  $out['notes'] = array_merge($out['notes'], $webforms);
  $handled = array_merge(['page', 'event', 'publications', 'rotating_feature', 'rotating_header_image', 'slideshow'], array_keys($map), array_keys($left_out), array_keys($listed), array_keys($faq_recovered), array_keys($folded_authors), $webforms ? ['webform'] : []);
  foreach ($types as $type => $n) {
    if (!in_array($type, $handled, TRUE) && !isset($map[$type])) {
      $out['notes'][] = "D7 content type not migrated: $type ($n published)";
    }
  }

  // --- Site search: on when the D7 site had a search box.
  $searchable = $d7->query("SELECT COUNT(*) FROM {block} WHERE theme = :t AND status = 1 AND module = 'search'", [':t' => (string) $var('theme_default')])->fetchField();
  $set('ys_core.header_settings', 'search.enable_search_form', $searchable ? 1 : 0,
    $searchable ? 'D7 had a search box in its theme' : 'D7 had no search box');

  // --- Header and footer look, from the live D7 homepage (front-end signals).
  $dark = static function (?string $rgb) {
    if (!$rgb || !preg_match('/(\d+),\s*(\d+),\s*(\d+)/', $rgb, $m)) {
      return NULL;
    }
    [$r, $g, $b] = [(int) $m[1], (int) $m[2], (int) $m[3]];
    $l = (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255;
    if ($l > 0.6) {
      return 'one';
    }
    // Dark: blue-leaning gets "Highlight & Yale Blue", otherwise "Action & Dark Gray".
    return $b > $r + 20 && $b > $g ? 'three' : 'two';
  };
  if ($ft = $dark($probe['footerBg'] ?? NULL)) {
    $set('ys_themes.theme_settings', 'footer_theme', $ft, "D7 footer background {$probe['footerBg']}");
  }
  // Demo board (Michael, Dec 8, archaeology): a light header element with a
  // dark band filling most of it (the site name and menu on Yale blue) is a
  // dark header (HtmlToLayoutBuilder::headerColor()).
  [$header_rgb, $header_why] = HtmlToLayoutBuilder::headerColor($probe['headerBg'] ?? NULL, $probe['headerFill'] ?? NULL);
  if ($ht = $dark($header_rgb)) {
    $set('ys_themes.theme_settings', 'header_theme', $ht, $header_why);
  }
  if (($probe['titleAlign'] ?? '') === 'center') {
    $set('ys_core.header_settings', 'nav_position', 'center', 'D7 site title is centered');
  }

  // --- Site information.
  $d7_name = trim((string) $var('site_name'));
  $name = HtmlToLayoutBuilder::siteName($d7_name);
  if ($name !== '') {
    $set('system.site', 'name', $name, $name === $d7_name ? 'D7 site_name' : "D7 site_name \"$d7_name\": the YaleSites brand bar already says Yale University (yale.edu ruling)");
  }
  $slogan = trim((string) $var('site_slogan'));
  if ($slogan !== '') {
    // Core keeps a slogan, but YaleSites' header doesn't show one.
    $set('system.site', 'slogan', $slogan, 'D7 site_slogan (stored; the YaleSites header does not display it)');
    $out['notes'][] = "D7 slogan \"$slogan\" is stored but not shown: the YaleSites header has no tagline.";
  }
  $mail = trim((string) $var('site_mail'));
  if ($mail !== '' && $mail !== 'noreply@yale.edu') {
    $set('system.site', 'mail', $mail, 'D7 site_mail');
  }

  // --- Front page: the converter hides this page's title (spike ruling).
  $front = (string) $var('site_frontpage');
  if (preg_match('#^node/(\d+)$#', $front, $m)) {
    \Drupal::state()->set('ys_migrate_spike.front_nid', $m[1]);
    $out['set']['state:front_nid'] = ['value' => $m[1], 'why' => "D7 site_frontpage $front"];
  }
  else {
    \Drupal::state()->delete('ys_migrate_spike.front_nid');
    $out['notes'][] = "D7 front page is \"$front\" (not a node): set the YaleSites front page by hand.";
  }
  // Round 10 (changlab): when D7's front node is gone and / lands on a
  // "slideshow" node (the site's welcome text with a gallery), that node is
  // the homepage. Only it comes over as a page (spike_front_only).
  \Drupal::state()->delete('ys_migrate_spike.front_extra');
  \Drupal::state()->delete('ys_migrate_spike.front_extra_type');
  $front_type = isset($m[1]) ? (string) $d7->query('SELECT type FROM {node} WHERE nid = :n AND status = 1', [':n' => $m[1]])->fetchField() : '';
  $front_alive = $front_type !== '';
  // Day round 12 (greenchemistry): the front node is a type no migration
  // takes (a custom "home_page"). It comes over as the homepage page. Panels
  // nodes keep their content outside the body, so they stay a known gap.
  $taken = array_merge(['page', 'event', 'publications'], array_keys($map));
  // Demo board (Michael, Dec 8, faculty.yale.edu): a Panels node comes too;
  // its panes are its body (spike_page_body, D7Context::panelsHtml()).
  if ($front_alive && !in_array($front_type, $taken, TRUE)) {
    \Drupal::state()->set('ys_migrate_spike.front_extra', $m[1]);
    \Drupal::state()->set('ys_migrate_spike.front_extra_type', $front_type);
    $out['set']['state:front_extra'] = ['value' => "node/{$m[1]} ($front_type)", 'why' => "D7's homepage is a \"$front_type\" node: it comes over as the homepage page"];
  }
  $landed = trim((string) ($probe['landedPath'] ?? ''), '/');
  if (!$front_alive && $landed !== '') {
    $src = preg_match('#^node/\d+$#', $landed) ? $landed : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $landed])->fetchField();
    if (preg_match('#^node/(\d+)$#', $src, $lm) && $d7->query("SELECT 1 FROM {node} WHERE nid = :n AND status = 1 AND type = 'slideshow'", [':n' => $lm[1]])->fetchField()) {
      \Drupal::state()->set('ys_migrate_spike.front_extra', $lm[1]);
      \Drupal::state()->set('ys_migrate_spike.front_nid', $lm[1]);
      \Drupal::state()->set('ys_migrate_spike.front_extra_type', 'slideshow');
      $out['set']['state:front_nid'] = ['value' => $lm[1], 'why' => "D7 / lands on /$landed, a slideshow node: it comes over as the homepage"];
    }
  }

  // --- Global theme from the D7 navigation accent color (automated).
  // D7 Yale theme accent colors, read from the live yalenew/yale theme CSS.
  $d7_colors = [
    'blue_dk' => '#00356b',
    'blue_med' => '#286dc0',
    'carbon' => '#222222',
    'charcoal' => '#3a3a3a',
    'green' => '#5f712d',
    'orange' => '#bd5319',
    'teal' => '#4a9199',
    'eggplant' => '#7a4159',
    'olive' => '#a88c29',
  ];
  $accent = (string) $var('navigation_accent_color');
  $theme = 'one';
  $why = 'no D7 accent color: platform default (Old Blues)';
  if (isset($d7_colors[$accent])) {
    [$h, $s] = $hsl($d7_colors[$accent]);
    if ($s < 0.15) {
      $why = "D7 accent \"$accent\" is a neutral gray: platform default (Old Blues)";
    }
    else {
      // Nearest hue among each palette's colored slots (one to three; four to
      // nine are mostly neutrals). Only the general-purpose palettes (one to
      // five) are candidates: six (AI) and seven (Whitney) belong to specific sites.
      $best = INF;
      $palettes = \Drupal::service('ys_themes.color_token_resolver')->getGlobalThemeColors();
      foreach (['one', 'two', 'three', 'four', 'five'] as $id) {
        foreach (['slot-one', 'slot-two', 'slot-three'] as $slot) {
          $hex = $palettes[$id]['colors'][$slot]['hex'] ?? NULL;
          if (!$hex) {
            continue;
          }
          [$ph, $ps] = $hsl($hex);
          if ($ps < 0.15) {
            continue;
          }
          $dh = min(abs($h - $ph), 360 - abs($h - $ph));
          $dist = $dh + 40 * abs($s - $ps);
          if ($dist < $best) {
            $best = $dist;
            $theme = $id;
            $why = sprintf('D7 accent "%s" (%s) is closest to %s %s (%s)', $accent, $d7_colors[$accent],
              $palettes[$id]['label'], $palettes[$id]['colors'][$slot]['name'], $hex);
          }
        }
      }
    }
  }
  elseif ($accent !== '') {
    $why = "D7 accent \"$accent\" is not a known Yale theme color: platform default (Old Blues)";
  }
  $set('ys_themes.theme_settings', 'global_theme', $theme, $why);
  if (isset($d7_colors[$accent])) {
    // Header accent: the slot of the chosen palette closest to the D7 accent
    // (board, sharecenter: the D7 nav's blue should carry over).
    [$h, $s, $l] = $hsl($d7_colors[$accent]);
    $palettes = \Drupal::service('ys_themes.color_token_resolver')->getGlobalThemeColors();
    $best = INF;
    $slot_pick = NULL;
    foreach (['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight'] as $slot) {
      $hex = $palettes[$theme]['colors']["slot-$slot"]['hex'] ?? NULL;
      if (!$hex) {
        continue;
      }
      [$ph, $ps, $pl] = $hsl($hex);
      $dh = $s < 0.15 || $ps < 0.15 ? 180 * abs($s - $ps) : min(abs($h - $ph), 360 - abs($h - $ph));
      $dist = $dh + 100 * abs($l - $pl);
      if ($dist < $best) {
        $best = $dist;
        $slot_pick = $slot;
        $slot_why = sprintf('D7 accent "%s" (%s) is closest to %s (%s)', $accent, $d7_colors[$accent], $palettes[$theme]['colors']["slot-$slot"]['name'], $hex);
      }
    }
    if ($slot_pick) {
      $set('ys_themes.theme_settings', 'header_accent', $slot_pick, $slot_why);
    }
  }

  // --- Newsletter modules (Michael, 2026-10-24): a signup run by a D7 module
  // has no YaleSites equivalent. Say which module and where it showed.
  $news_mods = $d7->query("SELECT name FROM {system} WHERE type = 'module' AND status = 1 AND name IN ('simplenews', 'mailchimp_signup', 'mailchimp_lists', 'subscriptions', 'anonymous_subscriptions', 'constant_contact')")->fetchCol();
  if ($news_mods) {
    $placed = $d7->query("SELECT module, delta, region FROM {block} WHERE theme = :t AND status = 1 AND region <> '-1' AND module IN (:m[])",
      [':t' => (string) $var('theme_default'), ':m[]' => $news_mods])->fetchAll();
    $where = $placed ? implode(', ', array_map(static fn($b) => "{$b->module}:{$b->delta} in {$b->region}", $placed)) : 'no signup block placed';
    // Signup forms that are pages of their own (mailchimp_signup mode 2 or 3,
    // environment-review's /newsletter/monthly; simplenews' subscriptions page).
    $pages = [];
    if (in_array('mailchimp_signup', $news_mods, TRUE) && $d7->schema()->tableExists('mailchimp_signup')) {
      foreach ($d7->query('SELECT title, mode, settings FROM {mailchimp_signup} WHERE status = 1 AND mode IN (2, 3)')->fetchAll() as $f) {
        $path = (string) ((@unserialize((string) $f->settings, ['allowed_classes' => FALSE]) ?: [])['path'] ?? '');
        if ($path !== '') {
          $pages[] = "\"{$f->title}\" at /$path";
        }
      }
    }
    if (in_array('simplenews', $news_mods, TRUE)) {
      $pages[] = 'simplenews subscriptions at /newsletter/subscriptions';
    }
    $where .= $pages ? '; signup pages: ' . implode(', ', $pages) : '';
    $out['notes'][] = 'Newsletter module on D7 (' . implode(', ', $news_mods) . "; $where): YaleSites has no signup module. Its signup forms and pages don't come over; a person decides (an outside list link, or drop it).";
  }

  // --- Social links: D7 menu-social-buttons, matched by host.
  $hosts = [
    'facebook' => 'facebook.com',
    'instagram' => 'instagram.com',
    'x-twitter' => '(twitter|x)\.com',
    'youtube' => '(youtube\.com|youtu\.be)',
    'linkedin' => 'linkedin.com',
    'bluesky' => 'bsky.app',
    'weibo' => 'weibo',
  ];
  $links = $d7->query("SELECT link_path FROM {menu_links} WHERE menu_name = 'menu-social-buttons' AND hidden = 0 AND link_path LIKE 'http%'")->fetchCol();
  foreach ($links as $url) {
    $found = FALSE;
    foreach ($hosts as $key => $re) {
      if (preg_match("#^https?://([a-z0-9-]+\.)*$re#i", $url)) {
        // The D7 social menu ships with placeholder links to Yale's own accounts.
        if (preg_match('#/(yale|yaleuniversity|YaleUniversity)/?$#i', $url)) {
          $out['notes'][] = "Social link $url is the D7 default (Yale's own account): skipped.";
        }
        else {
          $set('ys_core.social_links', $key, $url, 'D7 social menu');
        }
        $found = TRUE;
        break;
      }
    }
    if (!$found) {
      $out['notes'][] = "Social link with no YaleSites slot: $url";
    }
  }

  // --- Google Analytics: only GA4 (G-) IDs still work; UA- stopped in 2023.
  foreach (['googleanalytics_account', 'google_analytics_account'] as $v) {
    $ga = trim((string) $var($v));
    if (preg_match('/^G-[A-Z0-9]+$/', $ga)) {
      $set('ys_core.site', 'seo.google_analytics_id', $ga, "D7 $v");
    }
    elseif ($ga !== '') {
      $out['notes'][] = "D7 Google Analytics ID $ga is Universal Analytics (shut down in 2023): not carried over.";
    }
  }
}

if ($phase === 'post') {
  $db = \Drupal::database();
  $lookup = static function (string $table, $id) use ($db) {
    if (!$db->schema()->tableExists($table)) {
      return NULL;
    }
    return $db->query("SELECT destid1 FROM {{$table}} WHERE sourceid1 = :id", [':id' => $id])->fetchField() ?: NULL;
  };
  $node_for = static function ($d7_nid) use ($lookup) {
    foreach (['pages', 'posts', 'events', 'resources'] as $m) {
      if ($nid = $lookup("migrate_map_spike_$m", $d7_nid)) {
        return $nid;
      }
    }
    return NULL;
  };
  // Loop round 11 (walpole /fellows-bookshelf): a publications list shows
  // only the Resources made from the D7 list's own types. Adds the
  // categories only other Resources carry to the View params' excluded
  // terms (D7Context::otherResourceTerms()); returns the params and a note.
  $resource_scope = static function (string $params, array $types) use ($d7, $db, $lookup): array {
    if (!$types || !$db->schema()->tableExists('node__field_category')) {
      return [$params, ''];
    }
    $listed = [];
    foreach ($d7->query('SELECT nid FROM {node} WHERE type IN (:t[])', [':t[]' => $types])->fetchCol() as $snid) {
      if ($dn = $lookup('migrate_map_spike_resources', $snid)) {
        $listed[] = (int) $dn;
      }
    }
    if (!$listed) {
      return [$params, ''];
    }
    $by_node = array_fill_keys(array_map('intval', $db->query("SELECT nid FROM {node_field_data} WHERE type = 'resource'")->fetchCol()), []);
    foreach ($db->query("SELECT entity_id, field_category_target_id FROM {node__field_category} WHERE bundle = 'resource' AND deleted = 0")->fetchAll() as $r) {
      $by_node[(int) $r->entity_id][] = (int) $r->field_category_target_id;
    }
    // The list block's "hide content tagged" filter also hid every Resource
    // that carries any category (Post Lab's biblio lists, all tagged by
    // publication type, dropped to the one untagged item), so it is only
    // used when none of the list's own Resources has a category.
    if (array_filter(array_intersect_key($by_node, array_flip($listed)))) {
      return [$params, ''];
    }
    $scope = D7Context::otherResourceTerms($by_node, $listed);
    if (!$scope['exclude'] && !$scope['leaked']) {
      return [$params, ''];
    }
    $pp = json_decode($params, TRUE) ?: [];
    if ($scope['exclude']) {
      $pp['filters']['terms_exclude'] = array_merge(array_map('intval', (array) ($pp['filters']['terms_exclude'] ?? [])), $scope['exclude']);
      // Empty-filters rule (loop round 4): with those left out, a Category
      // filter has nothing to offer (no listed Resource has a category).
      unset($pp['exposed_filter_options']['show_category_filter']);
    }
    return [json_encode($pp), sprintf('it leaves out %d categor%s only Resources the D7 list didn\'t show carry%s', count($scope['exclude']), count($scope['exclude']) === 1 ? 'y' : 'ies', $scope['leaked'] ? sprintf('; %d such Resource(s) have no category and still show', count($scope['leaked'])) : '')];
  };

  // --- Yale-only pages (holdout test: 5 came over public). The runner lists
  // the D7 pages anonymous visitors can't see (the CAS module's page list and
  // the live site's redirect to the CAS login) in d7_source/cas_only.json;
  // each keeps YaleSites' "CAS Login Required" setting.
  $cas_file = \Drupal::service('file_system')->realpath('public://d7_source/cas_only.json');
  foreach (($cas_file && is_file($cas_file) ? json_decode(file_get_contents($cas_file), TRUE) : []) ?: [] as $page) {
    [$kind, $id] = explode('/', $page['src']) + [1 => 0];
    // People records ruling (2026-12-18): a D7 person node is a profile now.
    $nid = $kind === 'user' ? $lookup('migrate_map_spike_profiles', $id) : ($node_for($id) ?? $lookup('migrate_map_spike_person_nodes', $id));
    $node = $nid ? \Drupal::entityTypeManager()->getStorage('node')->load($nid) : NULL;
    if (!$node || !$node->hasField('field_login_required')) {
      $out['notes'][] = "Yale-only on D7, not migrated as a page: /{$page['path']}";
      continue;
    }
    // Board 2026-10-24 (Michael): a page behind a D7 page password migrates
    // unpublished for now, and the log lists each one for the site owner.
    if (!empty($page['unpublish'])) {
      $node->set('status', 0);
      if ($node->hasField('moderation_state')) {
        // Dec 7 (bug review finding 1): Draft is not a default revision, so
        // the published revision stayed live. "archived" (Unpublished in the
        // editorial workflow, Archived in events) is, so the node is status 0.
        $node->set('moderation_state', 'archived');
      }
      $node->save();
      $out['set']["unpublished:node/$nid"] = ['value' => TRUE, 'why' => "D7 /{$page['path']} is behind a page password"];
      $out['notes'][] = "Password-protected on D7, migrated unpublished: /{$page['path']}";
      continue;
    }
    $node->set('field_login_required', 1)->save();
    $out['set']["login_required:node/$nid"] = ['value' => TRUE, 'why' => "D7 /{$page['path']} is Yale-only ({$page['why']})"];
    $out['notes'][] = "Yale-only on D7, kept behind the CAS login: /{$page['path']}";
  }

  // --- Michael (approvals board, 2026-12-19, light.yale.edu's 2,057 fellows):
  // a type D7 hid from the public (poc/overrides.json "unpublish_types")
  // comes over with every item unpublished, and the owner log says how many.
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.unpublish_types', []) as $htype => $hwhat) {
    $hidden = 0;
    foreach ($d7->query('SELECT nid FROM {node} WHERE type = :t ORDER BY nid', [':t' => (string) $htype])->fetchCol() as $d7_nid) {
      $nid = $node_for($d7_nid) ?? $lookup('migrate_map_spike_person_nodes', $d7_nid);
      $node = $nid ? \Drupal::entityTypeManager()->getStorage('node')->load($nid) : NULL;
      if (!$node) {
        continue;
      }
      $node->set('status', 0);
      if ($node->hasField('moderation_state')) {
        // As the role-limited rule below: "archived" is the default
        // revision, so the node is status 0.
        $node->set('moderation_state', 'archived');
      }
      $node->save();
      $hidden++;
    }
    if ($hidden) {
      $out['set']["unpublished:type/$htype"] = ['value' => $hidden, 'why' => "D7 hid \"$htype\" from the public (approvals board, 2026-12-19)"];
      $out['notes'][] = TypeMap::unpublishedNote((string) $htype, $hidden, (string) $hwhat);
    }
  }

  // --- Rule gaps (Michael, 2026-12-03, role-limited-pages): a published D7
  // node only certain roles (or people) could see migrates unpublished, and
  // the notes name the page and those roles. A page any logged-in user could
  // see keeps the CAS login rule above. Same test the grader uses
  // (grader/collect.py login_only_nodes): access grants, none for anonymous
  // (realm all gid 0, or a *_rid realm gid 1), none for authenticated (gid 2).
  if ($d7->schema()->tableExists('node_access')) {
    $limited = $d7->query("SELECT DISTINCT n.nid FROM {node} n JOIN {node_access} a ON a.nid = n.nid
      WHERE n.status = 1 AND a.realm <> 'all'
      AND n.nid NOT IN (SELECT nid FROM {node_access} WHERE grant_view = 1 AND ((realm = 'all' AND gid = 0) OR (realm LIKE '%\_rid' AND gid IN (1, 2))))")->fetchCol();
    $roles = $d7->schema()->tableExists('role') ? $d7->query('SELECT rid, name FROM {role}')->fetchAllKeyed() : [];
    foreach ($limited as $d7_nid) {
      $nid = $node_for($d7_nid);
      $node = $nid ? \Drupal::entityTypeManager()->getStorage('node')->load($nid) : NULL;
      if (!$node) {
        continue;
      }
      $who = [];
      foreach ($d7->query("SELECT realm, gid FROM {node_access} WHERE nid = :n AND grant_view = 1 AND realm <> 'all'", [':n' => $d7_nid])->fetchAll() as $g) {
        $who[] = str_ends_with((string) $g->realm, '_rid') ? (string) ($roles[$g->gid] ?? "role {$g->gid}") : 'specific people';
      }
      $who = array_values(array_unique($who));
      $path = (string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$d7_nid"])->fetchField() ?: "node/$d7_nid";
      $node->set('status', 0);
      if ($node->hasField('moderation_state')) {
        // Dec 7 (bug review finding 1): Draft is not a default revision, so
        // the published revision stayed live. "archived" (Unpublished in the
        // editorial workflow, Archived in events) is, so the node is status 0.
        $node->set('moderation_state', 'archived');
      }
      if ($node->hasField('field_login_required')) {
        $node->set('field_login_required', 0);
      }
      $node->save();
      $out['set']["unpublished:node/$nid"] = ['value' => TRUE, 'why' => "D7 /$path was limited to " . implode(', ', $who)];
      $out['notes'][] = "Limited to certain roles on D7 (" . ($who ? implode(', ', $who) : 'unknown roles') . "), migrated unpublished: /$path";
    }
  }

  // --- Rule gaps (Michael, 2026-12-03, linked-documents-only): the documents
  // left out, for the hand-off report (poc/handoff.py reads this note).
  $used = \Drupal::state()->get('ys_migrate_spike.used_documents');
  if (is_array($used)) {
    $skipped = [];
    // Michael (approvals board, 2026-12-19): files uploaded through a D7
    // site form are listed here too, images included.
    $form_only = array_map('intval', (array) ($used['form_only'] ?? [])) ?: [0];
    foreach ($d7->query("SELECT fid, filename, uri, filemime FROM {file_managed} WHERE uri LIKE 'public://%' AND (filemime IN (:m[]) OR fid IN (:f[]))", [':m[]' => DocumentUsed::DOCUMENT_MIMES, ':f[]' => $form_only])->fetchAll() as $f) {
      if (!DocumentUsed::keep((string) $f->fid, (string) $f->uri, (string) $f->filemime, $used)) {
        $skipped[] = (string) $f->filename . ' (https://' . $host . '/' . trim((string) ($extra[2] ?? 'sites/default/files'), '/') . '/' . implode('/', array_map('rawurlencode', explode('/', substr((string) $f->uri, 9)))) . ')';
      }
    }
    if ($skipped) {
      $out['notes'][] = 'Documents not migrated, nothing on the site linked to them (linked-documents-only): ' . count($skipped) . ': ' . implode('; ', $skipped);
    }
  }

  // --- Rule gaps (Michael, 2026-12-03, terms): one site-level line naming
  // the D7 vocabularies that went to Tags and to Category.
  $vocabs = (array) \Drupal::state()->get('ys_migrate_spike.vocab_targets', []);
  if ($vocabs) {
    $by = ['tags' => [], 'category' => []];
    foreach ($vocabs as $v) {
      $by[$v['target']][] = '"' . $v['label'] . '"';
    }
    $out['notes'][] = 'D7 terms kept as terms (terms): ' . implode('; ', array_filter([
      $by['tags'] ? 'Tags from ' . implode(', ', $by['tags']) : '',
      $by['category'] ? 'Category from ' . implode(', ', $by['category']) : '',
    ])) . '.';
  }

  // --- Rule gaps (Michael, 2026-12-03, bedework-localist): events that came
  // from Yale's old Bedework calendar feed still migrate; the hand-off report
  // tells the owner they won't update (poc/handoff.py reads this note).
  if ($d7->schema()->tableExists('feeds_item')) {
    $bedework = (int) $d7->query("SELECT COUNT(DISTINCT f.entity_id) FROM {feeds_item} f JOIN {node} n ON n.nid = f.entity_id
      WHERE f.entity_type = 'node' AND f.id LIKE '%bedework%'")->fetchField();
    if ($bedework) {
      $out['notes'][] = "D7 Bedework feed events: $bedework events came from the old Bedework calendar feed (bedework-localist)";
    }
  }

  // --- Publications with no D7 year (round 3, forscherlab and epe): the
  // migration leaves YaleSites' "now" default, so pages showed the date of the
  // migration. D7 showed no date; neither does YaleSites.
  if ($db->schema()->tableExists('migrate_map_spike_resources')) {
    $years = [];
    // Parity scan (2026-11-03, WGSS): every year field the migration reads;
    // WGSS keeps its years in field_publication_year, so all were cleared.
    foreach (D7Context::PUBLICATION_YEAR_FIELDS as $f) {
      if ($d7->schema()->tableExists("field_data_$f")) {
        $years += array_flip($d7->query("SELECT entity_id FROM {field_data_$f} WHERE entity_type = 'node' AND {$f}_value IS NOT NULL AND {$f}_value <> ''")->fetchCol());
      }
    }
    // Publications ruling (2026-12-18): the year field the publications
    // rule picked for each type it took, and the Bibliography module's year.
    foreach ((array) \Drupal::state()->get('ys_migrate_spike.resource_types', []) as $rtype => $picks) {
      $f = (string) ($picks['year'] ?? '');
      if ($f !== '' && preg_match('/^[a-z0-9_]+$/', $f) && $d7->schema()->tableExists("field_data_$f") && $d7->schema()->fieldExists("field_data_$f", "{$f}_value")) {
        foreach ($d7->query("SELECT entity_id, {$f}_value FROM {field_data_$f} WHERE entity_type = 'node' AND bundle = :b AND delta = 0", [':b' => $rtype])->fetchAllKeyed() as $enid => $v) {
          if (ResourceInfo::yearOf((string) $v) !== '') {
            $years[$enid] = TRUE;
          }
        }
      }
      if ($rtype === 'biblio' && $d7->schema()->tableExists('biblio')) {
        $years += array_flip($d7->query('SELECT b.nid FROM {biblio} b JOIN {node} n ON n.vid = b.vid WHERE b.biblio_year > 0 AND b.biblio_year < 9998')->fetchCol());
      }
    }
    $cleared = 0;
    foreach ($db->query('SELECT sourceid1, destid1 FROM {migrate_map_spike_resources} WHERE destid1 IS NOT NULL')->fetchAllKeyed() as $src => $dest) {
      if (!isset($years[$src])) {
        foreach (['node__field_publish_date', 'node_revision__field_publish_date'] as $t) {
          $db->delete($t)->condition('entity_id', $dest)->execute();
        }
        $cleared++;
      }
    }
    if ($cleared) {
      $out['notes'][] = "$cleared publication(s) had no D7 year: no publish date shown.";
    }
  }

  // --- Post Lab duplicates (Michael, 2026-12-22, "keep public copy"): a D7
  // Bibliography entry whose title matches a citation Resource exactly (case
  // and punctuation ignored) is the same paper twice. The public citation
  // copy stays; the Bibliography copy goes and its D7 address redirects to
  // the kept one. Near matches are listed for a person to check, never
  // merged; entries with no match stay as they are.
  if ($db->schema()->tableExists('migrate_map_spike_resources') && $d7->schema()->tableExists('biblio')) {
    $biblio_src = array_flip(array_map('intval', $d7->query("SELECT nid FROM {node} WHERE type = 'biblio'")->fetchCol()));
    $map = array_filter($db->query('SELECT sourceid1, destid1 FROM {migrate_map_spike_resources} WHERE destid1 IS NOT NULL')->fetchAllKeyed(), static fn($d, $s) => isset($biblio_src[(int) $s]), ARRAY_FILTER_USE_BOTH);
    $all_mapped = array_flip(array_map('intval', $db->query('SELECT destid1 FROM {migrate_map_spike_resources} WHERE destid1 IS NOT NULL')->fetchCol()));
    $by_key = [];
    foreach ($db->query("SELECT nid, title FROM {node_field_data} WHERE type = 'resource' ORDER BY nid")->fetchAllKeyed() as $rnid => $rtitle) {
      if (!isset($all_mapped[(int) $rnid])) {
        $by_key[HtmlToLayoutBuilder::titleKey((string) $rtitle)] ??= (int) $rnid;
      }
    }
    $merged = [];
    $near = [];
    if ($by_key && $map) {
      $redirects = \Drupal::entityTypeManager()->getStorage('redirect');
      foreach ($map as $src => $dest) {
        $bnode = \Drupal::entityTypeManager()->getStorage('node')->load($dest);
        if (!$bnode) {
          continue;
        }
        $key = HtmlToLayoutBuilder::titleKey($bnode->label());
        if (isset($by_key[$key])) {
          $keep = $by_key[$key];
          // Only the D7 alias: "node/N" is an old D7 id, and locally that id
          // is some other page (a redirect there hijacked it).
          $paths = array_filter([(string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$src"])->fetchField()]);
          $bnode->delete();
          foreach ($paths as $from) {
            foreach ($redirects->loadByProperties(['redirect_source__path' => $from]) as $old) {
              $old->delete();
            }
            $redirects->create(['redirect_source' => ['path' => $from, 'query' => []], 'redirect_redirect' => ['uri' => "internal:/node/$keep"], 'status_code' => 301, 'language' => 'und'])->save();
          }
          $merged[] = $bnode->label();
          continue;
        }
        $best = 0;
        $best_key = '';
        foreach (array_keys($by_key) as $ckey) {
          similar_text($key, (string) $ckey, $pct);
          if ($pct > $best) {
            $best = $pct;
            $best_key = (string) $ckey;
          }
        }
        if ($best >= 80) {
          $near[] = sprintf('"%s" (D7 /%s) and the citation /node/%d (%d%% alike)', $bnode->label(), (string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$src"])->fetchField() ?: "node/$src", $by_key[$best_key], (int) round($best));
        }
      }
    }
    if ($merged) {
      $out['notes'][] = sprintf('Duplicate publications (call-duplicate-publications): %d Bibliography entr(ies) had the same title as a citation from a publications list page; the public citation copy stays, and each Bibliography entry\'s D7 address redirects to it.', count($merged));
    }
    if ($near) {
      $out['notes'][] = sprintf('Duplicate publications, check by hand: %d Bibliography entr(ies) may be the same paper as a citation; both copies were kept. %s', count($near), implode('; ', $near));
    }
  }

  // --- Image sizes (round 2, globalscholars): a 17000x11000 photo was too big
  // for the image toolkit, so its media had no width and the page using it
  // crashed. getimagesize() only reads the file header.
  $fs = \Drupal::service('file_system');
  foreach ($db->query('SELECT i.entity_id, f.uri FROM {media__field_media_image} i JOIN {file_managed} f ON f.fid = i.field_media_image_target_id WHERE i.field_media_image_width IS NULL') as $r) {
    $size = ($path = $fs->realpath($r->uri)) ? @getimagesize($path) : FALSE;
    if ($size) {
      foreach (['media__field_media_image', 'media_revision__field_media_image'] as $t) {
        $db->update($t)->fields(['field_media_image_width' => $size[0], 'field_media_image_height' => $size[1]])->condition('entity_id', $r->entity_id)->execute();
      }
      $out['notes'][] = sprintf('Image size read from the file header: %s (%dx%d)', basename($r->uri), $size[0], $size[1]);
    }
  }
  \Drupal::entityTypeManager()->getStorage('media')->resetCache();

  // --- Homepage board (Michael, 2026-10-24): promoting a menu section to the
  // homepage is a suggestion in the migration log, never automatic. The
  // biggest main-menu section with 5+ visible links is the candidate (mcdb
  // lifted its 9 research fields into a Quick Links band by hand).
  if ($d7->schema()->tableExists('menu_links')) {
    $section = $d7->query("SELECT p.link_title, COUNT(c.mlid) n FROM {menu_links} p JOIN {menu_links} c ON c.plid = p.mlid AND c.hidden = 0
      WHERE p.menu_name = 'main-menu' AND p.plid = 0 AND p.hidden = 0 GROUP BY p.mlid, p.link_title ORDER BY n DESC LIMIT 1")->fetchObject();
    if ($section && (int) $section->n >= 5) {
      $out['notes'][] = "Suggestion for the homepage: the main menu's \"{$section->link_title}\" section has {$section->n} links; a site builder could add them as a Quick Links band (mcdb did this with its research fields).";
    }
  }

  // --- Front page.
  $front_set = FALSE;
  if ($d7_front = \Drupal::state()->get('ys_migrate_spike.front_nid')) {
    if ($nid = $node_for($d7_front)) {
      $set('system.site', 'page.front', "/node/$nid", "D7 front page node/$d7_front");
      $front_set = TRUE;
    }
    else {
      // Dec 7 second pass (yalesite801): name a Panels homepage plainly.
      $front_type = (string) $d7->query('SELECT type FROM {node} WHERE nid = :n', [':n' => (int) $d7_front])->fetchField();
      $out['notes'][] = in_array($front_type, ['panel', 'panel_node', 'panels'], TRUE)
        ? "D7 homepage is a Panels page, not migrated: build the homepage by hand (node/$d7_front)."
        : "D7 front page node/$d7_front was not migrated (unpublished or an unmigrated type).";
    }
  }
  // Round 6 (commonplace): when that node didn't come over, the page D7's /
  // actually lands on does, if it's a migrated page.
  $landed_path = trim((string) ($probe['landedPath'] ?? '/'), '/');
  if (!$front_set && $landed_path !== '') {
    $src = preg_match('#^node/\d+$#', $landed_path) ? $landed_path
      : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $landed_path])->fetchField();
    if (preg_match('#^node/(\d+)$#', $src, $m) && ($nid = $node_for($m[1]))) {
      $set('system.site', 'page.front', "/node/$nid", "D7 / lands on /$landed_path");
      $front_set = TRUE;
    }
  }
  // Round 7 and 8 (egyptology, mvlab): D7's default front page ("node") is a
  // list of the newest promoted content. Like a homepage that lands on a list
  // (board round 3), the YaleSites homepage is a page holding a View block.
  if (!$front_set && (string) $var('site_frontpage') === 'node') {
    $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
      'type' => 'view',
      'info' => 'Homepage list',
      'reusable' => FALSE,
      'field_view_params' => ['params' => HtmlToLayoutBuilder::viewParams('post_list')],
    ]);
    $block->save();
    $home = \Drupal::entityTypeManager()->getStorage('node')->create(['type' => 'page', 'title' => (string) ($var('site_name') ?: 'Home'), 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
    $home->set('layout_builder__layout', [
      new Section('layout_onecol', ['label' => 'Content Section'], [
        new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
          'id' => 'inline_block:view',
          'label' => 'Homepage list',
          'provider' => 'layout_builder',
          'label_display' => FALSE,
          'view_mode' => 'full',
          'block_revision_id' => $block->getRevisionId(),
          'context_mapping' => [],
        ]),
      ], ['layout_builder_lock' => ['lock' => []]]),
    ]);
    $home->save();
    $set('system.site', 'page.front', '/node/' . $home->id(), 'D7 front page "node": the newest content, as a View block');
    $out['notes'][] = 'D7 front page was its default list of newest content: the YaleSites homepage is a new page with a View block of posts.';
    $front_set = TRUE;
  }
  // Dec 7 second pass (yalesite801, a Panels homepage): with no front page
  // set, YaleSites' / would be the default /node listing. An empty homepage
  // page (the site's name, no content invented) is the front page instead,
  // and the note above asks for it to be built by hand.
  if (!$front_set) {
    $home = \Drupal::entityTypeManager()->getStorage('node')->create(['type' => 'page', 'title' => (string) ($var('site_name') ?: 'Home'), 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
    $home->set('layout_builder__layout', [
      new Section('layout_onecol', ['label' => 'Content Section'], [], ['layout_builder_lock' => ['lock' => []]]),
    ]);
    $home->save();
    $set('system.site', 'page.front', '/node/' . $home->id(), 'No D7 homepage came over: an empty homepage page to build by hand');
    $out['notes'][] = 'No D7 homepage came over: the YaleSites homepage is a new empty page; build it by hand.';
  }

  // Demo board (Michael, Dec 8): Panels panes the converter couldn't read.
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.panels_skipped', []) as $pnid => $panes) {
    $out['notes'][] = sprintf('Panels page node/%s: %d pane(s) not carried over (%s); add them by hand if they matter.', $pnid, count($panes), implode(', ', $panes));
  }

  // --- Header: YaleSites' basic nav shows two levels, mega adds a third.
  $depth = (int) $db->query("SELECT MAX(depth) FROM {menu_tree} WHERE menu_name = 'main' AND enabled = 1")->fetchField();
  $count = (int) $db->query("SELECT COUNT(*) FROM {menu_tree} WHERE menu_name = 'main' AND enabled = 1")->fetchField();
  $level3 = (int) $db->query("SELECT COUNT(*) FROM {menu_tree} WHERE menu_name = 'main' AND enabled = 1 AND depth = 3")->fetchField();
  // Issue 13 (Michael, 2026-12-15, menu-style-from-live-header): the header
  // style follows the levels the live D7 header shows a visitor
  // (poc/d7probe.cjs navLevels), not the stored menu depth. D7 owners keep
  // pages in the main menu below what the theme's dropdown shows. Mega only
  // when the live header shows a third level, and a lone level-3 link still
  // never makes one (Post Lab, menu-basic-unless-dropdowns). When the live
  // header can't be checked, basic. Every menu link migrates either way.
  $shown = isset($probe['navLevels']) ? (int) $probe['navLevels'] : NULL;
  $variation = $shown !== NULL && $shown >= 3 && $level3 >= 2 ? 'mega' : 'basic';
  $why = $shown === NULL ? "the live D7 header couldn't be checked" : "the live D7 header shows $shown level(s)";
  $set('ys_core.header_settings', 'header_variation', $variation,
    "$why; migrated main menu: $count links, $depth level(s), $level3 at level 3. Mega only when the live D7 header shows a third level, and one level-3 link never makes a mega menu");
  // The owner log's reason. poc/handoff.py (menu_style) matches only the
  // "Menu style: " prefix and shows the rest as written here.
  $pages = $level3 === 1 ? '1 page' : "$level3 pages";
  $kept = $level3 ? " The $pages at the third level of your menu stay in it, but don't show in the header." : '';
  if ($variation === 'mega') {
    $reason = "mega, because your old site's header shows three menu levels.";
  }
  elseif ($shown === NULL) {
    $reason = "basic, because we couldn't check how many menu levels your old site's header shows. Check it, and ask us about a mega menu if it shows three." . $kept;
  }
  elseif ($shown >= 3 && $level3 === 1) {
    $reason = "basic: your old site's header shows a third menu level, but only one page is there." . $kept;
  }
  elseif ($shown >= 3) {
    // The probe saw a third level the stored main menu doesn't have (it may
    // have read a different menu): nothing for a mega menu to show.
    $reason = "basic: your main menu has no pages at a third level, so the basic menu shows all of it.";
  }
  else {
    $reason = sprintf("basic, because your old site's header shows %s.", $shown === 1 ? 'one menu level' : 'two menu levels') . $kept;
  }
  $out['notes'][] = "Menu style: $reason";
  // Labels over about 30 characters crowd the nav: a red flag for the site
  // builder (WGSS).
  $long = [];
  foreach (\Drupal::entityTypeManager()->getStorage('menu_link_content')->loadByProperties(['menu_name' => 'main', 'enabled' => 1]) as $ml) {
    if (mb_strlen(trim((string) $ml->label())) > 30) {
      $long[] = '"' . trim((string) $ml->label()) . '"';
    }
  }
  if ($long) {
    $out['notes'][] = sprintf('Long menu labels (over 30 characters): %d label(s) to shorten: %s.', count($long), implode(', ', $long));
  }

  // --- Footer: sensed from what the D7 footer actually shows.
  $theme = (string) $var('theme_default');
  $blocks = $d7->query("SELECT module, delta, title, region, weight FROM {block} WHERE theme = :t AND status = 1 AND region LIKE 'footer%' ORDER BY region, weight", [':t' => $theme])->fetchAll();
  // Board (reimaginingchurch): only footer blocks the public sees on the
  // homepage count; others are role- or page-limited.
  $front_nid = (int) (\Drupal::state()->get('ys_migrate_spike.front_nid') ?: 0);
  $footer_regions = array_values(array_unique(array_map(static fn($b) => $b->region, $blocks)));
  if ($footer_regions) {
    $visible = array_map(static fn($b) => "{$b->module}:{$b->delta}", D7Context::blocksOn($front_nid, 'page', $footer_regions, TRUE));
    $blocks = array_values(array_filter($blocks, static fn($b) => in_array("{$b->module}:{$b->delta}", $visible, TRUE)));
    // Day round 16 (andovernewton): a theme can leave a footer region out of
    // its page template, so a block placed there never shows ("footer
    // first"). When the live homepage is known, drop blocks in regions it
    // doesn't draw at all.
    $live_html = $front_nid && D7Context::liveBlockIds($front_nid) !== NULL ? D7Context::liveHtml($front_nid) : '';
    if ($live_html !== '' && str_contains($live_html, 'region-')) {
      $blocks = array_values(array_filter($blocks, static function ($b) use ($live_html, &$out): bool {
        $drawn = str_contains($live_html, 'region-' . str_replace('_', '-', (string) $b->region));
        if (!$drawn) {
          $out['notes'][] = "Footer block {$b->module}:{$b->delta} sits in region {$b->region}, which the D7 theme doesn't draw: left out.";
        }
        return $drawn;
      }));
    }
  }
  // Michael (showcase, titleix): a footer block in the PHP code format that
  // printed other blocks (module_invoke('menu_block', 'block_view', '5'),
  // the contact block, the social menu) stands for those blocks, in order.
  $expanded = [];
  foreach ($blocks as $b) {
    $row = $b->module === 'block' ? $d7->query('SELECT body, format FROM {block_custom} WHERE bid = :d', [':d' => $b->delta])->fetchObject() : NULL;
    if ($row && $row->format === 'php_code' && preg_match_all("/module_invoke\\(\\s*'([a-z_]+)'\\s*,\\s*'block_view'\\s*,\\s*'([^']+)'/", (string) $row->body, $calls, PREG_SET_ORDER)) {
      foreach ($calls as $c) {
        $expanded[] = (object) ['module' => $c[1], 'delta' => $c[2], 'title' => '<none>', 'region' => $b->region, 'weight' => $b->weight];
      }
      $out['notes'][] = "Footer block {$b->delta} ran PHP to print other blocks; those blocks came over instead (" . implode(', ', array_map(static fn($c) => "{$c[1]}:{$c[2]}", $calls)) . ').';
      continue;
    }
    $expanded[] = $b;
  }
  $blocks = $expanded;
  // The Yale wordmark and the "Accessibility at Yale · Privacy policy ·
  // Copyright" line: the YaleSites footer shows its own (titleix showed both
  // twice, the wordmark as a bare link arrow).
  $platform_dupes = static function (string $html) use (&$out): string {
    $html = preg_replace('#<a\b[^>]*>\s*(<span[^>]*>\s*)?<img\b[^>]*(yale[_ -]?university|yale[_-]?logo|wordmark)[^>]*>\s*(</span>\s*)?</a>#i', '', $html, -1, $n1);
    $html = preg_replace('#<p\b[^>]*>(?:(?!</p>).)*(Accessibility at Yale|Privacy policy)(?:(?!</p>).)*(Copyright|&copy;|\x{00a9})(?:(?!</p>).)*</p>#isu', '', $html, -1, $n2);
    $html = preg_replace('#<p\b[^>]*>\s*(&nbsp;)?\s*</p>#i', '', $html);
    if ($n1 + $n2) {
      $out['notes'][] = 'Footer text: left out the Yale wordmark and the accessibility, privacy and copyright line the YaleSites footer already shows.';
    }
    return trim($html);
  };
  $texts = [];
  $columns = [];
  $logos = [];
  $msg = $var('footer_message_msg');
  $msg_html = $platform_dupes(is_array($msg) ? trim((string) ($msg['value'] ?? '')) : trim((string) $msg));
  $placed_message = FALSE;
  foreach ($blocks as $b) {
    if ($b->module === 'footer_message') {
      $placed_message = TRUE;
      if (trim(strip_tags($msg_html)) !== '') {
        $texts[] = $msg_html;
      }
    }
    elseif ($b->module === 'menu' && $b->delta === 'menu-social-buttons') {
      // Social icons: both footers show them (ys_core.social_links, set in pre).
    }
    elseif ($b->module === 'block') {
      $body = (string) $d7->query('SELECT body FROM {block_custom} WHERE bid = :d', [':d' => $b->delta])->fetchField();
      // Round 6 (isaacslab): a footer block holding the Google Analytics
      // <script> printed the code as text; D7 ran it, never showed it.
      $body = preg_replace('#<(script|style|noscript)\b.*?</\1>#is', '', $body);
      $body = $platform_dupes($body);
      // Loop 2026-12-21 (mbb): screen-reader-only labels and icon-font links
      // (the Yale mark) aren't footer text; the YaleSites footer has its own.
      $body = HtmlToLayoutBuilder::dropHiddenText($body);
      // Michael (2026-10-24): a pasted newsletter signup form (environment-
      // review's Mailchimp embed) can't work on YaleSites. Drop the form and
      // the heading that labels it, and say so; a person decides.
      if (preg_match('#<form\b[^>]*action=["\']([^"\']*)#i', $body, $fm)) {
        $body = preg_replace('#<!--\s*Begin\s+Mail\s*Chimp.*?End\s+mc_embed_signup\s*-->#is', '', $body);
        $body = preg_replace('#<form\b.*?</form>#is', '', $body);
        $body = preg_replace('#<(h[1-6]|p|strong)\b[^>]*>[^<]*\b(subscribe|sign up|updates by e-?mail|newsletter|mailing list)\b[^<]*</\1>\s*(<div[^>]*>\s*</div>\s*)*$#is', '', trim($body));
        // Gap board (Michael, 2026-10-30, newsletter-embedded-forms): the
        // owner rebuilds it as a Microsoft Form.
        $out['notes'][] = 'Soft blocker: D7 footer had a newsletter signup form (posts to ' . (parse_url(str_starts_with($fm[1], '//') ? 'https:' . $fm[1] : $fm[1], PHP_URL_HOST) ?: $fm[1]) . '); forms can\'t come over and the footer can\'t hold one, so it was left out. Rebuild it as a Microsoft Form on a page (Embed block) and link to that page from the footer (newsletter-embedded-forms ruling).';
      }
      $title = $b->title !== '<none>' ? trim((string) $b->title) : '';
      $doc = new \DOMDocument();
      @$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $body . '</div>');
      $xp = new \DOMXPath($doc);
      $anchors = $xp->query('//li/a');
      $plain = trim(preg_replace('/\s+/', ' ', $doc->textContent));
      $link_text = '';
      foreach ($anchors as $a) {
        $link_text .= $a->textContent;
      }
      // A block that is mostly a list of links becomes a link column.
      if ($anchors->length >= 2 && strlen(trim($link_text)) >= 0.6 * strlen($plain)) {
        $col = ['heading' => $title, 'links' => []];
        foreach ($anchors as $a) {
          $col['links'][] = ['link_url' => $a->getAttribute('href'), 'link_title' => trim($a->textContent)];
        }
        $columns[] = $col;
      }
      else {
        $social_promo = HtmlToLayoutBuilder::isSocialPromoBlock((string) $b->title, (string) $d7->query('SELECT info FROM {block_custom} WHERE bid = :d', [':d' => $b->delta])->fetchField(), (string) $b->region);
        if ($social_promo && $xp->query('//img')->length) {
          $out['notes'][] = "Footer block {$b->delta} (" . ($title ?: $b->region) . ') is a social account promo: its images were left out of the footer logos (the footer shows the social icons).';
        }
        foreach ($xp->query('//img') as $img) {
          $parent = $img->parentNode;
          if ($social_promo) {
            $parent->nodeName === 'a' ? $parent->parentNode->removeChild($parent) : $parent->removeChild($img);
            continue;
          }
          $logos[] = [
            'src' => $img->getAttribute('src'),
            'alt' => $img->getAttribute('alt'),
            'url' => $parent->nodeName === 'a' ? $parent->getAttribute('href') : '',
          ];
          $parent->nodeName === 'a' ? $parent->parentNode->removeChild($parent) : $parent->removeChild($img);
        }
        $html = '';
        foreach ($doc->getElementsByTagName('div')->item(0)->childNodes as $child) {
          $html .= $doc->saveHTML($child);
        }
        if (trim(strip_tags($html)) !== '') {
          $texts[] = ($title !== '' ? "<h2>$title</h2>" : '') . trim($html);
        }
      }
    }
    elseif (in_array($b->module, ['menu', 'menu_block'], TRUE)) {
      $menu = $b->module === 'menu' ? $b->delta : (string) ($var("menu_block_{$b->delta}_parent") ?: '');
      $menu = explode(':', $menu)[0];
      $rows = $d7->query("SELECT link_title, link_path FROM {menu_links} WHERE menu_name = :m AND hidden = 0 AND depth = 1 ORDER BY weight", [':m' => $menu])->fetchAll();
      // Michael (showcase, titleix): D7 hides links to unpublished or
      // deleted pages (titleix's footer menu showed 6 of 28 top links).
      $rows = array_values(array_filter($rows, static function ($r) use ($d7): bool {
        if (!preg_match('#^node/(\d+)$#', (string) $r->link_path, $nm)) {
          return TRUE;
        }
        return (bool) $d7->query('SELECT status FROM {node} WHERE nid = :n', [':n' => $nm[1]])->fetchField();
      }));
      if ($rows) {
        $col = ['heading' => $b->title !== '<none>' ? (string) $b->title : '', 'links' => []];
        foreach ($rows as $r) {
          $col['links'][] = ['link_url' => $r->link_path, 'link_title' => $r->link_title];
        }
        $columns[] = $col;
      }
    }
    else {
      $out['notes'][] = "Footer block {$b->module}:{$b->delta} ({$b->region}) has no mega footer slot: rebuild by hand if it matters.";
    }
  }
  // Footer-no-contact (Michael, chat, 2026-11-02 evening; replaces
  // footer-short-contact and the footer half of homepage-contact): the footer
  // carries no contact text. A footer text holding an address, a phone or an
  // email, and the homepage contact block (the converter set it aside), make
  // one reusable "Contact information" block (placed below, once pages can
  // be built). A footer text with no contact info stays, without the lines
  // the YaleSites footer already shows. A roster of people's emails becomes
  // a Contact page.
  $contact_src = [];
  $kept_texts = [];
  foreach ($texts as $t) {
    $c = HtmlToLayoutBuilder::contactBlock([$t]);
    if ($c['found']) {
      $contact_src[] = $t;
      // Michael (chat, 2026-12-21, footer-one-to-one, narrows
      // footer-no-contact): what D7's footer showed comes over as close to
      // one to one as the YaleSites footer allows, so a site title and
      // address in the D7 footer stay in the footer text. Nothing is added
      // that D7's footer didn't show. The Contact information block is
      // still made from them as before.
      if (!$c['roster']) {
        $kept_texts[] = trim($t);
        $out['notes'][] = 'Footer: D7\'s footer title and address stay in the footer text (footer-one-to-one): ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($t))), 0, 160);
      }
    }
    else {
      if ($c['kept'] !== '') {
        $kept_texts[] = $c['kept'];
      }
      $out['notes'] = array_merge($out['notes'], $c['notes']);
    }
  }
  $src_plain = preg_replace('/\s+/', ' ', strip_tags(implode(' ', $contact_src)));
  foreach (\Drupal::state()->get('ys_migrate_spike.footer_contact', []) as $contact) {
    $plain = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<h2>.*?</h2>#s', '', $contact))));
    if ($plain !== '' && !str_contains($src_plain, $plain)) {
      $contact_src[] = $contact;
      $out['notes'][] = 'Homepage contact block left the homepage for the Contact information block (footer-no-contact).';
    }
  }
  $short = HtmlToLayoutBuilder::contactBlock($contact_src);
  $contact_html = $short['text'];
  $texts = $kept_texts;
  $footer_roster = $short['roster'];
  $out['notes'] = array_merge($out['notes'], $short['notes']);
  if ($contact_src && $contact_html === '') {
    $out['notes'][] = 'Contact information block not made: the D7 contact text had no address, phone or shared email (only people\'s emails or other details). Left out: ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(implode(' ', $contact_src)))), 0, 300);
  }
  // Links the YaleSites footer already shows leave the link columns too
  // (EALL's Accessibility at Yale).
  foreach ($columns as $i => $col) {
    $columns[$i]['links'] = array_values(array_filter($col['links'], static fn($l) => !preg_match('/accessibility at yale|privacy policy|copyright/i', $l['link_title'])));
    // Michael (chat, 2026-12-21, footer-one-to-one): the YaleSites footer
    // already links the Yale mark to yale.edu, so a D7 footer link to the
    // yale.edu home page is a duplicate. Each drop is logged.
    foreach ($columns[$i]['links'] as $k => $l) {
      if (HtmlToLayoutBuilder::isYaleHomeLink((string) $l['link_url'])) {
        $out['notes'][] = sprintf('Footer: "%s" (yale.edu) left out: the YaleSites footer already links the Yale mark there (footer-one-to-one).', $l['link_title']);
        unset($columns[$i]['links'][$k]);
      }
    }
    $columns[$i]['links'] = array_values($columns[$i]['links']);
  }
  $columns = array_values(array_filter($columns, static fn($c) => $c['links'] !== []));
  // Michael (chat 2026-12-21, footer-one-link-group-flows): one long D7 link
  // group fills the first column (5 links, D7's heading) and flows into the
  // second with no heading. Login links go first, so they don't count.
  $columns = array_map(static fn($c) => ['links' => array_values(array_filter($c['links'], static fn($l) => !preg_match('#(^|/)(user(/login)?|cas)(\?|$)#', (string) $l['link_url'])))] + $c, $columns);
  $flowed = HtmlToLayoutBuilder::flowFooterColumns($columns);
  if (count($flowed) !== count($columns)) {
    $out['notes'][] = sprintf('Footer: D7\'s one link list (%d links) fills both link columns, 5 in the first under its heading and the rest in the second with no heading (footer-one-link-group-flows).', count($columns[0]['links']));
    $columns = $flowed;
  }
  // Batch-2 calls board (Michael, 2026-10-29, Yale-Smithsonian): partner or
  // school logos on the homepage (the converter set them aside) join the
  // footer logos.
  foreach (\Drupal::state()->get('ys_migrate_spike.footer_logos', []) as $logo) {
    if (!in_array($logo['src'], array_column($logos, 'src'), TRUE)) {
      $logos[] = $logo;
      $out['notes'][] = 'Homepage logo moved to the footer logos: ' . ($logo['alt'] ?: basename($logo['src'])) . '.';
    }
  }
  if (!$placed_message && trim(strip_tags($msg_html)) !== '') {
    $out['notes'][] = 'D7 has a footer message that is not placed on the live site: skipped.';
  }

  // Internal D7 paths become the new node's path; external links stay as-is.
  $fix_url = static function (string $url) use ($host, $node_for, $lookup): string {
    $url = preg_replace('#^https?://' . preg_quote($host, '#') . '#i', '', trim($url));
    if (preg_match('#^/?node/(\d+)#', $url, $m) && ($nid = $node_for($m[1]))) {
      return "/node/$nid";
    }
    if (preg_match('#^/?user/(\d+)#', $url, $m) && ($nid = $lookup('migrate_map_spike_profiles', $m[1]))) {
      return "/node/$nid";
    }
    if (!preg_match('#^(https?:|mailto:|tel:|/|\#)#', $url)) {
      $url = '/' . $url;
    }
    return $url;
  };

  // Footer-title-case inputs: D7 styled the footer in caps (probe), and the
  // site's own initials (MB&B) stay as written.
  $footer_upper = !empty($probe['footerUpper']);
  $site_initials = [];
  foreach ([(string) $var('site_name'), ...array_map(static fn($t) => strip_tags((string) $t), $texts)] as $src) {
    if (preg_match_all('/\b\p{Lu}{2,}(?:&\p{Lu}+)?\b/u', $src, $am)) {
      $site_initials = array_merge($site_initials, $am[0]);
    }
  }
  if ($texts || $columns || $logos) {
    $set('ys_core.footer_settings', 'footer_variation', 'mega',
      sprintf('D7 footer has content: %d text block(s), %d link list(s), %d logo(s)', count($texts), count($columns), count($logos)));
    if ($texts) {
      // Loop round 5 (wgss): D7's "<br />" plus a line break became two
      // breaks under basic_html's line-break filter, so every address line
      // had a blank line after it. The same ruling as body text.
      $set('ys_core.footer_settings', 'content.text', ['value' => HtmlToLayoutBuilder::footerTextBreaks(implode("\n", $texts)), 'format' => 'basic_html'], 'D7 footer message and text blocks');
    }
    foreach (array_slice($columns, 0, 2) as $i => $col) {
      $n = $i + 1;
      // D7 login links (user/login, CAS) mean nothing on YaleSites: drop them.
      $col['links'] = array_values(array_filter($col['links'], static fn($l) => !preg_match('#(^|/)(user(/login)?|cas)(\?|$)#', $l['link_url'])));
      // Michael (chat, 2026-12-21, footer-title-case): no ALL CAPS in the
      // footer, typed or styled. Each relabel is logged for the owner.
      $relabel = static function (string $label) use (&$out, $footer_upper, $site_initials): string {
        $all_caps = (bool) preg_match('/\p{Lu}/u', $label) && !preg_match('/\p{Ll}/u', $label);
        if (!$all_caps && !$footer_upper) {
          return $label;
        }
        $new = HtmlToLayoutBuilder::footerTitleCase($label, $site_initials);
        if ($new !== $label) {
          $out['notes'][] = sprintf('Footer label relabeled to Title Case (footer-title-case): "%s" is now "%s".', $label, $new);
        }
        return $new;
      };
      $links = array_map(static fn($l) => ['link_url' => $fix_url($l['link_url']), 'link_title' => $relabel((string) $l['link_title'])], $col['links']);
      $col['heading'] = $relabel((string) $col['heading']);
      $set('ys_core.footer_settings', "links.links_col_{$n}_heading", $col['heading'], 'D7 footer link list title');
      $set('ys_core.footer_settings', "links.links_col_$n", $links, 'D7 footer link list');
    }
    if (count($columns) > 2) {
      $out['notes'][] = sprintf('D7 footer has %d link lists; the mega footer holds 2. The rest were dropped.', count($columns));
    }
    $logo_values = [];
    foreach ($logos as $logo) {
      $path = parse_url($logo['src'], PHP_URL_PATH) ?: '';
      if (!preg_match('#/files/(?:styles/[^/]+/public/)?(.+)$#', $path, $m)) {
        $out['notes'][] = "Footer logo not in the site's files: {$logo['src']}";
        continue;
      }
      $staged = 'public://d7_source/' . rawurldecode($m[1]);
      $uri = 'public://d7/' . rawurldecode($m[1]);
      $fs = \Drupal::service('file_system');
      if (!file_exists($fs->realpath($staged) ?: $staged)) {
        $out['notes'][] = "Footer logo file was not staged: {$m[1]}";
        continue;
      }
      $dir = dirname($uri);
      $fs->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
      $fs->copy($staged, $uri, FileExists::Replace);
      $file = \Drupal::entityTypeManager()->getStorage('file')->create(['uri' => $uri, 'status' => 1, 'uid' => 1]);
      $file->save();
      $media = \Drupal::entityTypeManager()->getStorage('media')->create([
        'bundle' => 'image',
        'name' => basename($uri),
        'status' => 1,
        // Alt text ruling: never a file name. An empty alt is left for the
        // owner (hub fix, 2026-10-29, YIBS).
        'field_media_image' => ['target_id' => $file->id(), 'alt' => (string) $logo['alt']],
      ]);
      $media->save();
      // Michael (hub note, 2026-12-15, funding.yale.edu): a wide wordmark
      // (2.5:1 or wider) is the footer's School Logo, the horizontal slot;
      // the square logo slots crop it ("hips").
      $size = @getimagesize($fs->realpath($uri) ?: $uri);
      if (!isset($school_logo) && $size && $size[1] > 0 && $size[0] >= 2.5 * $size[1]) {
        $school_logo = ['media' => (string) $media->id(), 'url' => $logo['url'] ? $fix_url($logo['url']) : '/'];
        // The School Logo slot crops to 3:1; a wider wordmark (funding's is
        // 270x28) is set on a clear 3:1 canvas so all of it shows.
        $real = $fs->realpath($uri);
        if ($real && $size[0] > 3 * $size[1] && ($src = @imagecreatefromstring((string) file_get_contents($real)))) {
          $ch = (int) ceil($size[0] / 3);
          $canvas = imagecreatetruecolor($size[0], $ch);
          imagealphablending($canvas, FALSE);
          imagesavealpha($canvas, TRUE);
          imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
          imagealphablending($canvas, TRUE);
          imagecopy($canvas, $src, 0, intdiv($ch - $size[1], 2), 0, 0, $size[0], $size[1]);
          if (preg_match('/\.png$/i', $real)) {
            imagepng($canvas, $real);
          }
          else {
            imagealphablending($canvas, FALSE);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopy($canvas, $src, 0, intdiv($ch - $size[1], 2), 0, 0, $size[0], $size[1]);
            imagejpeg($canvas, $real, 92);
          }
          $out['notes'][] = 'Footer School Logo: ' . basename($uri) . " padded to 3:1 so the slot's crop keeps all of it";
        }
        continue;
      }
      $logo_values[] = ['logo' => (string) $media->id(), 'logo_url' => $logo['url'] ? $fix_url($logo['url']) : ''];
    }
    if (count($logo_values) > 2) {
      $out['notes'][] = sprintf('Footer has %d logos; the footer settings form holds 2, so an editor sees only the first 2 there (all show on the site).', count($logo_values));
    }
    if ($logo_values) {
      $set('ys_core.footer_settings', 'content.logos', $logo_values, 'images in D7 footer blocks and homepage logos');
    }
    if (isset($school_logo)) {
      $set('ys_core.footer_settings', 'content.school_logo', $school_logo['media'], 'a wide D7 footer wordmark goes in the horizontal School Logo slot (hub note 2026-12-15)');
      $set('ys_core.footer_settings', 'content.school_logo_url', $school_logo['url'], 'the wordmark\'s link');
    }
    // Cycle 8 (wrg): the one D7 footer logo was not in the site's files, so
    // the mega footer had nothing in it and its empty text printed a PHP
    // notice on every page. A footer with nothing that came over is basic.
    $landed = array_filter(array_keys($out['set'] ?? []), static fn($k) => preg_match('#^ys_core\.footer_settings:(content\.|links\.)#', $k));
    if (!$landed) {
      $set('ys_core.footer_settings', 'footer_variation', 'basic', 'D7 footer content could not be brought over (see the footer notes), so the footer stays basic');
    }
  }
  else {
    $set('ys_core.footer_settings', 'footer_variation', 'basic', 'D7 footer shows only the default Yale footer and social icons');
  }

  $nodes = \Drupal::entityTypeManager()->getStorage('node');

  // --- Profile publications (day board, Michael 2026-10-24): the Yale D7
  // template's "Dynamic Author Block" listed a person's publications (by
  // field_professor) on their profile, titled "Books" or "Publications". Each
  // profile gets that list as Custom Cards: the migrated resource, with its
  // cover. Same items, count, order and heading as D7 (no-new-content rule).
  $pub_block = $d7->query("SELECT b.title, d.display_options FROM {block} b JOIN {views_view} v ON 1 = 1
    JOIN {views_display} d ON d.vid = v.vid AND b.delta = CONCAT(v.name, '-', d.id)
    WHERE b.module = 'views' AND b.theme = :t AND b.status = 1 AND b.region <> '-1'", [':t' => (string) $var('theme_default')])->fetchAll();
  foreach ($pub_block as $pb) {
    $opts = @unserialize((string) $pb->display_options, ['allowed_classes' => FALSE]) ?: [];
    $arg = array_values($opts['arguments'] ?? [])[0] ?? NULL;
    if (!$arg || ($arg['default_argument_type'] ?? '') !== 'user' || !preg_match('/^field_data_(field_\w+)$/', (string) ($arg['table'] ?? ''), $am)) {
      continue;
    }
    $field = $am[1];
    // Day round 16 (yalesite448): a view can point at a deleted field.
    if (!$d7->schema()->tableExists("field_data_$field") || !$d7->schema()->fieldExists("field_data_$field", "{$field}_target_id")) {
      continue;
    }
    $heading = $pb->title !== '' && $pb->title !== '<none>' ? (string) $pb->title : (string) ($opts['title'] ?? '');
    $limit = (int) ($opts['pager']['options']['items_per_page'] ?? 0) ?: 10;
    $date = $d7->schema()->tableExists('field_data_field_publication_date') ? 'field_publication_date' : ($d7->schema()->tableExists('field_data_field_publication_year') ? 'field_publication_year' : '');
    $order = $date ? "LEFT JOIN {field_data_$date} y ON y.entity_id = n.nid AND y.entity_type = 'node' WHERE" : 'WHERE';
    $added = 0;
    foreach ($d7->query("SELECT DISTINCT {$field}_target_id FROM {field_data_$field} WHERE entity_type = 'node' AND deleted = 0")->fetchCol() as $uid) {
      $profile_nid = $lookup('migrate_map_spike_profiles', $uid);
      $profile = $profile_nid ? $nodes->load($profile_nid) : NULL;
      if (!$profile) {
        continue;
      }
      $pubs = $d7->query("SELECT n.nid FROM {node} n JOIN {field_data_$field} p ON p.entity_id = n.nid AND p.entity_type = 'node' AND p.deleted = 0
        $order n.status = 1 AND p.{$field}_target_id = :u ORDER BY " . ($date ? "y.{$date}_value DESC, " : '') . "n.title LIMIT $limit", [':u' => $uid])->fetchCol();
      $cards = [];
      foreach ($pubs as $pub_nid) {
        $res = ($rid = $lookup('migrate_map_spike_resources', $pub_nid)) ? $nodes->load($rid) : NULL;
        if (!$res) {
          continue;
        }
        $card = \Drupal::entityTypeManager()->getStorage('paragraph')->create([
          'type' => 'custom_card',
          'field_heading' => ['value' => HtmlToLayoutBuilder::plainHeading($res->label()), 'format' => 'heading_html'],
          'field_link' => ['uri' => 'entity:node/' . $res->id(), 'title' => $res->label()],
        ] + ($res->hasField('field_teaser_media') && !$res->get('field_teaser_media')->isEmpty() ? ['field_image' => ['target_id' => $res->get('field_teaser_media')->target_id]] : []));
        $card->save();
        $cards[] = ['target_id' => $card->id(), 'target_revision_id' => $card->getRevisionId()];
      }
      if (!$cards) {
        continue;
      }
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'custom_cards',
        'info' => $heading ?: 'Publications',
        'reusable' => FALSE,
        'field_cards' => $cards,
      ] + ($heading !== '' ? ['field_heading' => ['value' => HtmlToLayoutBuilder::plainHeading($heading), 'format' => 'heading_html']] : []));
      $block->save();
      $layout = $profile->get('layout_builder__layout');
      $layout->appendSection(new Section('layout_onecol', ['label' => $heading ?: 'Publications'], [
        new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
          'id' => 'inline_block:custom_cards',
          'label' => $heading ?: 'Publications',
          'provider' => 'layout_builder',
          'label_display' => FALSE,
          'view_mode' => 'full',
          'block_revision_id' => $block->getRevisionId(),
          'context_mapping' => [],
        ]),
      ], ['layout_builder_lock' => ['lock' => []]]));
      $profile->save();
      $added++;
    }
    if ($added) {
      $out['notes'][] = "D7 \"$heading\" list on profiles (publications by $field): $added profile(s) got it as Custom Cards of their migrated resources (day board).";
    }
  }

  // --- Menu links to D7 taxonomy term pages (night-calls board, Michael,
  // 2026-10-25, environment-review): they leave the menu, the posts tagged
  // with those topics get the same post categories, and the parent's listing
  // page gets a View with a Category filter (below).
  $topic_pages = [];
  $topic_page_for = static function (int $d7_tid, string $tname) use ($d7, $nodes, &$topic_pages, &$out): ?int {
    $row = $d7->query('SELECT description FROM {taxonomy_term_data} WHERE tid = :t', [':t' => $d7_tid])->fetchAssoc();
    $html = trim((string) ($row['description'] ?? ''));
    if ($d7->schema()->tableExists('field_data_field_body')) {
      $html .= (string) $d7->query("SELECT field_body_value FROM {field_data_field_body} WHERE entity_type = 'taxonomy_term' AND entity_id = :t AND deleted = 0", [':t' => $d7_tid])->fetchField();
    }
    $text = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($tname === '' || (mb_strlen($text) < 40 && !preg_match('/<img\b/i', $html))) {
      return NULL;
    }
    // Its list: pages D7 tagged with the topic (WGGC's papers), by a tag.
    $listed = '';
    $types = $d7->query('SELECT DISTINCT n.type FROM {node} n JOIN {taxonomy_index} ti ON ti.nid = n.nid WHERE ti.tid = :t AND n.status = 1', [':t' => $d7_tid])->fetchCol();
    $page_types = TypeMap::pageTypes((array) \Drupal::state()->get('ys_migrate_spike.type_map', []));
    $ltypes = array_values(array_intersect(array_map('strval', $types), array_map('strval', $page_types)));
    if ($ltypes) {
      $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      $found = $terms->loadByProperties(['vid' => 'tags', 'name' => mb_substr($tname, 0, 255)]);
      $tag = $found ? reset($found) : $terms->create(['vid' => 'tags', 'name' => mb_substr($tname, 0, 255)]);
      $tag->isNew() && $tag->save();
      $pending = (array) \Drupal::state()->get('ys_migrate_spike.term_lists', []);
      foreach ($ltypes as $lt) {
        $pending["tags:{$tag->id()}:$lt"] = ['type' => $lt, 'd7' => [$d7_tid], 'field' => 'field_tags', 'tid' => (int) $tag->id()];
      }
      \Drupal::state()->set('ys_migrate_spike.term_lists', $pending);
      $listed = '<p>[[spike:pages:tag.' . $tag->id() . ':list_item|]]</p>';
    }
    $exec = new class implements \Drupal\migrate\MigrateExecutableInterface {
      public array $messages = [];
      public function import() { return 0; }
      public function rollback() { return 0; }
      public function processRow(\Drupal\migrate\Row $row, ?array $process = NULL, $value = NULL) {}
      public function saveMessage($message, $level = 1) { $this->messages[] = (string) $message; }
    };
    try {
      $builder = HtmlToLayoutBuilder::create(\Drupal::getContainer(), ['file_dest_dir' => 'd7'], 'spike_html_to_layout_builder', []);
      $sections = $builder->transform($html . $listed, $exec, new \Drupal\migrate\Row(['nid' => '', 'type' => 'page', 'title' => $tname]), 'layout_builder__layout');
    }
    catch (\Throwable $t) {
      $out['notes'][] = sprintf('Topic "%s" has a write-up but its page could not be built (%s) (call-topic-pages-with-text).', $tname, mb_substr($t->getMessage(), 0, 100));
      return NULL;
    }
    $alias = (string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "taxonomy/term/$d7_tid"])->fetchField();
    $page = $nodes->create(['type' => 'page', 'title' => mb_substr($tname, 0, 255), 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
    $page->set('layout_builder__layout', $sections);
    if ($alias !== '') {
      $page->set('path', ['alias' => '/' . ltrim($alias, '/'), 'pathauto' => 0]);
    }
    $page->save();
    $topic_pages[] = $tname;
    $out['notes'][] = sprintf('Topic "%s" had its own write-up on D7: it is a page at /%s with the write-up%s (call-topic-pages-with-text).', $tname, $alias ?: 'node/' . $page->id(), $listed !== '' ? ' and a list of the pages tagged with it' : '');
    return (int) $page->id();
  };
  $menu_links = \Drupal::entityTypeManager()->getStorage('menu_link_content');
  $topic_parents = [];
  $topics = [];
  foreach ($menu_links->loadByProperties(['menu_name' => 'main']) as $link) {
    if (!preg_match('#^(?:(?:base|internal):/?taxonomy/term/|(entity):taxonomy_term/)(\d+)$#', (string) $link->get('link')->uri, $tm)) {
      continue;
    }
    $tm = [$tm[0], $tm[2], $tm[1]];
    $name = (string) ($d7->query('SELECT name FROM {taxonomy_term_data} WHERE tid = :t', [':t' => $tm[1]])->fetchField() ?: $link->label());
    // The menu import turns a D7 term link into an entity link when a local
    // term happens to have the same id (WGGC: "Changing Climates 2014" went to
    // the tag "credit"). It is the D7 term only when the names agree.
    if ($tm[2] === 'entity' && mb_strtolower(trim(html_entity_decode($name))) !== mb_strtolower(trim(html_entity_decode((string) $link->label())))) {
      continue;
    }
    // Loop board (Michael, 2026-12-21, call-topic-pages-with-text "page"):
    // a topic with its own write-up (WGGC's projects: text, a group photo)
    // is a page at the term's D7 address with that write-up, then a list of
    // the pages tagged with it (its papers); the menu link opens it.
    if (($topic_page = $topic_page_for((int) $tm[1], trim(html_entity_decode($name)))) !== NULL) {
      $link->set('link', ['uri' => 'entity:node/' . $topic_page] + ($link->get('link')->first()?->getValue() ?? []))->save();
      continue;
    }
    $topics[$name] = TRUE;
    $parent = (string) $link->getParentId();
    if ($parent !== '') {
      $topic_parents[$parent] = TRUE;
    }
    // Its children (rare) move up to its parent.
    foreach ($menu_links->loadByProperties(['menu_name' => 'main', 'parent' => $link->getPluginId()]) as $child) {
      $child->set('parent', $parent)->save();
    }
    $link->delete();
  }
  if ($topics) {
    $tagged = 0;
    $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $category = static function (string $name) use ($terms): int {
      $found = $terms->loadByProperties(['vid' => 'post_category', 'name' => $name]);
      $term = $found ? reset($found) : $terms->create(['vid' => 'post_category', 'name' => $name]);
      $term->isNew() && $term->save();
      return (int) $term->id();
    };
    foreach ($nodes->loadByProperties(['type' => 'post']) as $post) {
      $add = [];
      foreach ($post->get('field_tags')->referencedEntities() as $tag) {
        if (isset($topics[$tag->label()])) {
          $add[] = $category($tag->label());
        }
      }
      if ($add) {
        $have = array_column($post->get('field_category')->getValue(), 'target_id');
        $post->set('field_category', array_map(static fn($t) => ['target_id' => $t], array_values(array_unique(array_merge(array_map('intval', $have), $add)))));
        $post->save();
        $tagged++;
      }
    }
    $out['notes'][] = sprintf('Main menu links to %d D7 topic (taxonomy term) pages left out (night-calls board); %d post(s) got those topics as post categories for a Category filter.', count($topics), $tagged);
  }

  // --- Menu links to D7 Views pages (Michael, live look 2026-10-24, music):
  // "News", "Calendar" and "People" in the main menu pointed at D7 Views
  // pages, lists D7 built on the fly, so nothing migrated there and the
  // YaleSites links were 404s. Each becomes a page at the same path, titled
  // with the menu link's own words, holding a View block of the same kind.
  $alias_manager = \Drupal::service('path_alias.manager');
  $view_pages = 0;
  // D7's page size per View block made here (sparse teaser images below).
  $d7_page_size = [];
  $page_display = \Drupal::entityTypeManager()->getStorage('entity_view_display')->load('node.page.default');
  $default_sections = $page_display ? (array) $page_display->getThirdPartySetting('layout_builder', 'sections', []) : [];
  // FAQ ruling (Michael, 2026-10-23; unmigrated-content audit 2026-12-18:
  // one FAQ page per site, grouped by the D7 FAQ category when there is one):
  // a page of Accordions of the site's published FAQ nodes, and each FAQ's
  // own D7 URL redirects to it. A Yale-only FAQ stays off the public page.
  $faq_types_all = array_values(array_unique(array_merge(array_map('strval', $d7->query("SELECT DISTINCT type FROM {node} WHERE status = 1 AND type LIKE '%faq%'")->fetchCol()),
    array_map('strval', array_keys((array) \Drupal::state()->get('ys_migrate_spike.faq_types', []))))));
  // The FAQ page's node id once it exists.
  $faq_built = 0;
  $faq_cas_file = \Drupal::service('file_system')->realpath('public://d7_source/cas_only.json');
  $faq_yale_only = [];
  foreach (($faq_cas_file && is_file($faq_cas_file) ? json_decode(file_get_contents($faq_cas_file), TRUE) : []) ?: [] as $cas_page) {
    $faq_yale_only[(string) $cas_page['src']] = (string) $cas_page['path'];
  }
  $build_faq_page = static function (string $title, string $path, string $order) use ($d7, $nodes, $default_sections, $faq_types_all, $faq_yale_only): array {
    $etm = \Drupal::entityTypeManager();
    $faqs = $faq_types_all ? $d7->query("SELECT n.nid, n.title, n.type, b.body_value FROM {node} n
      LEFT JOIN {field_data_body} b ON b.entity_type = 'node' AND b.entity_id = n.nid AND b.deleted = 0
      WHERE n.status = 1 AND n.type IN (:t[]) ORDER BY $order", [':t[]' => $faq_types_all])->fetchAll() : [];
    $held = array_values(array_filter(array_map(static fn($f) => $faq_yale_only["node/{$f->nid}"] ?? NULL, $faqs)));
    $faqs = array_values(array_filter($faqs, static fn($f) => !isset($faq_yale_only["node/{$f->nid}"])));
    // The D7 FAQ category of each FAQ, from its type's category field.
    $category = [];
    foreach ($faq_types_all as $ftype) {
      $ffields = $d7->query("SELECT i.field_name, c.type FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0", [':b' => $ftype])->fetchAllKeyed();
      $cfield = TypeMap::faqCategoryField($ffields);
      if ($cfield === NULL || !$d7->schema()->tableExists("field_data_$cfield")) {
        continue;
      }
      $col = $d7->schema()->fieldExists("field_data_$cfield", "{$cfield}_tid") ? "{$cfield}_tid" : "{$cfield}_value";
      foreach ($d7->query("SELECT entity_id, $col FROM {field_data_$cfield} WHERE entity_type = 'node' AND bundle = :b AND deleted = 0 AND delta = 0", [':b' => $ftype])->fetchAllKeyed() as $fnid => $fval) {
        $category[(int) $fnid] = (string) PersonNode::groupName($cfield, $fval);
      }
    }
    $groups = D7Context::faqGroups(array_map(static fn($f) => $category[(int) $f->nid] ?? '', $faqs));
    $components = [];
    foreach ($groups as [$heading, $indexes]) {
      $items = [];
      foreach ($indexes as $i) {
        $answer = trim((string) $faqs[$i]->body_value);
        $text = $etm->getStorage('paragraph')->create(['type' => 'text', 'field_text' => ['value' => preg_match('/^\s*</', $answer) ? $answer : "<p>$answer</p>", 'format' => 'basic_html']]);
        $text->save();
        $item = $etm->getStorage('paragraph')->create([
          'type' => 'accordion_item',
          'field_heading' => ['value' => trim(strip_tags(html_entity_decode((string) $faqs[$i]->title))), 'format' => 'heading_html'],
          'field_content' => [['target_id' => $text->id(), 'target_revision_id' => $text->getRevisionId()]],
        ]);
        $item->save();
        $items[] = ['target_id' => $item->id(), 'target_revision_id' => $item->getRevisionId()];
      }
      $block = $etm->getStorage('block_content')->create([
        'type' => 'accordion',
        'info' => $heading !== '' ? $heading : $title,
        'reusable' => FALSE,
        'field_accordion_items' => $items,
      ] + ($heading !== '' ? ['field_heading' => ['value' => HtmlToLayoutBuilder::plainHeading($heading), 'format' => 'heading_html']] : []));
      $block->save();
      $components[] = new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
        'id' => 'inline_block:accordion',
        'label' => $heading !== '' ? $heading : $title,
        'provider' => 'layout_builder',
        'label_display' => FALSE,
        'view_mode' => 'full',
        'block_revision_id' => $block->getRevisionId(),
        'context_mapping' => [],
      ]);
    }
    $note = $held ? ' Yale-only FAQs kept off this public page: /' . implode(', /', $held) . '.' : '';
    if (!$components) {
      return ['page' => NULL, 'count' => 0, 'moved' => 0, 'note' => $note];
    }
    $page = $nodes->create(['type' => 'page', 'title' => $title, 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
    $page->set('layout_builder__layout', array_merge($default_sections, [
      new Section('layout_onecol', ['label' => 'Content Section'], $components, ['layout_builder_lock' => ['lock' => []]]),
    ]));
    if ($path !== '') {
      $page->set('path', ['alias' => "/$path", 'pathauto' => 0]);
    }
    $page->save();
    $redirects = $etm->getStorage('redirect');
    $moved = 0;
    foreach ($faqs as $faq) {
      foreach ($d7->query("SELECT alias FROM {url_alias} WHERE source = :s", [':s' => "node/{$faq->nid}"])->fetchCol() as $alias) {
        if (!$redirects->loadByProperties(['redirect_source__path' => $alias])) {
          $redirects->create(['redirect_source' => ['path' => $alias], 'redirect_redirect' => ['uri' => 'entity:node/' . $page->id()], 'status_code' => 301])->save();
          $moved++;
        }
      }
    }
    if (count($groups) > 1) {
      $note = ' The FAQs are grouped by their D7 category (' . count($groups) . ' Accordions).' . $note;
    }
    return ['page' => $page, 'count' => count($faqs), 'moved' => $moved, 'note' => $note];
  };
  // footer-no-contact (above): a footer roster becomes a Contact page,
  // unless the site already has one at /contact.
  if ($footer_roster !== '') {
    if ($alias_manager->getPathByAlias('/contact') !== '/contact') {
      $out['notes'][] = 'Footer roster: the site already has a /contact page, so the roster was not added. Check it lists these people: ' . trim(preg_replace('/\s+/', ' ', strip_tags($footer_roster)));
    }
    else {
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'text',
        'info' => 'Contact',
        'reusable' => FALSE,
        'field_text' => ['value' => $footer_roster, 'format' => 'basic_html'],
      ]);
      $block->save();
      $contact_page = $nodes->create(['type' => 'page', 'title' => 'Contact', 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
      $contact_page->set('layout_builder__layout', array_merge($default_sections, [
        new Section('layout_onecol', ['label' => 'Content Section'], [
          new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
            'id' => 'inline_block:text',
            'label' => 'Contact',
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $block->getRevisionId(),
            'context_mapping' => [],
          ]),
        ], ['layout_builder_lock' => ['lock' => []]]),
      ]));
      $contact_page->set('path', ['alias' => '/contact', 'pathauto' => 0]);
      $contact_page->save();
      $out['notes'][] = 'Footer roster moved to a new Contact page at /contact (footer-no-contact ruling). It is not in the menu: a site builder decides where it goes.';
    }
  }
  // Footer-no-contact: the reusable Contact information block. Placement (our
  // read, proposed): at the top of the Contact page when the site has one (a
  // migrated D7 /contact or the roster page above); else it stays in the
  // block library. Never on the homepage or in a sidebar.
  if ($contact_html !== '') {
    $contact_block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
      'type' => 'text',
      'info' => 'Contact information',
      'reusable' => TRUE,
      'field_text' => ['value' => $contact_html, 'format' => 'basic_html'],
    ]);
    $contact_block->save();
    $contact_path = $alias_manager->getPathByAlias('/contact');
    $contact_node = preg_match('#^/node/(\d+)$#', $contact_path, $cm) ? $nodes->load($cm[1]) : NULL;
    $front_path = (string) \Drupal::config('system.site')->get('page.front');
    if ($contact_node && $contact_node->hasField('layout_builder__layout') && $front_path !== $contact_path) {
      $sections = $contact_node->get('layout_builder__layout')->getSections() ?: $default_sections;
      $contact_node->set('layout_builder__layout', HtmlToLayoutBuilder::placeContactBlock($sections, $contact_block->uuid(), \Drupal::service('uuid')->generate()));
      $contact_node->save();
      $out['notes'][] = HtmlToLayoutBuilder::contactBlockNote('/contact');
    }
    else {
      $out['notes'][] = HtmlToLayoutBuilder::contactBlockNote(NULL);
    }
  }
  // Courses ruling (Michael, night-calls board 2026-10-25): the D7 courses
  // that came over as pages (D7 nid => new nid), for the collection below.
  $course_new = [];
  if (in_array('course', TypeMap::pageTypes((array) \Drupal::state()->get('ys_migrate_spike.type_map', [])), TRUE)) {
    foreach ($d7->query("SELECT nid FROM {node} WHERE type = 'course' ORDER BY nid")->fetchCol() as $cnid) {
      if ($new = $lookup('migrate_map_spike_pages', $cnid)) {
        $course_new[(int) $cnid] = (int) $new;
      }
    }
  }
  // Dec 7 second pass (Michael, yalesite170: "remove + add more aggressive
  // rule"): a Home link in the main menu goes even when it has children;
  // its children move up to its place. (SpikeMenuLink already skips a
  // childless one.)
  $front_uris = ['internal:/', 'base:/', 'route:<front>', 'internal:/home'];
  if (preg_match('#^/node/(\d+)$#', (string) \Drupal::config('system.site')->get('page.front'), $fm)) {
    $front_uris[] = 'entity:node/' . $fm[1];
    $front_uris[] = 'internal:/node/' . $fm[1];
  }
  $menu_links = \Drupal::entityTypeManager()->getStorage('menu_link_content');
  foreach ($menu_links->loadByProperties(['menu_name' => 'main']) as $link) {
    if (!in_array((string) $link->get('link')->uri, $front_uris, TRUE)) {
      continue;
    }
    // Loop follow-ups board (Michael, 2026-12-22,
    // call-home-children-hidden-r2): when the live D7 header shows one
    // level, Home's sub-links were never on screen (CERSI's Life Course
    // Workshop, W1YU's License Class). They move up hidden: out of the menu,
    // and the page keeps its menu breadcrumb, like D7.
    $hide_children = isset($shown) && $shown === 1;
    $hidden_names = [];
    foreach ($menu_links->loadByProperties(['menu_name' => 'main', 'parent' => 'menu_link_content:' . $link->uuid()]) as $child) {
      $child->set('parent', (string) $link->get('parent')->value);
      if ($hide_children && $child->isEnabled()) {
        $child->set('enabled', FALSE);
        $hidden_names[] = $child->label();
      }
      $child->save();
    }
    $out['notes'][] = "Main menu \"{$link->label()}\" link to the homepage removed (the site title links home); its sub-links moved up a level."
      . ($hidden_names ? sprintf(' The live D7 header shows one level, so visitors never saw them: %s now hidden menu link(s) (%s), out of the menu with the breadcrumb kept (call-home-children-hidden).', count($hidden_names), implode(', ', $hidden_names)) : '');
    $link->delete();
  }
  // Media ruling (Michael, 2026-12-18, yalesites-org/d7-migration#44): each
  // video or podcast page is in the page Category "Video" or "Podcast", so a
  // Pages View of that Category lists them (a main-menu list page below).
  $media_terms = [];
  $media_count = [];
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.media_types', []) as $mtype => $mkind) {
    if (!in_array($mkind, ['video', 'podcast'], TRUE)) {
      continue;
    }
    $mname = $mkind === 'video' ? 'Video' : 'Podcast';
    if (!isset($media_terms[$mkind])) {
      $mterms = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      $found = $mterms->loadByProperties(['vid' => 'page_category', 'name' => $mname]);
      $mterm = $found ? reset($found) : $mterms->create(['vid' => 'page_category', 'name' => $mname]);
      $mterm->isNew() && $mterm->save();
      $media_terms[$mkind] = (int) $mterm->id();
    }
    foreach ($d7->query('SELECT nid FROM {node} WHERE type = :t AND status = 1 ORDER BY nid', [':t' => (string) $mtype])->fetchCol() as $mnid) {
      $mpage = ($pid = $lookup('migrate_map_spike_pages', $mnid)) ? $nodes->load($pid) : NULL;
      if (!$mpage || $mpage->bundle() !== 'page' || !$mpage->hasField('field_category')) {
        continue;
      }
      $have = array_map('intval', array_column($mpage->get('field_category')->getValue(), 'target_id'));
      if (!in_array($media_terms[$mkind], $have, TRUE)) {
        $mpage->set('field_category', array_map(static fn($t) => ['target_id' => $t], array_merge($have, [$media_terms[$mkind]])))->save();
      }
      $media_count[(string) $mtype] = ($media_count[(string) $mtype] ?? 0) + 1;
    }
  }
  foreach ($media_count as $mtype => $mn) {
    $mkind = \Drupal::state()->get('ys_migrate_spike.media_types', [])[$mtype];
    $out['set']["media:$mtype"] = ['value' => $mn, 'why' => sprintf('Media ruling: %d D7 %s item(s) are pages in the page Category "%s"', $mn, $mtype, $mkind === 'video' ? 'Video' : 'Podcast')];
  }
  $photos_placed = [];
  $course_links = [];
  $catalog_links = [];
  $catalog_link_views = [];
  // d7-hotlinks-never-ship (batch-3 calls board, 2026-11-02): a main menu
  // link written as an absolute URL to the D7 domain (Forscher's
  // https://forscherlab.yale.edu/publications) is a site path, so the Views
  // page step below can build its list page.
  $own_menu_host = preg_quote(preg_replace('/^www\./', '', strtolower((string) \Drupal::state()->get('ys_migrate_spike.host', ''))), '#');
  if ($own_menu_host !== '') {
    foreach (\Drupal::entityTypeManager()->getStorage('menu_link_content')->loadByProperties(['menu_name' => 'main']) as $link) {
      // Only a path D7 had something at (a node, an alias or a Views page);
      // the rest stay absolute for the D7 links step below, which disables
      // them (environmentalhumanities' /gallery/... Resources link).
      if (preg_match('#^https?://(?:www\.)?' . $own_menu_host . '(/[a-z0-9_\-/]+)/?$#i', (string) $link->get('link')->uri, $hm)
        && (preg_match('#^/node/\d+$#', $hm[1]) || $d7->query('SELECT 1 FROM {url_alias} WHERE alias = :a', [':a' => ltrim($hm[1], '/')])->fetchField()
          || $d7->query("SELECT 1 FROM {views_display} WHERE display_plugin = 'page' AND display_options LIKE :p", [':p' => '%s:4:"path";s:' . strlen(ltrim($hm[1], '/')) . ':"' . ltrim($hm[1], '/') . '"%'])->fetchField())) {
        $link->set('link', ['uri' => 'internal:' . $hm[1]] + ($link->get('link')->first()?->getValue() ?? []))->save();
      }
    }
  }
  // --- Side-menu list pages (loop 2026-12-21, mbb.yale.edu): the People
  // section's side menu linked eight D7 people lists (Emeritus, Staff,
  // Graduate Students...) no main menu link pointed at, so none came over.
  // A list a visitor could open from any menu D7 showed beside the content
  // comes over like a main menu one: its links go through the Views page
  // step below as hidden main menu links, and afterwards the ones that lead
  // somewhere hang under the main menu link of the same section (People),
  // in D7's order (HtmlToLayoutBuilder::sideMenuLinks()).
  $side_temp = [];
  $side_storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
  $side_main_source = (string) ($var('menu_main_links_source') ?: 'main-menu');
  $d7_alias_of = static function (string $path) use ($d7): string {
    return (string) ($d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => $path])->fetchField() ?: $path);
  };
  $side_main_children = array_map($d7_alias_of, $d7->query('SELECT link_path FROM {menu_links} WHERE menu_name = :m AND hidden = 0 AND depth >= 2', [':m' => $side_main_source])->fetchCol());
  $side_menus = [];
  foreach ($d7->query("SELECT module, delta, region FROM {block} WHERE theme = :t AND status = 1 AND module IN ('menu', 'menu_block') ORDER BY weight, bid", [':t' => (string) $var('theme_default')])->fetchAll() as $sb) {
    if (HtmlToLayoutBuilder::isHeaderRegion((string) $sb->region) || preg_match('/footer|bottom/i', (string) $sb->region)) {
      continue;
    }
    $sm = HtmlToLayoutBuilder::headerBlockMenu((string) $sb->module, (string) $sb->delta, $var);
    if ($sm !== NULL && !in_array($sm, ['main-menu', $side_main_source, 'user-menu', 'menu-social-buttons', 'secondary-menu'], TRUE)) {
      $side_menus[$sm] = TRUE;
    }
  }
  foreach (array_keys($side_menus) as $sm) {
    $rows = array_map(static fn($r) => ['title' => (string) $r->link_title, 'path' => $d7_alias_of((string) $r->link_path), 'depth' => (int) $r->depth, 'hidden' => (int) $r->hidden, 'weight' => (int) $r->weight],
      $d7->query('SELECT link_title, link_path, depth, hidden, weight FROM {menu_links} WHERE menu_name = :m', [':m' => $sm])->fetchAll());
    foreach (HtmlToLayoutBuilder::sideMenuLinks($rows, $side_main_children) as $i => $sl) {
      $uri = preg_match('#^node/(\d+)$#', $sl['path'], $snm) ? (($sn = $node_for($snm[1])) ? "entity:node/$sn" : NULL) : 'internal:/' . $sl['path'];
      if ($uri === NULL) {
        continue;
      }
      $temp = $side_storage->create(['menu_name' => 'main', 'title' => $sl['title'], 'link' => ['uri' => $uri], 'enabled' => FALSE, 'weight' => 900 + count($side_temp), 'expanded' => FALSE]);
      $temp->save();
      $side_temp[(int) $temp->id()] = ['menu' => $sm, 'path' => $sl['path'], 'title' => $sl['title']];
    }
  }
  // Loop board (Michael, 2026-12-21, call-unbuilt-form-menu "drop"): a main
  // menu link to a D7 webform the migration doesn't rebuild came over as a
  // label that goes nowhere. It is dropped from the menu (when it has no
  // children); the form is already listed for the owner (Webform not rebuilt).
  if ($db->schema()->tableExists('migrate_map_spike_menu')) {
    foreach ($db->query("SELECT sourceid1, destid1 FROM {migrate_map_spike_menu} WHERE destid1 IS NOT NULL")->fetchAllKeyed() as $mlid => $lid) {
      $flink = \Drupal::entityTypeManager()->getStorage('menu_link_content')->load($lid);
      if (!$flink || (string) $flink->get('link')->uri !== 'route:<nolink>'
        || \Drupal::entityTypeManager()->getStorage('menu_link_content')->loadByProperties(['parent' => 'menu_link_content:' . $flink->uuid()])) {
        continue;
      }
      $fpath = (string) $d7->query('SELECT link_path FROM {menu_links} WHERE mlid = :m', [':m' => $mlid])->fetchField();
      if (preg_match('#^node/(\d+)$#', $fpath, $fm) && $d7->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $fm[1]])->fetchField() === 'webform') {
        $out['notes'][] = "Menu link \"{$flink->label()}\" dropped (call-unbuilt-form-menu): it opened a D7 form the migration doesn't rebuild; the form is listed under Webform not rebuilt.";
        $flink->delete();
      }
    }
  }
  // Loop board (Michael, 2026-12-21, call-redirected-nodes "redirect, and
  // point menu items at the target"): a D7 page D7's Redirect module always
  // sent elsewhere (wgss /people to /people/faculty) was never seen. Its
  // page stays as an unpublished draft without its address, the address
  // redirects where D7 sent visitors, and menu links go there too (a Views
  // target then gets its list page in the step below).
  if ($d7->schema()->tableExists('redirect')) {
    $etm_r = \Drupal::entityTypeManager();
    foreach ($d7->query("SELECT source, redirect FROM {redirect} WHERE status = 1 ORDER BY rid")->fetchAll() as $rr) {
      $rsrc = trim((string) $rr->source, '/');
      $rdst = trim((string) preg_replace('/[?#].*$/', '', (string) $rr->redirect), '/');
      if ($rsrc === '' || $rdst === '' || ExternalRedirect::isExternal((string) $rr->redirect) || $rdst === $rsrc) {
        continue;
      }
      $rsys = preg_match('#^node/\d+$#', $rsrc) ? $rsrc : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $rsrc])->fetchField();
      if (!preg_match('#^node/(\d+)$#', $rsys, $rn) || !($stub_nid = $node_for($rn[1]))) {
        continue;
      }
      $stub = $etm_r->getStorage('node')->load($stub_nid);
      if (!$stub || $stub->bundle() !== 'page' || \Drupal::configFactory()->get('system.site')->get('page.front') === "/node/$stub_nid") {
        continue;
      }
      // Where D7 sent visitors: a migrated node, else the D7 path.
      $dsys = preg_match('#^node/\d+$#', $rdst) ? $rdst : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a ORDER BY pid DESC', [':a' => $rdst])->fetchField();
      $dnid = preg_match('#^node/(\d+)$#', $dsys, $dn) ? $node_for($dn[1]) : NULL;
      if ($dnid === $stub_nid) {
        continue;
      }
      $target_uri = $dnid ? "entity:node/$dnid" : "internal:/$rdst";
      $old_alias = $alias_manager->getAliasByPath("/node/$stub_nid");
      foreach ($etm_r->getStorage('path_alias')->loadByProperties(['path' => "/node/$stub_nid"]) as $pa) {
        $pa->delete();
      }
      $stub->setUnpublished()->save();
      $moved = 0;
      foreach ($etm_r->getStorage('menu_link_content')->loadByProperties(['link__uri' => "entity:node/$stub_nid"]) as $ml) {
        $ml->set('link', ['uri' => $target_uri] + ($ml->get('link')->first()?->getValue() ?? []))->save();
        $moved++;
      }
      if ($old_alias !== "/node/$stub_nid") {
        $src_path = ltrim($old_alias, '/');
        foreach ($etm_r->getStorage('redirect')->loadByProperties(['redirect_source__path' => $src_path]) as $dup) {
          $dup->delete();
        }
        $etm_r->getStorage('redirect')->create([
          'redirect_source' => ['path' => $src_path, 'query' => []],
          'redirect_redirect' => ['uri' => $dnid ? "internal:/node/$dnid" : "internal:/$rdst"],
          'status_code' => 301,
          'language' => 'und',
        ])->save();
      }
      $out['notes'][] = sprintf('D7 page "%s" (%s) was always redirected to /%s on D7: its page is an unpublished draft, its address redirects there, and %d menu link(s) point there (call-redirected-nodes).', $stub->label(), $old_alias, $rdst, $moved);
    }
  }
  // --- Header list pages (loop round 5, wgss.yale.edu): News and Calendar
  // were D7 Views pages linked only from the header (the utility navigation),
  // not the main menu, so no list page was made and both utility links led
  // to a page not found. A D7 Views page a header link opens goes through
  // the Views page step below as a hidden main menu link, removed after.
  $header_temp = [];
  $main_uris = [];
  foreach ($side_storage->loadByProperties(['menu_name' => 'main']) as $ml) {
    $main_uris[(string) $ml->get('link')->uri] = TRUE;
  }
  $header_main_source = (string) ($var('menu_main_links_source') ?: 'main-menu');
  foreach ($d7->query("SELECT module, delta, region FROM {block} WHERE theme = :t AND status = 1 AND visibility = 0 AND (pages = '' OR pages IS NULL)
    AND module IN ('menu', 'system', 'menu_block', 'superfish', 'nice_menus', 'block') ORDER BY weight, bid", [':t' => (string) $var('theme_default')])->fetchAll() as $hb) {
    if (!HtmlToLayoutBuilder::isHeaderRegion((string) $hb->region)) {
      continue;
    }
    $hpaths = [];
    if ($hb->module === 'block') {
      foreach (HtmlToLayoutBuilder::headerLinkRow((string) $d7->query('SELECT body FROM {block_custom} WHERE bid = :d', [':d' => $hb->delta])->fetchField()) ?? [] as $l) {
        $hpaths[] = [(string) $l['href'], (string) $l['title']];
      }
    }
    else {
      $hmenu = HtmlToLayoutBuilder::headerBlockMenu((string) $hb->module, (string) $hb->delta, $var);
      $hmenu = $hmenu === 'secondary-menu' ? (string) ($var('menu_secondary_links_source') ?: 'user-menu') : $hmenu;
      if ($hmenu === NULL || in_array($hmenu, ['main-menu', $header_main_source, 'user-menu', 'menu-social-buttons'], TRUE)) {
        continue;
      }
      foreach ($d7->query('SELECT link_path, link_title FROM {menu_links} WHERE menu_name = :m AND hidden = 0 AND depth = 1', [':m' => $hmenu])->fetchAll() as $l) {
        $hpaths[] = [(string) $l->link_path, (string) $l->link_title];
      }
    }
    foreach ($hpaths as [$hpath, $htitle]) {
      $hpath = trim((string) preg_replace('#^https?://(www\.)?' . preg_quote((string) $host, '#') . '#i', '', $hpath), '/');
      if (!HtmlToLayoutBuilder::headerViewsPathCandidate($hpath) || isset($main_uris["internal:/$hpath"]) || isset($header_temp[$hpath])
        // D7's router answers the path with a Views page (a "default tab"
        // display's parent path too: wgss /calendar).
        || !$d7->query("SELECT 1 FROM {menu_router} WHERE path = :p AND page_callback = 'views_page'", [':p' => $hpath])->fetchField()) {
        continue;
      }
      $htemp = $side_storage->create(['menu_name' => 'main', 'title' => trim(html_entity_decode($htitle)) ?: $hpath, 'link' => ['uri' => "internal:/$hpath"], 'enabled' => FALSE, 'weight' => 950 + count($header_temp), 'expanded' => FALSE]);
      $htemp->save();
      $header_temp[$hpath] = (int) $htemp->id();
    }
  }
  // Loop round 6 (psychology.yale.edu): a list's "More news" button pointed
  // at /news, a D7 Views page D7 linked only from that button (its menu link
  // was hidden), so it led to page not found. A button that opens a D7 Views
  // page gets the page the same way.
  if ($db->schema()->tableExists('block_content__field_button_link')) {
    foreach ($db->query("SELECT DISTINCT field_button_link_uri AS uri, field_button_link_title AS title FROM {block_content__field_button_link} WHERE field_button_link_uri LIKE 'internal:/%'")->fetchAll() as $bl) {
      $hpath = trim(substr((string) $bl->uri, strlen('internal:')), '/');
      if (!HtmlToLayoutBuilder::headerViewsPathCandidate($hpath) || isset($main_uris["internal:/$hpath"]) || isset($header_temp[$hpath])
        || !$d7->query("SELECT 1 FROM {menu_router} WHERE path = :p AND page_callback = 'views_page'", [':p' => $hpath])->fetchField()) {
        continue;
      }
      $label = (string) ($d7->query("SELECT link_title FROM {menu_links} WHERE link_path = :p ORDER BY hidden, mlid LIMIT 1", [':p' => $hpath])->fetchField() ?: trim((string) preg_replace('/^(more|all|see all|view all)\s+|\.{2,}$|…$/i', '', trim((string) $bl->title))));
      $htemp = $side_storage->create(['menu_name' => 'main', 'title' => html_entity_decode($label) ?: $hpath, 'link' => ['uri' => "internal:/$hpath"], 'enabled' => FALSE, 'weight' => 950 + count($header_temp), 'expanded' => FALSE]);
      $htemp->save();
      $header_temp[$hpath] = (int) $htemp->id();
    }
  }
  // Loop board (Michael, 2026-12-21, call-hidden-list-pages "build, left
  // out of the menu"): LGBTS's News and Calendar were D7 Views pages whose
  // main menu links were hidden. They get their list page the same way,
  // and stay out of the menu.
  foreach ($d7->query("SELECT DISTINCT l.link_path, l.link_title FROM {menu_links} l JOIN {menu_router} r ON r.path = l.link_path AND r.page_callback = 'views_page'
    WHERE l.menu_name = :m AND l.hidden = 1 ORDER BY l.link_path", [':m' => $header_main_source])->fetchAll() as $hl) {
    $hpath = trim((string) $hl->link_path, '/');
    if (!HtmlToLayoutBuilder::headerViewsPathCandidate($hpath) || isset($main_uris["internal:/$hpath"]) || isset($header_temp[$hpath])) {
      continue;
    }
    $htemp = $side_storage->create(['menu_name' => 'main', 'title' => trim(html_entity_decode((string) $hl->link_title)) ?: $hpath, 'link' => ['uri' => "internal:/$hpath"], 'enabled' => FALSE, 'weight' => 950 + count($header_temp), 'expanded' => FALSE]);
    $htemp->save();
    $header_temp[$hpath] = (int) $htemp->id();
    $out['notes'][] = "Hidden D7 menu link \"{$hl->link_title}\" opened the D7 Views page /$hpath: it gets a list page like a menu link would (see the Menu link note for /$hpath), left out of the menu (call-hidden-list-pages).";
  }
  foreach (\Drupal::entityTypeManager()->getStorage('menu_link_content')->loadByProperties(['menu_name' => 'main']) as $link) {
    $uri = (string) $link->get('link')->uri;
    if (!preg_match('#^(base|internal):/?([a-z0-9_\-/]+)$#i', $uri, $lm)) {
      continue;
    }
    $path = trim($lm[2], '/');
    if ($path === '' || $alias_manager->getPathByAlias("/$path") !== "/$path" || \Drupal::service('path.validator')->isValid($path)) {
      continue;
    }
    // Parity scan (2026-11-03, greenchemistry): D7 redirected the path to a
    // page or a person (/people/julie-zimmerman to user/41). The link goes
    // where D7 sent visitors; it is never read as a wildcard Views page.
    $redirected = ExternalRedirect::internalTargetFor($path);
    if ($redirected !== NULL) {
      [$rkind, $rid] = explode('/', $redirected);
      $rnid = $rkind === 'user' ? $lookup('migrate_map_spike_profiles', $rid) : $node_for($rid);
      if ($rnid) {
        $link->set('link', ['uri' => 'entity:node/' . $rnid] + ($link->get('link')->first()?->getValue() ?? []));
        $link->save();
        $out['notes'][] = "Menu link \"{$link->label()}\" points at /$path, which D7 redirected to $redirected: it links to that page's YaleSites node/$rnid.";
        continue;
      }
    }
    $row = $d7->query("SELECT v.name, v.base_table, d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid
      WHERE d.display_plugin = 'page' AND d.display_options LIKE :p", [':p' => '%s:4:"path";s:' . strlen($path) . ':"' . $path . '"%'])->fetchObject();
    if (!$row) {
      // A "default tab" display answers its parent path too (music's
      // /calendar is calendar/upcoming-event).
      foreach ($d7->query("SELECT v.name, v.base_table, d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid
        WHERE d.display_plugin = 'page' AND d.display_options LIKE :p", [':p' => '%"path";s:%:"' . $path . '/%'])->fetchAll() as $cand) {
        $o = @unserialize((string) $cand->display_options, ['allowed_classes' => FALSE]) ?: [];
        if (($o['menu']['type'] ?? '') === 'default tab' && dirname((string) ($o['path'] ?? '')) === $path) {
          $row = $cand;
          break;
        }
      }
    }
    // A wildcard display (music's people/% with a people-type argument)
    // answers any one-word child path, unless D7 redirected that path.
    if (!$row && str_contains($path, '/') && $redirected === NULL) {
      $row = $d7->query("SELECT v.name, v.base_table, d.id, d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid
        WHERE d.display_plugin = 'page' AND d.display_options LIKE :p", [':p' => '%s:' . (strlen(dirname($path)) + 2) . ':"' . dirname($path) . '/%"%'])->fetchObject() ?: NULL;
    }
    // Publications ruling (Michael, 2026-12-18): the Bibliography module's
    // own list page (its "biblio_base" path, "biblio" by default) is a
    // publications list.
    $pub_types = (array) \Drupal::state()->get('ys_migrate_spike.resource_types', []);
    $biblio_list = !$row && isset($pub_types['biblio']) && $path === trim((string) ($var('biblio_base') ?: 'biblio'), '/');
    if ($biblio_list) {
      $row = (object) ['name' => 'biblio', 'base_table' => 'node', 'id' => 'page', 'display_options' => ''];
    }
    // Call-galleries (loop-bucket board 2026-12-21): the Yale template's
    // /galleries view is defined in code; it listed the slideshow posts
    // newest first, so its page is Custom Cards of their pages.
    if (!$row && $path === 'galleries' && (((array) \Drupal::state()->get('ys_migrate_spike.listed_types', []))['slideshow'] ?? '') === 'gallery') {
      $row = (object) ['name' => 'galleries', 'base_table' => 'node', 'id' => 'page', 'display_options' => serialize(['filters' => ['type' => ['value' => ['slideshow' => 'slideshow']]], 'sorts' => ['created' => ['order' => 'DESC']]])];
    }
    // A view defined in code (a Yale D7 feature module, as instrumentation's
    // news) has no views_display row. When D7 had no node at the path and its
    // last word names a list kind, the path is that view's page (hub feedback
    // 2026-10-27: /news was a 404).
    if (!$row && !$d7->query("SELECT 1 FROM {url_alias} WHERE alias = :a", [':a' => $path])->fetchField()
      && D7Context::listBlockFor(basename($path))) {
      $row = (object) ['name' => basename($path), 'base_table' => 'node', 'id' => 'page', 'display_options' => ''];
      $out['notes'][] = "Menu link \"{$link->label()}\" points at /$path, a D7 view defined in code (no views_display row): treated as a " . basename($path) . " list.";
    }
    // Dec 7 second pass (Michael, yalesite170 /people/faculty "faculty page
    // is missing?"): the Yale template's people directory (/people,
    // /people/faculty) is a view defined in code. When D7's router has that
    // path (or people/%) and the site has people, it's a profiles list.
    if (!$row && preg_match('#^(people|directory|faculty|staff)(/[a-z0-9_-]+)?$#', $path)
      && $d7->schema()->tableExists('menu_router')
      && $d7->query('SELECT 1 FROM {menu_router} WHERE path IN (:p[])', [':p[]' => [$path, dirname($path) . '/%']])->fetchField()
      && !$d7->query('SELECT 1 FROM {url_alias} WHERE alias = :a', [':a' => $path])->fetchField()) {
      $row = (object) ['name' => 'people', 'base_table' => 'users', 'id' => 'page', 'display_options' => ''];
      $out['notes'][] = "Menu link \"{$link->label()}\" points at /$path, the D7 people directory (a view defined in code): it became a profiles list page.";
    }
    if (!$row) {
      // Dead-menu-links (Michael, loop-bucket board 2026-12-21, call-dead-
      // menu-links "drop"): a link D7 itself had nothing at (no node, alias,
      // view or router path: a page not found on D7 too) is dropped and
      // listed for the owner in the hand-off.
      $routed = $d7->schema()->tableExists('menu_router')
        && $d7->query('SELECT 1 FROM {menu_router} WHERE path IN (:p[])', [':p[]' => array_values(array_unique([$path, dirname($path) . '/%', $path . '/%']))])->fetchField();
      if (HtmlToLayoutBuilder::deadOnD7($path, FALSE, (bool) $routed)) {
        $out['notes'][] = "Menu link \"{$link->label()}\" dropped (call-dead-menu-links): /$path was already a page not found on D7. Owner to decide whether to rebuild it.";
        $out['dead_menu_links'][] = ['title' => $link->label(), 'path' => "/$path"];
        $link->delete();
        continue;
      }
      $out['notes'][] = "Menu link \"{$link->label()}\" points at /$path: no D7 node, alias or Views page there, so no page made.";
      continue;
    }
    // The page title is D7's: the menu link's words, else the view's title
    // (greenchemistry had a menu link with no text). Neither: skip, logged.
    $row_opts = @unserialize((string) $row->display_options, ['allowed_classes' => FALSE]) ?: [];
    $page_title = trim((string) $link->label()) !== '' ? trim((string) $link->label()) : trim(strip_tags((string) ($row_opts['title'] ?? '')));
    // Loop board (Michael, 2026-12-21, fix-video-thumbs and fix-empty-filters
    // notes): D7 shows the view's own title as the page heading ("Lecture
    // Recordings" under the Podcasts menu item, "Senior Essay Library" under
    // Essay Library), so it is the page title; the menu keeps its words.
    // Only real D7 view rows (the stand-ins built above have no options).
    $view_title = (string) $row->display_options !== '' ? HtmlToLayoutBuilder::plainViewTitle(D7Context::viewDisplayTitle("{$row->name}-{$row->id}")) : '';
    $category_name = $page_title;
    if ($view_title !== '') {
      $page_title = $view_title;
    }
    if ($page_title === '') {
      $out['notes'][] = "Menu link to the D7 Views page /$path has no text and the view no title: no page made.";
      continue;
    }
    $kind = $row->base_table === 'users' || preg_match('/people|faculty|staff|directory|profile/', (string) $row->name)
      ? 'profiles' : (D7Context::listBlockFor((string) $row->name . '-' . $row->id) ?? D7Context::listBlockFor((string) $row->name));
    // People records ruling (Michael, 2026-12-18): the list page of a
    // people-like type the recovery rule mapped is a View block of Profiles
    // with that type's Affiliation (not the retired Directory block).
    $type_filter = D7Context::affiliationFilter(D7Context::viewDisplayTypes("{$row->name}-{$row->id}"), (array) \Drupal::state()->get('ys_migrate_spike.people_affiliation', []),
      static fn(array $names) => array_values(\Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', $names, 'IN')->execute()));
    if ($type_filter !== '') {
      $kind = 'profiles';
    }
    // Michael's FAQ ruling (2026-10-23, hub feedback 2026-10-27: Title IX's
    // /faq was a 404): a D7 FAQ list becomes a page of Accordion items, one
    // per published FAQ node, and each FAQ's own URL redirects to it.
    // One FAQ page per site: a second menu link to a FAQ list opens it.
    if (!$kind && $faq_built && preg_match('/faq|question/i', $row->name . ' ' . $path)) {
      $link->set('link', ['uri' => 'entity:node/' . $faq_built] + ($link->get('link')->first()?->getValue() ?? []));
      $link->save();
      $out['notes'][] = "Menu link \"{$link->label()}\" pointed at another D7 FAQ list /$path: it now opens the site's one FAQ page (FAQ ruling).";
      continue;
    }
    if (!$kind && !$faq_built && $faq_types_all && preg_match('/faq|question/i', $row->name . ' ' . $path)) {
      $sorts = array_keys((array) ($row_opts['sorts'] ?? []));
      $order = in_array('title', $sorts, TRUE) ? 'n.title ASC' : (in_array('created', $sorts, TRUE) ? 'n.created DESC' : 'n.sticky DESC, n.nid ASC');
      $faq = $build_faq_page($page_title, $path, $order);
      if ($faq['page']) {
        $faq_built = (int) $faq['page']->id();
        $link->set('link', ['uri' => 'entity:node/' . $faq['page']->id()] + ($link->get('link')->first()?->getValue() ?? []));
        $link->save();
        $view_pages++;
        $out['notes'][] = "Menu link \"{$link->label()}\" pointed at the D7 FAQ list /$path: a YaleSites page there now holds an Accordion of {$faq['count']} FAQs ({$faq['moved']} old FAQ URLs redirect to it)." . $faq['note'];
        continue;
      }
    }
    // Catalog records ruling (2026-12-18): a link to a catalog type's D7
    // list goes to that type's collection page, made below.
    $catalog_types = (array) \Drupal::state()->get('ys_migrate_spike.catalog_types', []);
    $view_types = $catalog_types ? D7Context::viewDisplayTypes("{$row->name}-{$row->id}") : [];
    if (!$kind && count($view_types) === 1 && isset($catalog_types[$view_types[0]])) {
      $catalog_links[$view_types[0]][$path] = $link;
      $catalog_link_views[$view_types[0]][$path] = (string) $row->name;
      continue;
    }
    // Publications ruling (Michael, 2026-12-18): a list of only the types
    // the publications rule took is a Resource View with Year and Category
    // filters, as is the Bibliography module's list.
    // Michael (approvals board, 2026-12-19): the "publications" type that
    // migrated before the ruling gets the same list as the new types.
    $pub_view_types = D7Context::viewDisplayTypes("{$row->name}-{$row->id}");
    $pub_list = $biblio_list || D7Context::isPublicationsList($pub_view_types, array_keys($pub_types));
    if ($pub_list && in_array($kind, [NULL, 'resources'], TRUE)) {
      $kind = 'resources';
    }
    else {
      $pub_list = FALSE;
    }
    // Courses ruling: a link to D7's course list goes to the "Courses"
    // collection's landing page, made below.
    if (!$kind && $course_new && D7Context::viewDisplayTypes("{$row->name}-{$row->id}") === ['course']) {
      $course_links[$path] = $link;
      continue;
    }
    // Batch-3 calls board (Michael, 2026-11-02, menu-linked-views-pages): a
    // list of a type mapped in pre (listed_types) is built to match D7: an
    // Accordion of the items, a Post View of their category, or Custom Cards
    // of their pages. Only the items D7 listed: its type and term filters
    // (a term counts with the terms under it), in its order.
    $listed = (array) \Drupal::state()->get('ys_migrate_spike.listed_types', []);
    $lopts = $row_opts + (@unserialize((string) $d7->query("SELECT d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id = 'default'",
      [':v' => $row->name])->fetchField(), ['allowed_classes' => FALSE]) ?: []);
    $ltypes = array_values(array_intersect(array_keys((array) ($lopts['filters']['type']['value'] ?? [])), array_keys($listed)));
    if (!$kind && $ltypes) {
      $mode = HtmlToLayoutBuilder::viewListMode($lopts, $listed[$ltypes[0]]);
      $tids = array_map('intval', array_values((array) ($lopts['filters']['term_node_tid_depth']['value'] ?? $lopts['filters']['tid']['value'] ?? [])));
      for ($more = $tids; $more;) {
        $more = array_diff(array_map('intval', $d7->query('SELECT tid FROM {taxonomy_term_hierarchy} WHERE parent IN (:p[])', [':p[]' => $more])->fetchCol()), $tids);
        $tids = array_merge($tids, $more);
      }
      $sorts = array_keys((array) ($lopts['sorts'] ?? []));
      $order = in_array('title', $sorts, TRUE) ? 'n.title ASC' : (array_intersect(['created', 'field_date_value', 'changed'], $sorts) ? 'n.created DESC' : 'n.sticky DESC, n.nid ASC');
      $items = $d7->query('SELECT DISTINCT n.nid, n.title, n.created, n.sticky FROM {node} n' . ($tids ? ' JOIN {taxonomy_index} ti ON ti.nid = n.nid AND ti.tid IN (:t[])' : '')
        . " WHERE n.status = 1 AND n.type IN (:ty[]) ORDER BY $order", array_filter([':ty[]' => $ltypes, ':t[]' => $tids ?: NULL]))->fetchAll();
      $etm = \Drupal::entityTypeManager();
      $block = NULL;
      $plugin = '';
      $count = 0;
      $galleries = [];
      if ($mode === 'accordion') {
        $acc = [];
        foreach ($items as $it) {
          $answer = trim((string) $d7->query("SELECT body_value FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $it->nid])->fetchField());
          $text = $etm->getStorage('paragraph')->create(['type' => 'text', 'field_text' => ['value' => preg_match('/^\s*</', $answer) ? $answer : "<p>$answer</p>", 'format' => 'basic_html']]);
          $text->save();
          $item = $etm->getStorage('paragraph')->create([
            'type' => 'accordion_item',
            'field_heading' => ['value' => trim(strip_tags(html_entity_decode((string) $it->title))), 'format' => 'heading_html'],
            'field_content' => [['target_id' => $text->id(), 'target_revision_id' => $text->getRevisionId()]],
          ]);
          $item->save();
          $acc[] = ['target_id' => $item->id(), 'target_revision_id' => $item->getRevisionId()];
        }
        if ($acc) {
          $block = $etm->getStorage('block_content')->create(['type' => 'accordion', 'info' => $page_title, 'reusable' => FALSE, 'field_accordion_items' => $acc]);
          $plugin = 'inline_block:accordion';
          $count = count($acc);
        }
      }
      elseif ($mode === 'post') {
        // Demo board (Michael, Dec 8, Chubb's three Fellows pages): each D7
        // page listed the same type differently. Its own field filters
        // (current fellow or not), name order, year groups and item count
        // decide what this page shows.
        $shape = D7Context::viewListShape($lopts);
        $items = D7Context::applyViewFieldFilters($items, $shape['field_filters']);
        // Demo board round 3 (Michael, Dec 8, Chubb /past-fellows-date): a
        // list grouped by year or sorted by date is a list of items, so it is
        // a Post View (newest first, below). Only a name or title order,
        // which a post View can't sort by, stays a list of links.
        if ($shape['order_field'] !== '') {
          $lines = D7Context::staticListHtml($items, $shape, static function ($d7_nid) use ($lookup, $nodes) {
            $post = ($pid = $lookup('migrate_map_spike_posts', $d7_nid)) ? $nodes->load($pid) : NULL;
            return $post ? $post->toUrl()->toString() : NULL;
          });
          if ($lines['count']) {
            $block = $etm->getStorage('block_content')->create(['type' => 'text', 'info' => $page_title, 'reusable' => FALSE, 'field_text' => ['value' => $lines['html'], 'format' => 'basic_html']]);
            $plugin = 'inline_block:text';
            $count = $lines['count'];
            $out['notes'][] = sprintf('/%s: D7 listed %s %s; a Post View can only sort by date, so it is a list of links in that order (it does not update itself when posts are added).',
              $path, $count, $shape['group_field'] !== '' ? 'items grouped by ' . $shape['group_label'] : 'items A to Z');
          }
        }
      }
      if ($mode === 'post' && !$block) {
        $terms = $etm->getStorage('taxonomy_term');
        // The category keeps the menu's words (the page title may be the view's).
        $category_name = $category_name !== '' ? $category_name : $page_title;
        $found = $terms->loadByProperties(['vid' => 'post_category', 'name' => $category_name]);
        $term = $found ? reset($found) : $terms->create(['vid' => 'post_category', 'name' => mb_substr($category_name, 0, 255)]);
        $term->isNew() && $term->save();
        if (!empty($shape['limit'])) {
          $items = array_slice($items, 0, $shape['limit']);
        }
        foreach ($items as $it) {
          $post = ($pid = $lookup('migrate_map_spike_posts', $it->nid)) ? $nodes->load($pid) : NULL;
          if ($post && $post->bundle() === 'post') {
            $have = array_map('intval', array_column($post->get('field_category')->getValue(), 'target_id'));
            if (!in_array((int) $term->id(), $have, TRUE)) {
              $post->set('field_category', array_map(static fn($t) => ['target_id' => $t], array_merge($have, [(int) $term->id()])))->save();
            }
            $count++;
          }
        }
        if ($count) {
          $block = $etm->getStorage('block_content')->create([
            'type' => 'view',
            'info' => $page_title,
            'reusable' => FALSE,
            'field_view_params' => ['params' => HtmlToLayoutBuilder::postListPageParams((string) $term->id(), (int) ($shape['limit'] ?? 0), $count)],
          ]);
          $plugin = 'inline_block:view';
        }
      }
      elseif ($mode === 'media_view') {
        // Media ruling (Michael, 2026-12-18): a list of video or podcast
        // items is a Pages View of their Category.
        $mkind = (string) (((array) \Drupal::state()->get('ys_migrate_spike.media_types', []))[$ltypes[0]] ?? '');
        foreach ($items as $it) {
          $count += $lookup('migrate_map_spike_pages', $it->nid) ? 1 : 0;
        }
        if ($count && isset($media_terms[$mkind])) {
          $block = $etm->getStorage('block_content')->create([
            'type' => 'view',
            'info' => $page_title,
            'reusable' => FALSE,
            'field_view_params' => ['params' => HtmlToLayoutBuilder::mediaListParams((string) $media_terms[$mkind], $count)],
          ]);
          $plugin = 'inline_block:view';
          $media_label = $mkind === 'video' ? 'Video' : 'Podcast';
        }
      }
      elseif ($mode === 'photos') {
        // Media ruling (Michael, 2026-12-18): photo items are one Gallery
        // on the page that listed them, in D7's order; their own URLs
        // redirect there.
        $photo_fields = $d7->query("SELECT DISTINCT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
          WHERE i.entity_type = 'node' AND i.bundle IN (:ty[]) AND i.deleted = 0 AND c.deleted = 0 AND c.type IN ('image', 'imagefield_crop')", [':ty[]' => $ltypes])->fetchCol();
        $photos = [];
        foreach ($items as $it) {
          foreach (ExtraFields::galleryImages(array_map('strval', $photo_fields), (int) $it->nid) as $img) {
            $photos[] = $img + ['title' => trim(strip_tags(html_entity_decode((string) $it->title)))];
          }
        }
        $builder = HtmlToLayoutBuilder::create(\Drupal::getContainer(), ['file_dest_dir' => 'd7'], 'spike_html_to_layout_builder', []);
        if ($photos && ($gallery = $builder->galleryBlock('', $photos))) {
          $block = $gallery;
          $plugin = 'inline_block:gallery';
          $count = count($photos);
          foreach ($ltypes as $lt) {
            $photos_placed[$lt] = "/$path";
          }
        }
      }
      elseif ($mode === 'galleries') {
        // Eall-galleries-one-page (Michael, Nov 2 evening board): a Gallery
        // per item, newest first by its D7 date, under its title and date.
        $field_types = $d7->query("SELECT i.field_name, c.type, c.cardinality FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
          WHERE i.entity_type = 'node' AND i.bundle IN (:ty[]) AND i.deleted = 0 AND c.deleted = 0", [':ty[]' => $ltypes])->fetchAll();
        $image_fields = array_values(array_unique(array_map(static fn($f) => (string) $f->field_name, array_filter($field_types, static fn($f) => $f->type === 'image' && (int) $f->cardinality !== 1))));
        $date_field = '';
        foreach ($field_types as $f) {
          if (in_array($f->type, ['datetime', 'date', 'datestamp'], TRUE) && preg_match('/^field_[a-z0-9_]+$/', (string) $f->field_name) && $d7->schema()->tableExists("field_data_{$f->field_name}")) {
            $date_field = (string) $f->field_name;
            break;
          }
        }
        $dated_items = [];
        foreach ($items as $it) {
          $dated_items[] = [
            'nid' => (int) $it->nid,
            'title' => (string) $it->title,
            'created' => (int) $it->created,
            'date' => $date_field !== '' ? (string) $d7->query("SELECT {$date_field}_value FROM {field_data_{$date_field}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => $it->nid])->fetchField() : '',
          ];
        }
        $builder = HtmlToLayoutBuilder::create(\Drupal::getContainer(), ['file_dest_dir' => 'd7'], 'spike_html_to_layout_builder', []);
        foreach (HtmlToLayoutBuilder::galleryLandingOrder($dated_items) as $it) {
          $images = ExtraFields::galleryImages($image_fields, $it['nid']);
          if ($images && ($gallery = $builder->galleryBlock($it['heading'], $images))) {
            $galleries[] = ['inline_block:gallery', 'Gallery', $gallery];
          }
          else {
            $out['notes'][] = sprintf('/%s: "%s" had no images that came over, so it has no Gallery there (eall-galleries-one-page).', $path, trim((string) $it['title']));
          }
        }
        if ($galleries) {
          [$plugin, , $block] = $galleries[0];
          $count = count($galleries);
        }
      }
      elseif ($mode === 'gallery' && $items) {
        // Call-galleries (loop round 3, MB&B): the list takes D7's shape
        // (list-shape ruling): a Pages View of the page Category "Gallery",
        // a list where D7 stacked the galleries, cards where it showed a
        // grid. Each gallery page's first photo is its teaser image, as
        // D7's list showed it.
        $gterms = $etm->getStorage('taxonomy_term');
        $gfound = $gterms->loadByProperties(['vid' => 'page_category', 'name' => 'Gallery']);
        $gterm = $gfound ? reset($gfound) : $gterms->create(['vid' => 'page_category', 'name' => 'Gallery']);
        $gterm->isNew() && $gterm->save();
        foreach ($items as $it) {
          $gpage = ($pid = $lookup('migrate_map_spike_pages', $it->nid)) ? $nodes->load($pid) : NULL;
          if (!$gpage || !$gpage->hasField('field_category')) {
            continue;
          }
          $have = array_map('intval', array_column($gpage->get('field_category')->getValue(), 'target_id'));
          if (!in_array((int) $gterm->id(), $have, TRUE)) {
            $gpage->set('field_category', array_map(static fn($t) => ['target_id' => $t], array_merge($have, [(int) $gterm->id()])));
          }
          if ($gpage->hasField('field_teaser_media') && $gpage->get('field_teaser_media')->isEmpty()) {
            foreach ($gpage->get('layout_builder__layout')->getSections() as $gsection) {
              foreach ($gsection->getComponents() as $gcomp) {
                $gconf = $gcomp->get('configuration');
                $gblock = ($gconf['id'] ?? '') === 'inline_block:gallery' ? $etm->getStorage('block_content')->loadRevision($gconf['block_revision_id']) : NULL;
                $gitem = $gblock && !$gblock->get('field_gallery_items')->isEmpty() ? $gblock->get('field_gallery_items')->first()->entity : NULL;
                if ($gitem && !$gitem->get('field_media')->isEmpty()) {
                  $gpage->set('field_teaser_media', $gitem->get('field_media')->target_id);
                  break 2;
                }
              }
            }
          }
          $gpage->save();
          $count++;
        }
        $gshape = (string) ($probe['viewsLayout']["{$row->name}-{$row->id}"]['layout'] ?? 'stack');
        if ($count) {
          $block = $etm->getStorage('block_content')->create([
            'type' => 'view',
            'info' => $page_title,
            'reusable' => FALSE,
            'field_view_params' => ['params' => HtmlToLayoutBuilder::viewParams('pages', (string) $gterm->id(), $gshape === 'grid' ? 'card' : 'list_item')],
          ]);
          $plugin = 'inline_block:view';
          $gallery_shape = $gshape === 'grid' ? 'cards' : 'a list';
        }
      }
      elseif ($mode === 'page' && in_array($ltypes[0], array_column((array) \Drupal::state()->get('ys_migrate_spike.term_lists', []), 'type'), TRUE)) {
        // Only when the homepage list of the same type already became a
        // Pages View ("both places"). A menu page alone (Nursing's Past
        // Issues) keeps the Nov 2 Custom Cards ruling until Michael rules.
        // Loop board call-highlights-list (Michael, 2026-12-22, "Pages View
        // in List mode with photos, both places"): a menu-linked list of one
        // type whose items are their own pages is a Pages View of a tag named
        // for the type (Meg Urry's Research & Science Highlights), so it
        // updates when an editor adds one. It replaces the Nov 2 Custom Cards.
        $type_name = trim((string) $d7->query('SELECT name FROM {node_type} WHERE type = :t', [':t' => $ltypes[0]])->fetchField()) ?: $page_title;
        $terms = $etm->getStorage('taxonomy_term');
        $found = $terms->loadByProperties(['vid' => 'tags', 'name' => mb_substr($type_name, 0, 255)]);
        $tag = $found ? reset($found) : $terms->create(['vid' => 'tags', 'name' => mb_substr($type_name, 0, 255)]);
        $tag->isNew() && $tag->save();
        foreach ($items as $it) {
          $item_page = ($pid = $lookup('migrate_map_spike_pages', $it->nid)) ? $nodes->load($pid) : NULL;
          if (!$item_page || !$item_page->hasField('field_tags')) {
            continue;
          }
          $count++;
        }
        // The post phase's term lists tag each page and give it its D7 photo.
        $pending = (array) \Drupal::state()->get('ys_migrate_spike.term_lists', []);
        $pending['tags:' . $tag->id()] = ['type' => $ltypes[0], 'nids' => array_map(static fn($it) => (int) $it->nid, $items), 'field' => 'field_tags', 'tid' => (int) $tag->id()];
        \Drupal::state()->set('ys_migrate_spike.term_lists', $pending);
        if ($count) {
          $live = (array) ($probe['viewsLayout']["{$row->name}-{$row->id}"] ?? []);
          $pp = json_decode(HtmlToLayoutBuilder::viewParams('pages', (string) $tag->id(), ($live['layout'] ?? '') === 'grid' ? 'card' : 'list_item'), TRUE) ?: [];
          if (!isset($live['image']) || !empty($live['image'])) {
            $pp['field_options'] = ['show_thumbnail' => 'show_thumbnail'] + (array) ($pp['field_options'] ?? []);
          }
          $block = $etm->getStorage('block_content')->create(['type' => 'view', 'info' => $page_title, 'reusable' => FALSE, 'field_view_params' => ['params' => json_encode($pp)]]);
          $plugin = 'inline_block:view';
          $page_view_tag = $tag->label();
        }
      }
      elseif (!in_array($mode, ['accordion', 'post', 'media_view', 'photos'], TRUE)) {
        $cards = [];
        $with_text = 0;
        foreach ($items as $it) {
          $item_page = ($pid = $lookup('migrate_map_spike_pages', $it->nid)) ? $nodes->load($pid) : NULL;
          if (!$item_page) {
            continue;
          }
          // Parity scan (2026-11-03): the text D7's list showed under each
          // title (the body field) is the card's text.
          $d7_body = $d7->query("SELECT body_value, body_summary FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => $it->nid])->fetchObject();
          $card_text = $d7_body ? HtmlToLayoutBuilder::viewItemText($lopts, (string) $d7_body->body_value, (string) $d7_body->body_summary) : '';
          $with_text += $card_text !== '' ? 1 : 0;
          $card = $etm->getStorage('paragraph')->create([
            'type' => 'custom_card',
            'field_heading' => ['value' => HtmlToLayoutBuilder::plainHeading($item_page->label()), 'format' => 'heading_html'],
            'field_link' => ['uri' => 'entity:node/' . $item_page->id(), 'title' => $item_page->label()],
          ] + ($card_text !== '' ? ['field_text' => ['value' => $card_text, 'format' => 'heading_html']] : []) + ($item_page->hasField('field_teaser_media') && !$item_page->get('field_teaser_media')->isEmpty() ? ['field_image' => ['target_id' => $item_page->get('field_teaser_media')->target_id]] : []));
          $card->save();
          $cards[] = ['target_id' => $card->id(), 'target_revision_id' => $card->getRevisionId()];
        }
        if ($cards) {
          $block = $etm->getStorage('block_content')->create(['type' => 'custom_cards', 'info' => $page_title, 'reusable' => FALSE, 'field_cards' => $cards]);
          $plugin = 'inline_block:custom_cards';
          $count = count($cards);
        }
      }
      if (!$block) {
        $out['notes'][] = "Menu link \"{$link->label()}\" points at the D7 Views page /$path ({$row->name}): none of its " . count($items) . " item(s) came over, so no page was made (menu-linked-views-pages).";
        continue;
      }
      $block->save();
      // Card-landing-banner-intro (2026-11-02, greenchemistry /education/
      // high-school): what D7 showed above the list comes too. The header
      // image block on that path is the page's Image Banner; the view's
      // header text is a Text block above the list.
      $list_components = [];
      $intro = HtmlToLayoutBuilder::viewHeaderHtml((array) ($lopts['header'] ?? []));
      if ($intro !== '') {
        $intro_block = $etm->getStorage('block_content')->create(['type' => 'text', 'info' => 'Text', 'reusable' => FALSE, 'field_text' => ['value' => $intro, 'format' => 'basic_html']]);
        $intro_block->save();
        $list_components[] = ['inline_block:text', 'Text', $intro_block];
      }
      if ($galleries) {
        array_push($list_components, ...$galleries);
      }
      else {
        $list_components[] = [$plugin, $page_title, $block];
      }
      $banner = HtmlToLayoutBuilder::create(\Drupal::getContainer(), ['file_dest_dir' => 'd7'], 'spike_html_to_layout_builder', [])->pathBanner($path);
      $list_sections = [];
      foreach ($default_sections as $section) {
        if ($banner && $section->getLayoutId() === 'ys_layout_banner') {
          $section = clone $section;
          $section->appendComponent(new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
            'id' => 'inline_block:' . $banner->bundle(),
            'label' => $banner->label(),
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $banner->getRevisionId(),
            'context_mapping' => [],
          ]));
        }
        $list_sections[] = $section;
      }
      $list_page = $nodes->create(['type' => 'page', 'title' => $page_title, 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
      $list_page->set('layout_builder__layout', array_merge($list_sections, [
        new Section('layout_onecol', ['label' => 'Content Section'], array_map(static fn($c) => new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
          'id' => $c[0],
          'label' => $c[1],
          'provider' => 'layout_builder',
          'label_display' => FALSE,
          'view_mode' => 'full',
          'block_revision_id' => $c[2]->getRevisionId(),
          'context_mapping' => [],
        ]), $list_components), ['layout_builder_lock' => ['lock' => []]]),
      ]));
      if ($list_page->hasField('field_collection_nav_position')) {
        $list_page->set('field_collection_nav_position', 'in_content');
      }
      $list_page->set('path', ['alias' => "/$path", 'pathauto' => 0]);
      $list_page->save();
      $link->set('link', ['uri' => 'entity:node/' . $list_page->id()] + ($link->get('link')->first()?->getValue() ?? []));
      $link->save();
      // An accordion or gallery item's own D7 URL goes to the page that
      // holds it.
      $moved = 0;
      if (in_array($mode, ['accordion', 'galleries', 'photos'], TRUE)) {
        $redirects = $etm->getStorage('redirect');
        foreach ($items as $it) {
          // An accordion of items that also came over as pages (a views
          // accordion of a page type, viewListMode()) leaves their URLs.
          if ($mode === 'accordion' && $lookup('migrate_map_spike_pages', $it->nid)) {
            continue;
          }
          foreach ($d7->query('SELECT alias FROM {url_alias} WHERE source = :s', [':s' => "node/{$it->nid}"])->fetchCol() as $alias) {
            if (!$redirects->loadByProperties(['redirect_source__path' => $alias])) {
              $redirects->create(['redirect_source' => ['path' => $alias], 'redirect_redirect' => ['uri' => 'entity:node/' . $list_page->id()], 'status_code' => 301])->save();
              $moved++;
            }
          }
        }
      }
      $view_pages++;
      $out['notes'][] = sprintf('Menu link "%s" pointed at the D7 Views page /%s (%s): a YaleSites page there now holds %s (menu-linked-views-pages ruling).', $link->label(), $path, $row->name,
        ['accordion' => "an Accordion of $count item(s), and $moved old item URL(s) redirect to it", 'post' => $plugin === 'inline_block:text' ? "a list of links to its $count post(s), in D7's order" : "a Post View of the \"$page_title\" category ($count post(s))", 'galleries' => "$count Gallery block(s), newest first, and $moved old item URL(s) redirect to it", 'media_view' => sprintf('a Pages View of the "%s" page Category (%d page(s)), media ruling', $media_label ?? '', $count), 'photos' => "a Gallery of $count photo(s), and $moved old item URL(s) redirect to it (media ruling)", 'gallery' => sprintf('a Pages View of the "Gallery" page Category as %s (%d gallery page(s), A to Z; each one\'s first photo is its teaser image), call-galleries', $gallery_shape ?? 'a list', $count), 'page' => isset($page_view_tag) ? sprintf('a Pages View of the tag "%s" (%d page(s)), call-highlights-list', $page_view_tag, $count) : "Custom Cards of $count page(s)" . (!empty($with_text) ? ", $with_text with the text D7 showed under the title (a long text is trimmed to its first paragraph; the full text is on each page)" : '')][$mode] ?? "Custom Cards of $count page(s)");
      unset($page_view_tag);
      if ($banner || $intro !== '') {
        $out['notes'][] = sprintf('/%s: what D7 showed above the list came too: %s (card-landing-banner-intro).', $path, implode(' and ', array_filter([$banner ? 'its header image as the Image Banner' : '', $intro !== '' ? 'the view\'s header text as a Text block above the list' : ''])));
      }
      continue;
    }
    if (!$kind) {
      $out['notes'][] = "Menu link \"{$link->label()}\" points at the D7 Views page /$path ({$row->name}), which has no YaleSites list kind: left as is.";
      continue;
    }
    // A people page filtered by its last path word ("faculty") uses the
    // affiliation term of that name, when there is one.
    $filter = $type_filter;
    $word_filter = static function (string $word): string {
      $slug = static fn(string $x): string => rtrim(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($x)), '-'), 's');
      $match = '';
      foreach (\Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadByProperties(['vid' => 'affiliation']) as $t) {
        if ($slug($t->label()) === $slug($word)) {
          $match = (string) $t->id();
        }
      }
      return $match;
    };
    $opts = @unserialize((string) $row->display_options, ['allowed_classes' => FALSE]) ?: [];
    // Parity scan (2026-11-03, greenchemistry): a wildcard display
    // (people/% with a people-type argument) lists the type its path word
    // names (/people/senior-staff is "Senior Staff"); its filter only says
    // which types it can list. The path word comes first.
    if ($filter === '' && $kind === 'profiles' && str_contains($path, '/')
      && preg_match('/people_type|affiliation|position|role/', (string) D7Context::pathArgumentField($opts, $lopts ?? []))) {
      $filter = $word_filter(basename($path));
    }
    // Loop board (Michael, 2026-12-21, call-title-filter-lists "one
    // Affiliation per filtered list"): a people list that also filters on a
    // text field (job title contains "Lecturer") lists only some people of a
    // type. Those people get an Affiliation named after the page, and the
    // page lists that Affiliation.
    if ($filter === '' && $kind === 'profiles' && $row->base_table === 'users'
      && array_filter((array) ($opts['filters'] ?? []), static fn($f) => is_array($f) && in_array($f['operator'] ?? '', ['contains', 'starts'], TRUE) && empty($f['exposed']))) {
      $uids = D7Context::userViewMatches($opts);
      if ($uids) {
        $terms_s = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
        $found = $terms_s->loadByProperties(['vid' => 'affiliation', 'name' => $page_title]);
        $aff = $found ? reset($found) : $terms_s->create(['vid' => 'affiliation', 'name' => mb_substr($page_title, 0, 255)]);
        $aff->isNew() && $aff->save();
        $tagged_p = 0;
        foreach ($uids as $uid) {
          $pnid = $lookup('migrate_map_spike_profiles', $uid);
          $profile = $pnid ? \Drupal::entityTypeManager()->getStorage('node')->load($pnid) : NULL;
          if ($profile && $profile->hasField('field_affiliation')) {
            $have = array_map('intval', array_column($profile->get('field_affiliation')->getValue(), 'target_id'));
            if (!in_array((int) $aff->id(), $have, TRUE)) {
              $profile->get('field_affiliation')->appendItem(['target_id' => (int) $aff->id()]);
              $profile->save();
            }
            $tagged_p++;
          }
        }
        if ($tagged_p) {
          $filter = (string) $aff->id();
          $out['notes'][] = "People page /$path: D7 listed people by job title, which a YaleSites list can't filter on; its $tagged_p people got the Affiliation \"{$aff->label()}\" and the page lists it (call-title-filter-lists).";
        }
      }
    }
    // English: the D7 view filters by people types ("Adjunct Professors and
    // Senior Lecturers", "Full & Part time Lecturers"); the affiliation terms
    // with those names are the filter.
    if ($filter === '' && $kind === 'profiles') {
      $wanted = [];
      foreach ((array) ($opts['filters'] ?? []) as $f) {
        if (preg_match('/people_type|affiliation|position|role/', (string) ($f['field'] ?? '')) && is_array($f['value'] ?? NULL)) {
          $wanted = array_merge($wanted, array_map('strval', array_keys($f['value'])));
        }
      }
      if ($wanted) {
        $tids = \Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', $wanted, 'IN')->execute();
        $filter = implode(',', $tids);
      }
    }
    if ($filter === '' && $kind === 'profiles' && str_contains($path, '/')) {
      $filter = $word_filter(basename($path));
    }
    // Batch-3 hub feedback (2026-11-01, Environmental Humanities): a D7 news
    // page filtered on a field ("Type" is "Public Humanities Grant") listed
    // only those news. The posts with those values get post categories of
    // the same names (as the term-menu-links ruling does for topics) and
    // the View lists only those categories.
    $category_note = '';
    if ($filter === '' && $kind === 'post_list' && $row->display_options !== '') {
      $default_opts = @unserialize((string) $d7->query("SELECT d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id = 'default'",
        [':v' => $row->name])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
      $field_filters = D7Context::viewFieldFilters($default_opts, $row_opts);
      // Several fields are all required ('&'), which the View can only say
      // when each has one value; otherwise the first field alone.
      if (count($field_filters) > 1 && array_filter($field_filters, static fn($ff) => count($ff['values']) > 1)) {
        $field_filters = array_slice($field_filters, 0, 1);
      }
      $groups = [];
      $names = [];
      $tagged = 0;
      $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      foreach ($field_filters as $ff) {
        $table = "field_data_{$ff['field']}";
        $col = "{$ff['field']}_{$ff['column']}";
        if (!$d7->schema()->tableExists($table) || !$d7->schema()->fieldExists($table, $col)) {
          continue;
        }
        $group = [];
        foreach ($ff['values'] as $value) {
          $name = $ff['column'] === 'tid'
            ? (string) ($d7->query('SELECT name FROM {taxonomy_term_data} WHERE tid = :t', [':t' => (int) $value])->fetchField() ?: '')
            : $value;
          $name = mb_substr(trim(strip_tags(html_entity_decode($name))), 0, 255);
          if ($name === '') {
            continue;
          }
          $found = $terms->loadByProperties(['vid' => 'post_category', 'name' => $name]);
          $term = $found ? reset($found) : $terms->create(['vid' => 'post_category', 'name' => $name]);
          $term->isNew() && $term->save();
          $tid = (int) $term->id();
          foreach ($d7->query("SELECT DISTINCT entity_id FROM {{$table}} WHERE entity_type = 'node' AND deleted = 0 AND $col = :v", [':v' => $value])->fetchCol() as $d7_nid) {
            $post = ($pid = $lookup('migrate_map_spike_posts', $d7_nid)) ? $nodes->load($pid) : NULL;
            if (!$post || $post->bundle() !== 'post') {
              continue;
            }
            $have = array_map('intval', array_column($post->get('field_category')->getValue(), 'target_id'));
            if (!in_array($tid, $have, TRUE)) {
              $post->set('field_category', array_map(static fn($t) => ['target_id' => $t], array_merge($have, [$tid])));
              $post->save();
              $tagged++;
            }
          }
          $group[] = $tid;
          $names[] = $name;
        }
        if ($group) {
          $groups[] = $group;
        }
      }
      if ($groups) {
        $filter = count($groups) > 1 ? implode('&', array_merge(...$groups)) : implode(',', $groups[0]);
        $category_note = ', post categories ' . implode(', ', array_map(static fn($n) => "\"$n\"", $names)) . " as on D7 ($tagged post(s) tagged)";
      }
    }
    // Demo board (Michael, Dec 8, Chubb): a news page of a site whose other
    // post types (fellows) also became posts lists only its own type.
    if ($filter === '' && $kind === 'post_list' && ($type_tid = D7Context::postTypeCategory("{$row->name}-{$row->id}"))) {
      $filter = (string) $type_tid;
      $category_note = ', only its own post type';
    }
    $params = HtmlToLayoutBuilder::viewParams($kind, $filter, '', $kind === 'event_list' ? D7Context::eventPeriod("{$row->name}-{$row->id}") : '');
    // Night-calls board (2026-10-25): a listing whose D7 menu item had topic
    // links under it gets the Category filter in their place.
    $with_topics = $kind === 'post_list' && isset($topic_parents['menu_link_content:' . $link->uuid()]);
    if ($with_topics) {
      $decoded = json_decode($params, TRUE);
      $decoded['exposed_filter_options'] = ['show_category_filter' => 'show_category_filter'];
      $params = json_encode($decoded);
    }
    // Batch-2 calls board (Michael, 2026-10-29): a D7 calendar landing page
    // (an events Views page) is an upcoming-events View with a short, paged
    // "Past events" View under it, whatever period D7's own list showed.
    $calendar = $kind === 'event_list';
    $views = $calendar ? array_combine(['', 'Past events'], HtmlToLayoutBuilder::calendarViewParams(5)) : ['' => $params];
    // Parity scan (2026-11-03, Green Chemistry /publications): a D7
    // publications list is a Resource View of the migrated resources
    // (citation-list-pages, publications-biblio), condensed, newest first,
    // paged like D7. The View block's params are for posts, events and
    // profiles only: a resources list showed the site's news.
    $resources = $kind === 'resources';
    if ($resources) {
      $per_page = 0;
      try {
        $per_page = D7Context::viewItemsPerPage("{$row->name}-{$row->id}");
      }
      catch (\Exception) {
      }
      // Parity scan (2026-11-03, WGSS /publications): D7's 39 book covers
      // with author and year are a Portrait Grid of the same (proposed).
      [$res_mode, $res_fields] = D7Context::resourceListShows($lopts);
      $views = ['' => HtmlToLayoutBuilder::resourceViewParams('', $per_page, 'field_publish_date:DESC', in_array($lopts['pager']['type'] ?? '', ['full', 'mini'], TRUE), $res_mode, $res_fields)];
      if ($pub_list) {
        $views[''] = HtmlToLayoutBuilder::withYearAndCategory($views['']);
        [$views[''], $scope_note] = $resource_scope($views[''], $pub_view_types);
        if ($scope_note !== '') {
          $out['notes'][] = "List page /$path (publications list): $scope_note (loop round 11).";
        }
      }
    }
    // --- Rule gaps (Michael, 2026-12-03, list-search): a D7 keyword search
    // or taxonomy filter visitors could use turns on the list's search box or
    // Category filter (the Category filter reads field_category, which the
    // terms rule fills). Anything YaleSites lists can't offer is noted.
    $exposed = HtmlToLayoutBuilder::listSearchOptions((array) ($lopts ?? $opts ?? []));
    if ($exposed['options'] && isset($views[''])) {
      $pp = json_decode((string) $views[''], TRUE) ?: [];
      $pp['exposed_filter_options'] = array_merge((array) ($pp['exposed_filter_options'] ?? []), $exposed['options']);
      if ($exposed['category_label'] !== NULL && isset($exposed['options']['show_category_filter'])) {
        $pp['category_filter_label'] = $exposed['category_label'];
      }
      $views[''] = json_encode($pp);
    }
    if ($exposed['unmatched']) {
      $out['notes'][] = "List page /$path: visitors could also filter or sort the old list by " . implode(', ', $exposed['unmatched']) . "; YaleSites lists can't, so those were left off (list-search).";
    }
    // Demo board round 3 (Michael, Dec 8, findings 6 and 10): the View shows
    // the list the way D7 did: display, images, pager, D7's exposed filters
    // (plus the search box, Michael's ruling) and sort. Calendar landing
    // pages and resource lists keep their own rulings.
    if (!$calendar && !$resources && isset($views[''])) {
      try {
        $shape = D7Context::viewDisplayShape("{$row->name}-{$row->id}");
        $decoded = HtmlToLayoutBuilder::applyD7Shape(json_decode((string) $views[''], TRUE) ?: [], $shape);
        // A filter visitors could set on a people field (Environmental
        // Humanities' "Search by Category", departments): its values become
        // affiliation terms under a parent named after the filter, the
        // profiles carry them, and the View's Category filter lists them.
        if ($kind === 'profiles' && !empty($decoded['exposed_filter_options']['show_category_filter'])) {
          foreach ($shape['exposed'] as $e) {
            if ($e['search'] || !preg_match('/^field_[a-z0-9_]+$/', $e['field']) || !$d7->schema()->tableExists("field_data_{$e['field']}")) {
              continue;
            }
            $col = $d7->schema()->fieldExists("field_data_{$e['field']}", "{$e['field']}_tid") ? "{$e['field']}_tid" : "{$e['field']}_value";
            $label = trim((string) ($decoded['category_filter_label'] ?? '')) ?: 'Category';
            $terms_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
            $found = $terms_storage->loadByProperties(['vid' => 'affiliation', 'name' => $label]);
            $parent = $found ? reset($found) : $terms_storage->create(['vid' => 'affiliation', 'name' => $label]);
            $parent->isNew() && $parent->save();
            $tagged = 0;
            foreach ($d7->query("SELECT entity_type, entity_id, $col AS v FROM {field_data_{$e['field']}} WHERE deleted = 0 AND entity_type IN ('user', 'node')")->fetchAll() as $fv) {
              $name = str_ends_with($col, '_tid') ? (string) $d7->query('SELECT name FROM {taxonomy_term_data} WHERE tid = :t', [':t' => (int) $fv->v])->fetchField()
                : (string) PersonNode::groupName($e['field'], $fv->v);
              $name = mb_substr(trim($name), 0, 255);
              $pid = $fv->entity_type === 'user' ? $lookup('migrate_map_spike_profiles', $fv->entity_id) : $lookup('migrate_map_spike_person_nodes', $fv->entity_id);
              $profile = $pid ? $nodes->load($pid) : NULL;
              if ($name === '' || !$profile || $profile->bundle() !== 'profile') {
                continue;
              }
              $child = $terms_storage->loadByProperties(['vid' => 'affiliation', 'name' => $name, 'parent' => $parent->id()]);
              $child = $child ? reset($child) : $terms_storage->create(['vid' => 'affiliation', 'name' => $name, 'parent' => $parent->id()]);
              $child->isNew() && $child->save();
              $have = array_map('intval', array_column($profile->get('field_affiliation')->getValue(), 'target_id'));
              if (!in_array((int) $child->id(), $have, TRUE)) {
                $profile->get('field_affiliation')->appendItem(['target_id' => (int) $child->id()]);
                $profile->save();
                $tagged++;
              }
            }
            $decoded['category_included_terms'] = (int) $parent->id();
            $decoded['category_filter_label'] = $label;
            $decoded['used_terms_only'] = TRUE;
            $out['notes'][] = "/$path: D7's exposed \"{$e['label']}\" filter is the View's $label filter ($tagged profile tag(s) under \"$label\"), with the search box.";
            break;
          }
        }
        $views[''] = json_encode($decoded);
      }
      catch (\Exception $ex) {
        $out['notes'][] = "/$path: couldn't read the D7 view's display settings: " . $ex->getMessage();
      }
    }
    // Demo board (Michael, Dec 8, Archaeological Studies /people): a people
    // page D7 built as one view block per department (in the content region
    // on this path) is one profile View per department, under its heading,
    // filtered by that department's affiliation term (the View block's own
    // "include terms" filter), as a list with photos, emeritus last. The
    // page's own list stays first only when it lists anyone.
    $people_groups = [];
    if ($kind === 'profiles') {
      foreach (D7Context::peopleGroupBlocks((string) $row->name, $path) as $g) {
        $tids = \Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', $g['types'], 'IN')->execute();
        $listed = $tids ? (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'profile')->condition('status', 1)->condition('field_affiliation', array_values($tids), 'IN')->count()->execute() : 0;
        if ($listed) {
          $gp = json_decode(HtmlToLayoutBuilder::viewParams('profiles', implode(',', $tids), 'list_item'), TRUE);
          $gp['field_options'] = ['show_thumbnail' => 'show_thumbnail'];
          $people_groups[$g['heading']] = json_encode($gp);
        }
      }
    }
    if (count($people_groups) >= 2) {
      $own_listed = 0;
      if ($filter !== '') {
        $own_listed = (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'profile')->condition('status', 1)->condition('field_affiliation', array_map('intval', preg_split('/[,&]/', $filter)), 'IN')->count()->execute();
      }
      $views = ($own_listed ? ['' => $views[''] ?? $params] : []) + $people_groups;
      $out['notes'][] = sprintf('People page /%s: D7 showed %d department blocks; each is a profile View under its heading (%s), filtered by its affiliation term, as a list with photos, emeritus last.', $path, count($people_groups), implode(', ', array_keys($people_groups)));
    }
    // Loop 2026-12-21 (Michael, Post Lab /people; mbb /people/faculty): a
    // D7 people list grouped under headings by a field (Principal
    // Investigator, Graduate Students; Primary Faculty, Secondary Faculty)
    // is one profile View per group, under its heading, in D7's order, each
    // shaped like the D7 list (HtmlToLayoutBuilder::viewGroups()).
    elseif ($kind === 'profiles') {
      $grouped = [];
      $gnames = HtmlToLayoutBuilder::viewGroups((array) ($lopts ?? []));
      // D7 sorted by hand (Draggable Views): groups come in the order their
      // first member does (Post Lab: Principal Investigator first).
      $gfield = (string) ($lopts['style_options']['grouping'][0]['field'] ?? '');
      $by_hand = (bool) array_filter((array) ($lopts['sorts'] ?? []), static fn($sf) => is_array($sf) && ($sf['table'] ?? '') === 'draggableviews_structure');
      if ($gnames && $by_hand && preg_match('/^field_[a-z0-9_]+$/', $gfield) && $d7->schema()->tableExists('draggableviews_structure') && $d7->schema()->tableExists("field_data_$gfield")) {
        $gcol = $d7->schema()->fieldExists("field_data_$gfield", "{$gfield}_value") ? "{$gfield}_value" : "{$gfield}_tid";
        $seen = $d7->query("SELECT f.$gcol FROM {draggableviews_structure} s JOIN {field_data_$gfield} f ON f.entity_id = s.entity_id AND f.deleted = 0 ORDER BY s.weight, s.dvid")->fetchCol();
        $gnames = HtmlToLayoutBuilder::orderGroupsBySeen($gnames, array_map('strval', $seen));
      }
      // A list field groups by its stored key; D7 headed each group with the
      // key's label (loop round 4, EPE: "Postdocs" shows "Postdocs and Fellows").
      $glabels = [];
      if (preg_match('/^field_[a-z0-9_]+$/', $gfield)) {
        $gcfg = @unserialize((string) $d7->query('SELECT data FROM {field_config} WHERE field_name = :f AND deleted = 0', [':f' => $gfield])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
        $glabels = is_array($gcfg['settings']['allowed_values'] ?? NULL) ? $gcfg['settings']['allowed_values'] : [];
      }
      foreach ($gnames as $gname) {
        if (ctype_digit($gname)) {
          $gname = (string) $d7->query('SELECT name FROM {taxonomy_term_data} WHERE tid = :t', [':t' => (int) $gname])->fetchField();
        }
        $glabel = ListLabel::label($gname, $glabels);
        $gtids = $gname !== '' ? \Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', array_unique([$gname, $glabel]), 'IN')->execute() : [];
        $glisted = $gtids ? (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'profile')->condition('status', 1)->condition('field_affiliation', array_values($gtids), 'IN')->count()->execute() : 0;
        if ($glisted) {
          $gp = json_decode((string) ($views[''] ?? $params), TRUE) ?: [];
          $gp['filters']['terms_include'] = array_map('intval', array_values($gtids));
          $gp['operator'] = '+';
          $grouped[$glabel] = json_encode($gp);
        }
      }
      if (count($grouped) >= 2) {
        $views = $grouped;
        $people_groups = $grouped;
        $out['notes'][] = sprintf('People page /%s: D7 grouped the list under %d headings; each is a profile View under its heading, in D7\'s order (people-list-groups): %s.', $path, count($grouped), implode(', ', array_keys($grouped)));
      }
    }
    $components = [];
    foreach ($views as $heading => $view_params) {
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create($resources ? [
        'type' => 'resource_view',
        'info' => $page_title,
        'reusable' => FALSE,
        'field_view_resource_params' => ['params' => $view_params],
      ] : [
        'type' => 'view',
        'info' => $heading !== '' ? $heading : $page_title,
        'reusable' => FALSE,
        'field_view_params' => ['params' => $view_params],
      ] + ($heading !== '' ? ['field_heading' => $heading] : []));
      $block->save();
      if ($heading !== '' && isset($people_groups[$heading])) {
        // A department list shows everyone, as D7 did.
        $d7_page_size[$block->id()] = 50;
      }
      elseif ($heading !== '') {
        $d7_page_size[$block->id()] = 5;
      }
      else {
        try {
          $d7_page_size[$block->id()] = D7Context::viewItemsPerPage("{$row->name}-{$row->id}");
        }
        catch (\Exception) {
        }
      }
      $components[] = new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
        'id' => $resources ? 'inline_block:resource_view' : 'inline_block:view',
        'label' => $heading !== '' ? $heading : $page_title,
        'provider' => 'layout_builder',
        'label_display' => FALSE,
        'view_mode' => 'full',
        'block_revision_id' => $block->getRevisionId(),
        'context_mapping' => [],
      ]);
    }
    // Demo board (Michael, Dec 8, CBB /calendar): custom blocks D7 showed
    // only on this path ("Other Calendars") follow the lists.
    $above_components = [];
    foreach (D7Context::pathCustomBlocks($path) as $extra) {
      $extra_html = str_replace(['&#13;', "\r"], '', (string) $extra['html']);
      if (trim(strip_tags($extra_html)) === '') {
        continue;
      }
      $text = \Drupal::entityTypeManager()->getStorage('block_content')->create(['type' => 'text', 'info' => $extra['title'] ?: 'Text', 'reusable' => FALSE,
        'field_text' => ['value' => ($extra['title'] !== '' ? '<h2>' . htmlspecialchars($extra['title'], ENT_NOQUOTES) . '</h2>' : '') . $extra_html, 'format' => 'basic_html']]);
      $text->save();
      $extra_component = new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
        'id' => 'inline_block:text',
        'label' => $extra['title'] ?: 'Text',
        'provider' => 'layout_builder',
        'label_display' => FALSE,
        'view_mode' => 'full',
        'block_revision_id' => $text->getRevisionId(),
        'context_mapping' => [],
      ]);
      // Round 4 (Michael, Dec 9): where D7 drew it, above or below the list.
      if (!empty($extra['above'])) {
        $above_components[] = $extra_component;
      }
      else {
        $components[] = $extra_component;
      }
      $out['notes'][] = sprintf('/%s: the D7 block%s shown only on this page came too, as a Text block %s the list.', $path, $extra['title'] !== '' ? ' "' . $extra['title'] . '"' : '', !empty($extra['above']) ? 'above' : 'under');
    }
    $page = $nodes->create(['type' => 'page', 'title' => $page_title, 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
    $page->set('layout_builder__layout', array_merge($default_sections, [
      new Section('layout_onecol', ['label' => 'Content Section'], array_merge($above_components, $components), ['layout_builder_lock' => ['lock' => []]]),
    ]));
    $page->set('path', ['alias' => "/$path", 'pathauto' => 0]);
    $page->save();
    $link->set('link', ['uri' => 'entity:node/' . $page->id()] + ($link->get('link')->first()?->getValue() ?? []));
    $link->save();
    $view_pages++;
    $out['notes'][] = "Menu link \"{$link->label()}\" pointed at the D7 Views page /$path: a YaleSites page there now holds a View block ($kind" . ($category_note !== '' ? $category_note : ($filter !== '' ? ", affiliation {$filter}" : '')) . ($with_topics ? ', with a Category filter for its topics' : '') . ').';
    if ($calendar) {
      $out['notes'][] = "Calendar landing page /$path (calendar-landing-pages ruling): upcoming events, soonest first, then \"Past events\", newest first, 5 per page with a pager.";
    }
  }

  // Header list pages, second half: the hidden links go; the pages stay at
  // D7's paths, where the utility navigation links to them.
  if ($header_temp) {
    $header_made = [];
    foreach ($header_temp as $hpath => $tid) {
      if ($htemp = $side_storage->load($tid)) {
        $htemp->delete();
      }
      if ($alias_manager->getPathByAlias("/$hpath") !== "/$hpath") {
        $header_made[] = "/$hpath";
      }
    }
    if ($header_made) {
      $out['notes'][] = 'D7 list pages linked only from the header or a list\'s More button now exist at their D7 paths (header-list-pages): ' . implode(', ', $header_made) . '.';
    }
  }

  // Side-menu list pages, second half: the links that now lead to a page hang
  // under the main menu link of their section, in D7's order; the rest go.
  if ($side_temp) {
    $side_parents = [];
    foreach ($side_storage->loadByProperties(['menu_name' => 'main', 'enabled' => 1]) as $ml) {
      if ((string) $ml->getParentId() !== '') {
        continue;
      }
      $muri = (string) $ml->get('link')->uri;
      $mpath = preg_match('#^entity:node/(\d+)$#', $muri, $mm) ? $alias_manager->getAliasByPath('/node/' . $mm[1]) : preg_replace('#^(internal|base):#', '', $muri);
      $side_parents['menu_link_content:' . $ml->uuid()] = trim((string) $mpath, '/');
    }
    $side_kept = [];
    foreach ($side_temp as $tid => $info) {
      $temp = $side_storage->load($tid);
      if (!$temp) {
        continue;
      }
      $turi = (string) $temp->get('link')->uri;
      if (preg_match('#^(internal|base):/?(.+)$#', $turi, $tm)) {
        $resolved = $alias_manager->getPathByAlias('/' . trim($tm[2], '/'));
        $turi = preg_match('#^/node/(\d+)$#', $resolved, $rm) ? 'entity:node/' . $rm[1] : '';
      }
      $parent = $turi !== '' ? HtmlToLayoutBuilder::sectionParentKey($info['path'], $side_parents) : NULL;
      if ($parent === NULL) {
        $temp->delete();
        continue;
      }
      $side_kept[$parent][] = [$temp, $turi, $info];
    }
    foreach ($side_kept as $parent => $kids) {
      // One link alone isn't a section: it stays a page, linked as D7 linked it.
      if (count($kids) < 2) {
        $kids[0][0]->delete();
        continue;
      }
      foreach ($kids as $i => [$temp, $turi, $info]) {
        $temp->set('link', ['uri' => $turi]);
        $temp->set('parent', $parent);
        $temp->set('enabled', TRUE);
        $temp->set('weight', $i);
        $temp->save();
      }
      $out['notes'][] = sprintf('Side menu "%s": %d link(s) D7 showed beside the content are now under the main menu link for /%s, in D7\'s order (side-menu-list-pages): %s.', $kids[0][2]['menu'], count($kids), $side_parents[$parent],
        implode(', ', array_map(static fn($k) => '"' . $k[2]['title'] . '"', $kids)));
    }
  }

  // --- FAQ ruling (unmigrated-content audit, Michael 2026-12-18): a site
  // with FAQ nodes and no main menu link to its FAQ list still gets its one
  // FAQ page, at D7's FAQ list path (else /faq, else /faqs).
  $faq_recovered = (array) \Drupal::state()->get('ys_migrate_spike.faq_types', []);
  if (!$faq_built && $faq_recovered) {
    $faq_pages = array_filter(D7Context::typeViewPages(array_keys($faq_recovered)), static fn($p) => !str_starts_with((string) $p, 'admin/'), ARRAY_FILTER_USE_KEY);
    $faq_path = '';
    foreach ([...array_keys($faq_pages), 'faq', 'faqs'] as $candidate) {
      if ($alias_manager->getPathByAlias('/' . $candidate) === '/' . $candidate && !\Drupal::service('path.validator')->isValid($candidate)) {
        $faq_path = (string) $candidate;
        break;
      }
    }
    $faq_title = trim(strip_tags((string) ($faq_pages[$faq_path] ?? ''))) ?: (count($faq_recovered) === 1 ? (string) reset($faq_recovered) : 'FAQ');
    $faq = $build_faq_page($faq_title, $faq_path, 'n.sticky DESC, n.nid ASC');
    if ($faq['page']) {
      $faq_built = (int) $faq['page']->id();
      $out['notes'][] = sprintf('FAQ (FAQ ruling): %d FAQ(s) are Accordion items on one page, "%s" at %s; %d old FAQ URL(s) redirect to it. It is not in the menu.%s',
        $faq['count'], $faq_title, $faq_path !== '' ? "/$faq_path" : '/node/' . $faq['page']->id(), $faq['moved'], $faq['note']);
    }
    elseif ($faq['note'] !== '') {
      $out['notes'][] = 'FAQ (FAQ ruling): no FAQ page made.' . $faq['note'];
    }
  }

  // --- Michael (approvals board, 2026-12-19, light.yale.edu): a page that
  // showed a list of FAQs beside its body (the three audience pages) gets a
  // Button Link to the one FAQ page, labeled with that page's title.
  if ($faq_built && ($faq_page = $nodes->load($faq_built))) {
    $linked = [];
    foreach (D7Context::faqListBlockPages($faq_types_all) as $source) {
      $fnid = $node_for(substr($source, 5));
      $fpage = $fnid && (int) $fnid !== $faq_built ? $nodes->load($fnid) : NULL;
      if (!$fpage || !$fpage->hasField('layout_builder__layout')) {
        continue;
      }
      $button = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'button_link',
        'info' => $faq_page->label(),
        'reusable' => FALSE,
        'field_button_link' => [['uri' => 'entity:node/' . $faq_built, 'title' => $faq_page->label()]],
      ]);
      $button->save();
      $fpage->set('layout_builder__layout', HtmlToLayoutBuilder::appendToContent($fpage->get('layout_builder__layout')->getSections(), new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
        'id' => 'inline_block:button_link',
        'label' => $faq_page->label(),
        'provider' => 'layout_builder',
        'label_display' => FALSE,
        'view_mode' => 'full',
        'block_revision_id' => $button->getRevisionId(),
        'context_mapping' => [],
      ])));
      $fpage->save();
      $linked[] = ltrim($alias_manager->getAliasByPath('/node/' . $fpage->id()), '/');
    }
    if ($linked) {
      $out['notes'][] = sprintf('FAQ (FAQ ruling): %d page(s) that showed FAQs now link to the FAQ page "%s" instead: /%s (approvals board, 2026-12-19).', count($linked), $faq_page->label(), implode(', /', $linked));
    }
  }

  // --- Michael (approvals board, 2026-12-19): "Yes, build it at the old
  // address". A D7 list page of a type a recovery rule took (people-like
  // types, videos, podcasts, publications) is built at its old path even
  // when the main menu doesn't link to it, as the menu-linked ones above.
  // Photo items stay listed as not migrated.
  $off_media = (array) \Drupal::state()->get('ys_migrate_spike.media_types', []);
  $off_people = (array) \Drupal::state()->get('ys_migrate_spike.people_affiliation', []);
  $off_lists = D7Context::offMenuListPages([
    'profiles' => array_keys($off_people),
    'video' => array_keys(array_filter($off_media, static fn($k) => $k === 'video')),
    'podcast' => array_keys(array_filter($off_media, static fn($k) => $k === 'podcast')),
    'resources' => array_keys((array) \Drupal::state()->get('ys_migrate_spike.resource_types', [])),
  ], [D7Context::class, 'typeViewDisplays'], static fn(string $p): bool => $alias_manager->getPathByAlias("/$p") !== "/$p" || \Drupal::service('path.validator')->isValid($p));
  foreach ($off_lists as $opath => $olist) {
    [$oview, $odisplay] = explode('-', (string) $olist['view'], 2) + [1 => 'default'];
    $otypes = D7Context::viewDisplayTypes((string) $olist['view']);
    $otitle = (string) ($olist['title'] ?? '') !== '' ? (string) $olist['title'] : ucfirst(str_replace(['-', '_'], ' ', basename((string) $opath)));
    $count = 0;
    $oin = [];
    if ($olist['kind'] === 'profiles') {
      $names = array_values(array_unique(array_map(static fn($t) => (string) ($off_people[$t] ?? ''), $otypes)));
      $oin['tids'] = $names ? array_values(\Drupal::entityQuery('taxonomy_term')->accessCheck(FALSE)->condition('vid', 'affiliation')->condition('name', $names, 'IN')->execute()) : [];
      $count = $oin['tids'] ? (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->condition('type', 'profile')->condition('status', 1)->condition('field_affiliation', $oin['tids'], 'IN')->count()->execute() : 0;
      try {
        $oin['shape'] = D7Context::viewDisplayShape((string) $olist['view']);
      }
      catch (\Exception) {
      }
    }
    elseif (in_array($olist['kind'], ['video', 'podcast'], TRUE)) {
      foreach ($d7->query('SELECT nid FROM {node} WHERE type IN (:t[]) AND status = 1', [':t[]' => $otypes])->fetchCol() as $mnid) {
        $count += $lookup('migrate_map_spike_pages', $mnid) ? 1 : 0;
      }
      $oin = ['media_tid' => $media_terms[$olist['kind']] ?? NULL, 'count' => $count];
    }
    else {
      foreach ($d7->query('SELECT nid FROM {node} WHERE type IN (:t[]) AND status = 1', [':t[]' => $otypes])->fetchCol() as $rnid) {
        $count += $lookup('migrate_map_spike_resources', $rnid) ? 1 : 0;
      }
      $oin['options'] = (@unserialize((string) $d7->query("SELECT d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id = :d", [':v' => $oview, ':d' => $odisplay])->fetchField(), ['allowed_classes' => FALSE]) ?: [])
        + (@unserialize((string) $d7->query("SELECT d.display_options FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE v.name = :v AND d.id = 'default'", [':v' => $oview])->fetchField(), ['allowed_classes' => FALSE]) ?: []);
      $oin['per_page'] = 0;
      try {
        $oin['per_page'] = D7Context::viewItemsPerPage((string) $olist['view']);
      }
      catch (\Exception) {
      }
    }
    $oblk = D7Context::offMenuListBlock((string) $olist['kind'], $otitle, $oin);
    $obundle = $oblk['bundle'];
    if ($olist['kind'] === 'resources' && $oblk['params'] !== '') {
      [$oparams, $scope_note] = $resource_scope($oblk['params'], $otypes);
      if ($scope_note !== '') {
        $oblk['params'] = $oparams;
        $oblk['values']['field_view_resource_params'] = ['params' => $oparams];
        $out['notes'][] = "List page /$opath (publications list): $scope_note (loop round 11).";
      }
    }
    if (!$count || $oblk['params'] === '') {
      $out['notes'][] = sprintf('List page /%s (not in the main menu): none of its items came over published, so no page was made (approvals board, 2026-12-19).', $opath);
      continue;
    }
    $oblock = \Drupal::entityTypeManager()->getStorage('block_content')->create($oblk['values']);
    $oblock->save();
    $opage = $nodes->create(['type' => 'page', 'title' => $otitle, 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
    $opage->set('layout_builder__layout', array_merge($default_sections, [
      new Section('layout_onecol', ['label' => 'Content Section'], [
        new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
          'id' => "inline_block:$obundle",
          'label' => $otitle,
          'provider' => 'layout_builder',
          'label_display' => FALSE,
          'view_mode' => 'full',
          'block_revision_id' => $oblock->getRevisionId(),
          'context_mapping' => [],
        ]),
      ], ['layout_builder_lock' => ['lock' => []]]),
    ]));
    $opage->set('path', ['alias' => "/$opath", 'pathauto' => 0]);
    $opage->save();
    $view_pages++;
    $out['notes'][] = sprintf('List page /%s (not in the main menu): a YaleSites page there now holds %s (%d item(s)); it is not in the menu (approvals board, 2026-12-19).', $opath,
      ['profiles' => 'a Profiles View of their Affiliation', 'video' => 'a Pages View of the "Video" page Category', 'podcast' => 'a Pages View of the "Podcast" page Category', 'resources' => 'a Resource View with Year and Category filters'][$olist['kind']], $count);
  }

  // --- Courses (Michael, night-calls board 2026-10-25): D7 courses are
  // pages, each at its D7 URL, in a "Courses" content collection. Its
  // landing page sits at D7's course list path (else /courses) and links to
  // every course; menu links to D7's course lists point at it.
  if ($course_new) {
    $book = \Drupal::service('book.manager');
    $candidates = D7Context::coursesRootOrder(array_merge(array_keys($course_links), D7Context::courseViewPaths(), ['courses']));
    $root = NULL;
    $root_path = '';
    foreach ($candidates as $candidate) {
      $existing = $alias_manager->getPathByAlias("/$candidate");
      if ($existing === "/$candidate") {
        $root_path = $candidate;
        break;
      }
      // A migrated page already at that path (not a course, not in another
      // collection) is the landing page as it is.
      if (preg_match('#^/node/(\d+)$#', $existing, $em) && !in_array((int) $em[1], $course_new, TRUE)
        && ($page = $nodes->load($em[1])) && $page->bundle() === 'page' && !$book->loadBookLink((int) $em[1], FALSE)) {
        $root = $page;
        $root_path = $candidate;
        break;
      }
    }
    // field_course_type is a list (value) on most sites, a term reference (tid) on some.
    $group_columns = [];
    if ($d7->schema()->tableExists('field_data_field_course_type')) {
      foreach (['field_course_type_value', 'field_course_type_tid'] as $col) {
        if ($d7->schema()->fieldExists('field_data_field_course_type', $col)) {
          $group_columns[] = $col;
        }
      }
    }
    $group_field = D7Context::courseTypeGroupQuery($group_columns, $d7->schema()->tableExists('taxonomy_term_data'));
    $group_labels = [];
    if ($group_field) {
      $cfg = @unserialize((string) $d7->query("SELECT data FROM {field_config} WHERE field_name = 'field_course_type'")->fetchField(), ['allowed_classes' => FALSE]) ?: [];
      $group_labels = (array) ($cfg['settings']['allowed_values'] ?? []);
    }
    $courses = [];
    foreach ($course_new as $cnid => $new) {
      $course = $nodes->load($new);
      if (!$course || !$course->isPublished()) {
        continue;
      }
      $group = $group_field ? (string) $d7->query($group_field, [':n' => $cnid])->fetchField() : '';
      $courses[] = ['title' => $course->label(), 'path' => ltrim($alias_manager->getAliasByPath("/node/$new"), '/'), 'group' => (string) ($group_labels[$group] ?? $group)];
    }
    $made = FALSE;
    if (!$root && !$courses) {
      $out['notes'][] = sprintf('Courses (courses ruling): %d D7 course(s) came over as pages at their D7 URLs, none published, so no "Courses" collection page was made.', count($course_new));
    }
    elseif (!$root) {
      $first_link = $course_links ? $course_links[D7Context::coursesRootOrder(array_keys($course_links))[0]] : NULL;
      $root_title = $first_link && trim((string) $first_link->label()) !== '' ? trim((string) $first_link->label()) : 'Courses';
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'text',
        'info' => $root_title,
        'reusable' => FALSE,
        'field_text' => ['value' => D7Context::courseListHtml($courses, array_values($group_labels)), 'format' => 'basic_html'],
      ]);
      $block->save();
      $root = $nodes->create(['type' => 'page', 'title' => $root_title, 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
      $root->set('layout_builder__layout', array_merge($default_sections, [
        new Section('layout_onecol', ['label' => 'Content Section'], [
          new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
            'id' => 'inline_block:text',
            'label' => $root_title,
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $block->getRevisionId(),
            'context_mapping' => [],
          ]),
        ], ['layout_builder_lock' => ['lock' => []]]),
      ]));
      if ($root->hasField('field_collection_nav_position')) {
        // As on every migrated page (spike_pages).
        $root->set('field_collection_nav_position', 'in_content');
      }
      if ($root_path !== '') {
        $root->set('path', ['alias' => "/$root_path", 'pathauto' => 0]);
      }
      $root->save();
      $made = TRUE;
    }
  }
  if ($course_new && $root) {
    $book->saveBookLink(['nid' => (int) $root->id(), 'bid' => (int) $root->id(), 'pid' => 0, 'weight' => 0], TRUE);
    $in = 0;
    foreach ($course_new as $new) {
      if (!$book->loadBookLink($new, FALSE)) {
        $book->saveBookLink(['nid' => $new, 'bid' => (int) $root->id(), 'pid' => (int) $root->id(), 'weight' => 0], TRUE);
        $in++;
      }
    }
    foreach ($course_links as $lpath => $link) {
      $link->set('link', ['uri' => 'entity:node/' . $root->id()] + ($link->get('link')->first()?->getValue() ?? []));
      $link->save();
      $out['notes'][] = "Menu link \"{$link->label()}\" pointed at the D7 course list /$lpath: it now opens the \"{$root->label()}\" collection page (courses ruling).";
    }
    $where = $root_path !== '' ? "/$root_path" : '/node/' . $root->id();
    $out['set']['collection:courses'] = ['value' => $in, 'why' => sprintf('Courses ruling: %d D7 course(s) are pages in the "%s" content collection (%s)', $in, $root->label(), $where)];
    $out['notes'][] = sprintf('Courses (courses ruling): %d D7 course(s) are pages, each at its D7 URL, in the "%s" content collection at %s%s. Course details D7 showed (term, instructor, times, links) are lines under each description.',
      $in, $root->label(), $where, $made ? ', a new page listing every published course' : ', an existing page');
  }

  // --- Catalog records (Michael, unmigrated-content audit 2026-12-18): the
  // courses rule made general. Each catalog type's items are pages at their
  // D7 URLs; when D7 had a list page for the type, a content collection
  // there lists them all (an existing migrated page there is the landing
  // page as it is) and menu links to that list open it.
  $book = \Drupal::service('book.manager');
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.catalog_types', []) as $ctype => $clabel) {
    $ctype = (string) $ctype;
    $cnew = [];
    foreach ($d7->query('SELECT nid FROM {node} WHERE type = :t ORDER BY nid', [':t' => $ctype])->fetchCol() as $cnid) {
      if ($new = $lookup('migrate_map_spike_pages', $cnid)) {
        $cnew[(int) $cnid] = (int) $new;
      }
    }
    $clinks = $catalog_links[$ctype] ?? [];
    // Dave's review (yalesites-org/d7-migration#51): a menu link set aside
    // for a collection page that isn't made keeps its D7 path, as before the
    // catalog rule, and the owner log says so.
    $left_as_is = static fn(): array => D7Context::catalogLinksLeftNotes(array_map(
      static fn($l, $lp) => ['label' => (string) $l->label(), 'path' => (string) $lp, 'view' => (string) ($catalog_link_views[$ctype][$lp] ?? '')],
      $clinks, array_keys($clinks)));
    if (!$cnew) {
      array_push($out['notes'], ...$left_as_is());
      continue;
    }
    $cpages = array_filter(D7Context::typeViewPages([$ctype]), static fn($p) => !str_starts_with((string) $p, 'admin/'), ARRAY_FILTER_USE_KEY);
    $candidates = D7Context::coursesRootOrder(array_merge(array_keys($clinks), array_keys($cpages)));
    if (!$candidates) {
      $out['notes'][] = sprintf('Catalog "%s" (catalog records ruling): %d item(s) came over as pages at their D7 URLs; D7 had no list page for them, so no collection page was made.', $clabel, count($cnew));
      continue;
    }
    $croot = NULL;
    $croot_path = '';
    foreach ($candidates as $candidate) {
      $existing = $alias_manager->getPathByAlias("/$candidate");
      if ($existing === "/$candidate") {
        $croot_path = $candidate;
        break;
      }
      if (preg_match('#^/node/(\d+)$#', $existing, $em) && !in_array((int) $em[1], $cnew, TRUE)
        && ($page = $nodes->load($em[1])) && $page->bundle() === 'page' && !$book->loadBookLink((int) $em[1], FALSE)) {
        $croot = $page;
        $croot_path = $candidate;
        break;
      }
    }
    $items = [];
    foreach ($cnew as $new) {
      $item = $nodes->load($new);
      if ($item && $item->isPublished()) {
        $items[] = ['title' => $item->label(), 'path' => ltrim($alias_manager->getAliasByPath("/node/$new"), '/'), 'group' => ''];
      }
    }
    $made = FALSE;
    if (!$croot && !$items) {
      $out['notes'][] = sprintf('Catalog "%s" (catalog records ruling): %d item(s) came over as pages, none published, so no collection page was made.', $clabel, count($cnew));
      array_push($out['notes'], ...$left_as_is());
      continue;
    }
    if (!$croot) {
      $first_link = $clinks ? $clinks[D7Context::coursesRootOrder(array_keys($clinks))[0]] : NULL;
      $ctitle = $first_link && trim((string) $first_link->label()) !== '' ? trim((string) $first_link->label())
        : (trim((string) ($cpages[$croot_path] ?? '')) !== '' ? trim((string) $cpages[$croot_path]) : (string) $clabel);
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'text',
        'info' => $ctitle,
        'reusable' => FALSE,
        'field_text' => ['value' => D7Context::courseListHtml($items), 'format' => 'basic_html'],
      ]);
      $block->save();
      $croot = $nodes->create(['type' => 'page', 'title' => $ctitle, 'status' => 1, 'moderation_state' => 'published', 'uid' => 1]);
      $croot->set('layout_builder__layout', array_merge($default_sections, [
        new Section('layout_onecol', ['label' => 'Content Section'], [
          new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
            'id' => 'inline_block:text',
            'label' => $ctitle,
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $block->getRevisionId(),
            'context_mapping' => [],
          ]),
        ], ['layout_builder_lock' => ['lock' => []]]),
      ]));
      if ($croot->hasField('field_collection_nav_position')) {
        $croot->set('field_collection_nav_position', 'in_content');
      }
      if ($croot_path !== '') {
        $croot->set('path', ['alias' => "/$croot_path", 'pathauto' => 0]);
      }
      $croot->save();
      $made = TRUE;
    }
    $book->saveBookLink(['nid' => (int) $croot->id(), 'bid' => (int) $croot->id(), 'pid' => 0, 'weight' => 0], TRUE);
    $in = 0;
    foreach ($cnew as $new) {
      if (!$book->loadBookLink($new, FALSE)) {
        $book->saveBookLink(['nid' => $new, 'bid' => (int) $croot->id(), 'pid' => (int) $croot->id(), 'weight' => 0], TRUE);
        $in++;
      }
    }
    foreach ($clinks as $lpath => $link) {
      // A hidden D7 link (call-hidden-list-pages) was only a temporary link,
      // already deleted once its list page was made.
      if (!$side_storage->load($link->id())) {
        continue;
      }
      $link->set('link', ['uri' => 'entity:node/' . $croot->id()] + ($link->get('link')->first()?->getValue() ?? []));
      $link->save();
      $out['notes'][] = "Menu link \"{$link->label()}\" pointed at the D7 list /$lpath: it now opens the \"{$croot->label()}\" collection page (catalog records ruling).";
    }
    $where = $croot_path !== '' ? "/$croot_path" : '/node/' . $croot->id();
    $out['set']["collection:$ctype"] = ['value' => $in, 'why' => sprintf('Catalog records ruling: %d D7 %s item(s) are pages in the "%s" content collection (%s)', $in, $ctype, $croot->label(), $where)];
    $out['notes'][] = sprintf('Catalog "%s" (catalog records ruling): %d item(s) are pages, each at its D7 URL, in the "%s" content collection at %s%s.',
      $clabel, $in, $croot->label(), $where, $made ? ', a new page listing every published item' : ', an existing page');
  }

  // Media ruling (Michael, 2026-12-18): photo items no main-menu list page
  // showed are in no Gallery; they are listed as not migrated.
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.media_types', []) as $mtype => $mkind) {
    if ($mkind !== 'photo' || isset($photos_placed[$mtype])) {
      continue;
    }
    $pn = (int) $d7->query('SELECT COUNT(*) FROM {node} WHERE type = :t AND status = 1', [':t' => (string) $mtype])->fetchField();
    $out['notes'][] = sprintf('D7 content type not migrated: %s (%d published); photo items, and no main-menu list page showed them, so they are in no Gallery (media ruling).', $mtype, $pn);
  }

  // --- Share buttons on posts, when D7 showed ShareThis (board, konezny).
  // Placed as a block, or shown on posts by ShareThis's own per-type setting.
  $share = $d7->query("SELECT COUNT(*) FROM {block} WHERE theme = :t AND status = 1 AND module = 'sharethis'", [':t' => $theme])->fetchField();
  $share_types = array_filter(array_map('trim', explode(',', (string) $var('sharethis_node_option'))));
  $share_on = (bool) $d7->query("SELECT status FROM {system} WHERE name = 'sharethis'")->fetchField();
  $post_types = array_keys(array_filter(\Drupal::state()->get('ys_migrate_spike.type_map', []), static fn($b) => $b === 'post'));
  $share = $share || ($share_on && array_intersect($share_types, $post_types));
  if ($share && $db->schema()->tableExists('migrate_map_spike_posts')) {
    $n = 0;
    foreach ($db->query('SELECT destid1 FROM {migrate_map_spike_posts} WHERE destid1 IS NOT NULL')->fetchCol() as $nid) {
      if (($node = $nodes->load($nid)) && $node->hasField('field_show_social_media_sharing')) {
        $node->set('field_show_social_media_sharing', 1)->save();
        $n++;
      }
    }
    $out['set']['posts:field_show_social_media_sharing'] = ['value' => $n, 'why' => 'D7 showed ShareThis buttons'];
  }

  // --- Loop cycle 3 (EPE /videos): D7 lists of video items showed each
  // video's thumbnail (video_embed_field saved it as a site file). An item
  // with no teaser image gets that thumbnail, so its list keeps the photo.
  $vthumbs = 0;
  $vbuilder = NULL;
  foreach ($d7->query("SELECT field_name FROM {field_config} WHERE type = 'video_embed_field' AND deleted = 0")->fetchCol() as $vfield) {
    if (!preg_match('/^field_[a-z0-9_]+$/', (string) $vfield) || !$d7->schema()->tableExists("field_data_$vfield") || !$d7->schema()->fieldExists("field_data_$vfield", "{$vfield}_thumbnail_path")) {
      continue;
    }
    foreach ($d7->query("SELECT entity_id, {$vfield}_thumbnail_path AS thumb FROM {field_data_$vfield} WHERE entity_type = 'node' AND deleted = 0 AND delta = 0")->fetchAll() as $v) {
      $vsrc = HtmlToLayoutBuilder::publicUriSrc((string) $v->thumb);
      $vnid = $vsrc ? ($lookup('migrate_map_spike_posts', $v->entity_id) ?: $lookup('migrate_map_spike_pages', $v->entity_id)) : NULL;
      $vnode = $vnid ? $nodes->load($vnid) : NULL;
      if (!$vnode || !$vnode->hasField('field_teaser_media') || !$vnode->get('field_teaser_media')->isEmpty()) {
        continue;
      }
      $vbuilder ??= HtmlToLayoutBuilder::create(\Drupal::getContainer(), ['file_dest_dir' => 'd7'], 'spike_html_to_layout_builder', []);
      if ($vmedia = $vbuilder->imageMediaFor($vsrc)) {
        $vnode->set('field_teaser_media', $vmedia->id())->save();
        $vthumbs++;
      }
    }
  }
  if ($vthumbs) {
    $out['notes'][] = "Video thumbnails: $vthumbs item(s) with a video and no image got the video's D7 thumbnail as their teaser image, as D7's lists showed it.";
  }

  // --- Events: the poster in the body is the teaser image (board, saga).
  if ($db->schema()->tableExists('migrate_map_spike_events')) {
    foreach ($db->query('SELECT destid1 FROM {migrate_map_spike_events} WHERE destid1 IS NOT NULL')->fetchCol() as $nid) {
      $node = $nodes->load($nid);
      if (!$node || !$node->get('field_teaser_media')->isEmpty()) {
        continue;
      }
      $sections = $node->get('layout_builder__layout')->getSections();
      foreach ($sections as $section) {
        foreach ($section->getComponents() as $uuid => $component) {
          $conf = $component->get('configuration');
          if (($conf['id'] ?? '') !== 'inline_block:image') {
            continue;
          }
          $block = \Drupal::entityTypeManager()->getStorage('block_content')->loadRevision($conf['block_revision_id']);
          if ($block && !$block->get('field_media')->isEmpty()) {
            $node->set('field_teaser_media', $block->get('field_media')->target_id);
            $section->removeComponent($uuid);
            $node->set('layout_builder__layout', $sections)->save();
            $out['notes'][] = "Event \"{$node->label()}\": body image became the teaser image.";
          }
          break 3;
        }
      }
    }
  }

  // --- D7 section menus (Michael, loop-bucket board 2026-12-21,
  // call-collections "never" and call-landing-children "build"): a D7 side
  // menu never becomes a content collection (it repeated the main menu on
  // every page). Instead its landing page lists its child pages, so the
  // landing page still leads into its section. The list is a pages View
  // filtered by a tag named after the landing page (sorted A to Z). A landing
  // page that already links to most of its children (Nursing's Academics
  // picks) gets no second list.
  $child_lists = 0;
  foreach (\Drupal::state()->get('ys_migrate_spike.collections', []) as $root_mlid => $title) {
    if (is_array($title)) {
      [$tree, $title] = [$title['tree'], $title['title']];
    }
    else {
      $tree = D7Context::sectionTree((int) $root_mlid);
    }
    // Loop round 6 (psychology /graduate/admissions): a page in the section
    // that D7 left empty except for a menu of its own child pages gets the
    // same child list, so it isn't a blank page.
    $jobs = [[(int) ($tree[0]['nid'] ?? 0), $title, TRUE]];
    foreach (array_slice($tree, 1) as $sub) {
      $sub_nid = (int) ($sub['nid'] ?? 0);
      $has_kids = $sub_nid && array_filter(array_slice($tree, 1), static fn($i) => (int) ($i['parent'] ?? 0) === $sub_nid);
      $sub_new = $has_kids ? $lookup('migrate_map_spike_pages', $sub_nid) : NULL;
      $sub_page = $sub_new ? $nodes->load($sub_new) : NULL;
      if ($sub_page && $sub_page->bundle() === 'page' && HtmlToLayoutBuilder::layoutIsEmpty($sub_page->get('layout_builder__layout')->getSections())) {
        $jobs[] = [$sub_nid, $sub_page->label(), FALSE];
      }
    }
    foreach ($jobs as [$root_d7, $title, $is_root]) {
      $root_new = $root_d7 ? $lookup('migrate_map_spike_pages', $root_d7) : NULL;
      $landing = $root_new ? $nodes->load($root_new) : NULL;
      if (!$landing) {
        $is_root && $out['notes'][] = "Section menu \"$title\": no content collection (call-collections), and no migrated landing page to list its pages on.";
        continue;
      }
      $children = [];
      foreach (array_slice($tree, 1) as $item) {
        if ((int) ($item['parent'] ?? 0) === $root_d7 && ($nid = $lookup('migrate_map_spike_pages', $item['nid'])) && ($child = $nodes->load($nid)) && $child->bundle() === 'page' && $child->hasField('field_tags')) {
          $children[(int) $item['nid']] = $child;
        }
      }
      if (!$children) {
        $out['notes'][] = sprintf('Section menu "%s": no content collection (call-collections); %s has no child pages to list.', $title, $landing->label());
        continue;
      }
      $linked = D7Context::linkedNids($root_d7);
      $to_list = HtmlToLayoutBuilder::childrenToList(array_keys($children), $linked);
      if ($to_list === NULL) {
        $out['notes'][] = sprintf('Section menu "%s": no content collection (call-collections); %s already links to its child pages, so no second list.', $title, $landing->label());
        continue;
      }
      $left_out_linked = array_diff_key($children, array_flip($to_list));
      $children = array_intersect_key($children, array_flip($to_list));
      $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      $term = current($terms->loadByProperties(['vid' => 'tags', 'name' => $landing->label()])) ?: $terms->create(['vid' => 'tags', 'name' => $landing->label()]);
      $term->save();
      foreach ($children as $child) {
        $tids = array_map('strval', array_column($child->get('field_tags')->getValue(), 'target_id'));
        if (!in_array((string) $term->id(), $tids, TRUE)) {
          $child->get('field_tags')->appendItem(['target_id' => (int) $term->id()]);
          $child->save();
        }
      }
      // Loop board call-static-items-are-text (Michael, 2026-12-22): when the
      // live D7 landing page showed a few settled child pages with their
      // full text (Psychology's research areas), they come over as Text.
      $static = NULL;
      if ($is_root && D7Context::liveBlockIds($root_d7) !== NULL) {
        $items = [];
        foreach ($children as $cd7 => $child) {
          $items[] = ['title' => $child->label(), 'href' => $child->toUrl()->toString(), 'created' => (int) $d7->query('SELECT created FROM {node} WHERE nid = :n', [':n' => $cd7])->fetchField()];
        }
        $static = HtmlToLayoutBuilder::staticItemsText(D7Context::liveHtml($root_d7), $items, \Drupal::time()->getRequestTime());
      }
      if ($static) {
        $components = [];
        foreach ($static as $chunk) {
          $tb = \Drupal::entityTypeManager()->getStorage('block_content')->create(['type' => 'text', 'info' => 'Text', 'reusable' => FALSE, 'field_text' => ['value' => $chunk, 'format' => 'basic_html']]);
          $tb->save();
          $components[] = new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
            'id' => 'inline_block:text',
            'label' => 'Text',
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $tb->getRevisionId(),
            'context_mapping' => [],
          ]);
        }
        $sections = $landing->get('layout_builder__layout')->getSections();
        $sections[] = new Section('layout_onecol', ['label' => 'Content Section'], $components, ['layout_builder_lock' => ['lock' => []]]);
        $landing->set('layout_builder__layout', $sections)->save();
        $child_lists++;
        $out['notes'][] = sprintf('Section menu "%s": %s shows its %d child pages as text, each with its heading, the text D7 showed and a link (call-static-items-are-text): %s. Editors update this text by hand.', $title, $landing->label(), count($static), implode(', ', array_map(static fn($c) => $c->label(), $children)));
        continue;
      }
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'view',
        'info' => 'Pages in ' . $landing->label(),
        'reusable' => FALSE,
        'field_view_params' => ['params' => HtmlToLayoutBuilder::viewParams('pages', (string) $term->id(), 'list_item')],
      ]);
      $block->save();
      $sections = $landing->get('layout_builder__layout')->getSections();
      $sections[] = new Section('layout_onecol', ['label' => 'Content Section'], [
        new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
          'id' => 'inline_block:view',
          'label' => 'Pages in ' . $landing->label(),
          'provider' => 'layout_builder',
          'label_display' => FALSE,
          'view_mode' => 'full',
          'block_revision_id' => $block->getRevisionId(),
          'context_mapping' => [],
        ]),
      ], ['layout_builder_lock' => ['lock' => []]]);
      $landing->set('layout_builder__layout', $sections)->save();
      $child_lists++;
      $out['notes'][] = sprintf('Section menu "%s": no content collection (call-collections); %s lists its %d child pages at the bottom (landing-children; A to Z, D7 menu order was: %s)%s.', $title, $landing->label(), count($children), implode(', ', array_map(static fn($c) => $c->label(), $children)), $left_out_linked ? '; left out because the page already links to them: ' . implode(', ', array_map(static fn($c) => $c->label(), $left_out_linked)) : '');
    }
  }
  if ($child_lists) {
    $out['set']['landing:child_lists'] = ['value' => $child_lists, 'why' => 'D7 side menus: landing pages list their child pages instead of a content collection (loop-bucket board 2026-12-21)'];
  }

  // --- Redirects into nothing: a D7 redirect whose target isn't a YaleSites
  // page (a D7 view like /reflections) would 404. Board round 3: the
  // reimaginingchurch homepage redirected to one. They're removed and reported.
  $validator = \Drupal::service('path.validator');
  foreach (\Drupal::entityTypeManager()->getStorage('redirect')->loadMultiple() as $redirect) {
    $uri = (string) $redirect->get('redirect_redirect')->uri;
    if (str_starts_with($uri, 'internal:/') && !$validator->getUrlIfValidWithoutAccessCheck(substr($uri, 9))) {
      $out['notes'][] = 'Redirect removed, its target is not on the new site: /' . $redirect->get('redirect_source')->path . " -> " . substr($uri, 9);
      $redirect->delete();
    }
  }

  // --- Old homepage addresses (sample-30 fix, Dec 6): 34 pages on the
  // sample answered "bad request" at D7 front-page aliases like /home and
  // /welcome, which reached / only through a chain (/welcome -> /home -> /).
  // Every D7 alias of the front node, and every D7 redirect to it, now
  // redirects straight to /.
  if ($front_nid && ($front_new = $node_for($front_nid))) {
    $redirects = \Drupal::entityTypeManager()->getStorage('redirect');
    $old = $d7->query('SELECT alias FROM {url_alias} WHERE source = :s', [':s' => "node/$front_nid"])->fetchCol();
    $fixed = 0;
    foreach ($redirects->loadMultiple() as $redirect) {
      $uri = (string) $redirect->get('redirect_redirect')->uri;
      if (in_array($uri, ["internal:/node/$front_new", "entity:node/$front_new"], TRUE)) {
        $old[] = (string) $redirect->get('redirect_source')->path;
        $redirect->delete();
      }
    }
    foreach (array_unique(array_filter(array_map(static fn ($a) => trim((string) $a, '/'), $old))) as $alias) {
      foreach ($redirects->loadByProperties(['redirect_source__path' => $alias]) as $dupe) {
        $dupe->delete();
      }
      $redirects->create(['redirect_source' => ['path' => $alias], 'redirect_redirect' => ['uri' => 'internal:/'], 'status_code' => 301])->save();
      $fixed++;
    }
    if ($fixed) {
      $out['set']['front_redirects'] = ['value' => $fixed, 'why' => 'D7 homepage addresses (front node aliases and redirects to it) redirect to /'];
    }
  }

  // --- Homepage that redirected to a list on D7 (board, reimaginingchurch).
  $landed = trim((string) ($probe['landedPath'] ?? '/'), '/');
  $front_alias = (string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$front_nid"])->fetchField();
  if ($landed !== '' && $landed !== $front_alias && $landed !== "node/$front_nid") {
    $view = $d7->query("SELECT v.name FROM {views_display} d JOIN {views_view} v ON v.vid = d.vid WHERE d.display_options LIKE :p", [':p' => '%s:4:"path";s:' . strlen($landed) . ':"' . $landed . '"%'])->fetchField();
    $kind = $view ? D7Context::listBlockFor((string) $view) : NULL;
    $front = ($nid = $node_for($front_nid)) ? $nodes->load($nid) : NULL;
    if ($kind && $front) {
      // Board (round 3): D7 visitors only ever saw the list, so the YaleSites
      // homepage is the list alone. The Welcome text is reported, not shown.
      // Chat board ruling (round 4): the View block, not Post List.
      $block = \Drupal::entityTypeManager()->getStorage('block_content')->create([
        'type' => 'view',
        'info' => 'Homepage list',
        'reusable' => FALSE,
        'field_view_params' => ['params' => HtmlToLayoutBuilder::viewParams($kind)],
      ]);
      $block->save();
      $kept = [];
      foreach ($front->get('layout_builder__layout')->getSections() as $section) {
        $label = (string) ($section->getLayoutSettings()['label'] ?? '');
        if (in_array($section->getLayoutId(), ['ys_layout_banner', 'ys_layout_page_meta'], TRUE)) {
          $kept[] = $section;
          continue;
        }
        if (!$kept || !str_starts_with($label, 'Content Section') || isset($list_done)) {
          continue;
        }
        $list_done = TRUE;
        $kept[] = new Section('layout_onecol', ['label' => 'Content Section'], [
          new SectionComponent(\Drupal::service('uuid')->generate(), 'content', [
            'id' => 'inline_block:view',
            'label' => 'Homepage list',
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $block->getRevisionId(),
            'context_mapping' => [],
          ]),
        ], ['layout_builder_lock' => ['lock' => []]]);
      }
      $front->set('layout_builder__layout', $kept)->save();
      $out['set']['homepage:list'] = ['value' => $kind, 'why' => "D7 homepage redirected to /$landed (the $view list): the YaleSites homepage is that list"];
      $out['notes'][] = "D7 visitors never saw the Welcome page text (/ redirected to /$landed): it was left off the homepage.";
    }
    else {
      $out['notes'][] = "D7 homepage lands on /$landed, not the front page node: check the YaleSites homepage by hand.";
    }
  }

  // --- Site Name Image (Michael, loop-bucket board 2026-12-21,
  // call-nursing-crest "auto"): a logo image D7 showed where the site name
  // goes (Nursing's crest plus school name, measured by the probe) becomes
  // the platform-admin Site Name Image. YaleSites takes SVG files only;
  // any other file type is noted for the owner instead.
  $logo = $probe['siteLogo'] ?? NULL;
  if (is_array($logo) && !empty($logo['src'])) {
    $logo_name = rawurldecode(basename((string) parse_url((string) $logo['src'], PHP_URL_PATH)));
    $logo_uri = HtmlToLayoutBuilder::siteNameImageUri((string) $logo['src']);
    // The runner stages D7 files under d7_source; only files the site uses
    // are copied to d7, so the logo is copied over here.
    if ($logo_uri !== NULL && !file_exists($logo_uri) && file_exists($staged = str_replace('public://d7/', 'public://d7_source/', $logo_uri))) {
      $logo_dir = dirname($logo_uri);
      \Drupal::service('file_system')->prepareDirectory($logo_dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      \Drupal::service('file_system')->copy($staged, $logo_uri, FileExists::Replace);
    }
    // An SVG with only a viewBox shows at zero width in the header: give it
    // its own size (call-nursing-crest, loop round 3).
    if ($logo_uri !== NULL && file_exists($logo_uri) && ($svg_text = (string) file_get_contents($logo_uri)) !== '' && ($sized_svg = HtmlToLayoutBuilder::svgWithSize($svg_text)) !== $svg_text) {
      file_put_contents($logo_uri, $sized_svg);
      $out['notes'][] = "Site Name Image: the D7 logo SVG had no width or height of its own, so its size was set from its viewBox (it showed at zero width otherwise).";
    }
    if ($logo_uri === NULL) {
      $out['notes'][] = "D7 showed a logo image as the site name ($logo_name); the YaleSites Site Name Image takes SVG files only, so the site name stays text (call-nursing-crest).";
    }
    elseif (!file_exists($logo_uri)) {
      $out['notes'][] = "D7 showed a logo image as the site name ($logo_name), but the file was not among the staged D7 files: Site Name Image not set.";
    }
    else {
      $files = \Drupal::entityTypeManager()->getStorage('file');
      $logo_file = current($files->loadByProperties(['uri' => $logo_uri])) ?: $files->create(['uri' => $logo_uri, 'filename' => $logo_name]);
      $logo_file->setPermanent();
      $logo_file->save();
      $set('ys_core.header_settings', 'site_name_image', [(int) $logo_file->id()], "D7 showed a logo image as the site name ($logo_name, {$logo['w']}x{$logo['h']}); platform-admin Site Name Image (call-nursing-crest)");
      $out['notes'][] = "Site Name Image set from the D7 logo $logo_name: the header shows it instead of the site name text. Platform admins can change it under Site Branding.";
    }
  }

  // --- A small logo mark beside the text site name (loop board
  // call-mark-beside-title, Michael, 2026-12-22, note): the name stays text.
  // Michael's standing rule: the Site Name Image is only for crests and
  // university-approved icons, so the mark is listed for the owner.
  $mark = $probe['siteMark'] ?? NULL;
  if (is_array($mark) && !empty($mark['src']) && empty($probe['siteLogo'])) {
    $mark_name = rawurldecode(basename((string) parse_url((string) $mark['src'], PHP_URL_PATH)));
    $out['notes'][] = "D7 showed a small logo mark ($mark_name, {$mark['w']}x{$mark['h']}) beside the site name. The site name comes over as text, and the mark was not carried over (call-mark-beside-title).";
  }

  // --- Utility navigation by position (loop 2026-12-21, Michael,
  // nursing-notes board, utility-nav-by-position; replaces the Dec 8
  // Environmental Humanities rule and utility-nav-menu-block): any menu D7
  // showed on every page in its header, outside the main menu, is the
  // utility navigation, whatever drew it (a core menu block, the secondary
  // links, menu_block, Superfish, Nice Menus, or a hand-typed row of links).
  // Every link D7 showed comes over, in D7's order (weight, then title, as
  // D7's menu tree sorts them); a title already used is not repeated.
  $utility_storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
  if (!$utility_storage->loadByProperties(['menu_name' => 'utility-navigation'])) {
    $theme_d7 = (string) $var('theme_default');
    $main_source = (string) ($var('menu_main_links_source') ?: 'main-menu');
    $header_blocks = $d7->query("SELECT module, delta, region FROM {block} WHERE theme = :t AND status = 1 AND visibility = 0 AND (pages = '' OR pages IS NULL)
      AND module IN ('menu', 'system', 'menu_block', 'superfish', 'nice_menus', 'block')
      ORDER BY weight, bid", [':t' => $theme_d7])->fetchAll();
    $rows = [];
    $menus_seen = [];
    foreach ($header_blocks as $hb) {
      if (!HtmlToLayoutBuilder::isHeaderRegion((string) $hb->region)) {
        continue;
      }
      if ($hb->module === 'block') {
        $body = (string) $d7->query('SELECT body FROM {block_custom} WHERE bid = :d', [':d' => $hb->delta])->fetchField();
        foreach (HtmlToLayoutBuilder::headerLinkRow($body) ?? [] as $l) {
          $rows[] = (object) ['link_path' => $l['href'], 'link_title' => $l['title'], 'from' => "block {$hb->delta}"];
        }
        continue;
      }
      $menu = HtmlToLayoutBuilder::headerBlockMenu((string) $hb->module, (string) $hb->delta, $var);
      $menu = $menu === 'secondary-menu' ? (string) ($var('menu_secondary_links_source') ?: 'user-menu') : $menu;
      if ($menu === NULL || in_array($menu, ['main-menu', $main_source, 'user-menu', 'menu-social-buttons'], TRUE) || isset($menus_seen[$menu])) {
        continue;
      }
      $menus_seen[$menu] = TRUE;
      foreach ($d7->query('SELECT link_path, link_title FROM {menu_links} WHERE menu_name = :m AND hidden = 0 AND depth = 1 ORDER BY weight, link_title, mlid', [':m' => $menu])->fetchAll() as $l) {
        $rows[] = (object) ['link_path' => $l->link_path, 'link_title' => $l->link_title, 'from' => "menu $menu"];
      }
    }
    $added = [];
    $seen_titles = [];
    $own = preg_quote((string) $host, '#');
    foreach ($rows as $l) {
      $title = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $l->link_title)));
      $key = strtolower($title);
      if ($title === '' || isset($seen_titles[$key])) {
        continue;
      }
      $seen_titles[$key] = TRUE;
      $path = preg_replace('#^https?://(www\.)?' . $own . '/?#i', '', trim((string) $l->link_path));
      if (preg_match('#^(https?:|mailto:|tel:)#i', $path)) {
        $uri = $path;
      }
      elseif ($path === '<front>' || $path === '' || $path === '/') {
        $uri = 'internal:/';
      }
      else {
        $path = ltrim($path, '/');
        $uri = 'internal:/' . ltrim((string) ($d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => $path])->fetchField() ?: $path), '/');
      }
      $utility_storage->create(['menu_name' => 'utility-navigation', 'title' => $title, 'link' => ['uri' => $uri], 'weight' => count($added), 'expanded' => FALSE])->save();
      $added[] = '"' . $title . '"';
    }
    if ($added) {
      $out['notes'][] = 'Header links outside the main menu became the utility navigation (utility-nav-by-position): ' . implode(', ', $added) . '.';
      if (count($added) > 5) {
        $out['notes'][] = sprintf('The utility navigation has %d links (D7 showed them all): check how the YaleSites utility bar fits them.', count($added));
      }
    }
  }

  // --- Demo board round 3 (Michael, Dec 8, Archaeology Faculty): a profile
  // whose address D7 redirected to another site (a department's profile)
  // links there the way an editor would set it, with its External Source,
  // so cards link out directly and show the platform's external-link icon.
  // The redirect stays for old links.
  $external_profiles = 0;
  $alias_manager = \Drupal::service('path_alias.manager');
  foreach (\Drupal::entityTypeManager()->getStorage('redirect')->loadMultiple() as $redirect) {
    $target = (string) ($redirect->get('redirect_redirect')->uri ?? '');
    if (!preg_match('#^https?://#i', $target)) {
      continue;
    }
    $source = '/' . ltrim((string) ($redirect->get('redirect_source')->path ?? ''), '/');
    $internal = $alias_manager->getPathByAlias($source);
    if (!preg_match('#^/node/(\d+)$#', $internal, $pm)) {
      continue;
    }
    $profile = $nodes->load($pm[1]);
    if ($profile && $profile->bundle() === 'profile' && $profile->hasField('field_external_source') && $profile->get('field_external_source')->isEmpty()) {
      $profile->set('field_external_source', ['uri' => $target]);
      $profile->save();
      $external_profiles++;
    }
  }
  if ($external_profiles) {
    $out['notes'][] = "Profiles D7 sent to another site: $external_profiles now link there with their External Source (cards show the external-link icon).";
  }

  // --- Links to D7 webforms (open-calls board, Michael, 2026-10-29): forms
  // aren't rebuilt, so a link to one by its address loses the link and keeps
  // its text (dead-link ruling). Links by node number: below.
  $webform_nids = array_flip(array_map('intval', $d7->query("SELECT nid FROM {node} WHERE type = 'webform'")->fetchCol()));
  $webform_links = 0;
  $old_site_forms = [];
  $webform_paths = [];
  if ($webform_nids) {
    $webform_paths = $d7->query("SELECT a.alias FROM {url_alias} a INNER JOIN {node} n ON a.source = CONCAT('node/', n.nid) WHERE n.type = 'webform'")->fetchCol();
    $webform_paths = array_merge($webform_paths, array_map(static fn($n) => "node/$n", array_keys($webform_nids)));
    $own_host = (string) \Drupal::state()->get('ys_migrate_spike.host', '');
    foreach (['block_content__field_text', 'block_content_revision__field_text'] as $table) {
      if (!$db->schema()->tableExists($table)) {
        continue;
      }
      foreach ($db->query("SELECT entity_id, revision_id, delta, field_text_value FROM {{$table}} WHERE field_text_value LIKE :a", [':a' => '%<a %'])->fetchAll() as $r) {
        // Michael's ruling (Dec 8): a link to a D7 webform points at the live
        // D7 form, which still works; the hand-off flags each one to rebuild
        // (the one exception to never linking to the old site).
        $form_hits = [];
        [$new, $n] = HtmlToLayoutBuilder::unlinkPaths((string) $r->field_text_value, $webform_paths, $own_host, $own_host !== '' ? preg_replace('/^www\./', '', strtolower($own_host)) : TRUE, $form_hits);
        if ($table === 'block_content__field_text') {
          foreach ($form_hits as $form_url => $c) {
            $old_site_forms[$form_url] = ($old_site_forms[$form_url] ?? 0) + $c;
          }
        }
        if ($n) {
          $webform_links += $table === 'block_content__field_text' ? $n : 0;
          $db->update($table)->fields(['field_text_value' => $new])
            ->condition('entity_id', $r->entity_id)->condition('revision_id', $r->revision_id)->condition('delta', $r->delta)->execute();
        }
      }
    }
  }

  // --- Links to the site's own live D7 domain (Michael, hub feedback
  // 2026-10-27, english): once the site moves they'd point at the old site.
  // A link whose page migrated becomes a relative link. Batch-3 calls board
  // (Michael, 2026-11-02, d7-hotlinks-never-ship): no link to the D7 domain
  // ships. A D7 node that migrated as another type (or under a new address)
  // gets its new page; any other link loses its link and keeps its text, and
  // a menu link is disabled. Both are listed.
  $own = strtolower((string) \Drupal::state()->get('ys_migrate_spike.host', ''));
  if ($own !== '') {
    $alias_manager = \Drupal::service('path_alias.manager');
    $validator = \Drupal::service('path.validator');
    $redirects = \Drupal::entityTypeManager()->getStorage('redirect');
    $bare = preg_quote(preg_replace('/^www\./', '', $own), '#');
    $pattern = \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::ownSitePattern($own);
    $moved = 0;
    $stale = [];
    $unlinked_total = 0;
    $menu_off = [];
    $local = static function (array $m) use ($alias_manager, $validator, $redirects, $d7, $node_for, &$moved, &$stale): ?string {
      $p = '/' . trim(rawurldecode($m[1] ?? ''), '/');
      if ($p === '/' || $alias_manager->getPathByAlias($p) !== $p || $validator->isValid(ltrim($p, '/'))
        || $redirects->loadByProperties(['redirect_source__path' => ltrim($p, '/')])) {
        $moved++;
        return $p . ($m[2] ?? '');
      }
      // A D7 file (WGSS's /sites/default/files/imce/...): the migrated copy.
      if (preg_match('#/files/(?:styles/[^/]+/public/)?(.+)$#', $p, $fm)) {
        $rel = rawurldecode($fm[1]);
        $files = \Drupal::entityTypeManager()->getStorage('file')->loadByProperties(['uri' => "public://d7/$rel"]);
        $fs = \Drupal::service('file_system');
        // Only staged by the runner (an editor upload): copy it in, as the
        // footer logos do.
        if (!$files && is_file((string) $fs->realpath("public://d7_source/$rel"))) {
          $dir = dirname("public://d7/$rel");
          $fs->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
          $fs->copy("public://d7_source/$rel", "public://d7/$rel", FileExists::Replace);
          $file = \Drupal::entityTypeManager()->getStorage('file')->create(['uri' => "public://d7/$rel", 'status' => 1, 'uid' => 1]);
          $file->save();
          $files = [$file];
        }
        if ($files) {
          $moved++;
          return \Drupal::service('file_url_generator')->generateString(reset($files)->getFileUri());
        }
      }
      $source = preg_match('#^/node/\d+$#', $p) ? ltrim($p, '/') : (string) $d7->query('SELECT source FROM {url_alias} WHERE alias = :a', [':a' => ltrim($p, '/')])->fetchField();
      if (preg_match('#^node/(\d+)$#', $source, $nm) && ($nid = $node_for($nm[1]))) {
        $moved++;
        return $alias_manager->getAliasByPath("/node/$nid") . ($m[2] ?? '');
      }
      $stale[$p] = TRUE;
      return NULL;
    };
    foreach (['block_content__field_text', 'block_content_revision__field_text'] as $table) {
      if (!$db->schema()->tableExists($table)) {
        continue;
      }
      $rows = $db->query("SELECT entity_id, revision_id, delta, field_text_value FROM {{$table}} WHERE field_text_value LIKE :h",
        [':h' => '%' . $db->escapeLike(preg_replace('/^www\./', '', $own)) . '%'])->fetchAll();
      foreach ($rows as $r) {
        $new = preg_replace_callback('#(href=["\'])' . substr($pattern, 1, -2) . '#i',
          static fn($m) => ($l = $local(array_slice($m, 1))) !== NULL ? $m[1] . $l : $m[0], (string) $r->field_text_value);
        // What still links to the D7 domain (a page that didn't migrate)
        // keeps its link on the site's own address for that page: an honest
        // 404 listed with the broken links until the owner adds the page.
        // Demo board round 3 (Michael, Dec 8) replaces the unlink step of
        // d7-hotlinks-never-ship (2026-11-02): the old domain still never ships.
        $new = HtmlToLayoutBuilder::ownDomainLinksRelative($new, $own, $unlinked, $webform_paths);
        $unlinked_total += $table === 'block_content__field_text' ? $unlinked : 0;
        if ($new !== $r->field_text_value) {
          $db->update($table)->fields(['field_text_value' => $new])
            ->condition('entity_id', $r->entity_id)->condition('revision_id', $r->revision_id)->condition('delta', $r->delta)->execute();
        }
      }
    }
    // Demo board (Michael, Dec 8, Archaeology homepage): link fields too
    // (card, button and spotlight links), not only text. A link to the site's
    // own domain whose page migrated is a site link, query and fragment kept.
    $link_fields = 0;
    $schema_rows = $db->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
      AND COLUMN_NAME LIKE '%\\_uri' AND (TABLE_NAME LIKE 'block\\_content%' OR TABLE_NAME LIKE 'paragraph%' OR TABLE_NAME LIKE 'node\\_\\_%' OR TABLE_NAME LIKE 'node\\_revision\\_\\_%')")->fetchAll();
    foreach ($schema_rows as $sr) {
      $table = (string) $sr->TABLE_NAME;
      $col = (string) $sr->COLUMN_NAME;
      if (!preg_match('/^[a-z0-9_]+$/', $table . $col)) {
        continue;
      }
      foreach ($db->query("SELECT DISTINCT $col AS uri FROM {{$table}} WHERE $col LIKE :h", [':h' => '%' . $db->escapeLike(preg_replace('/^www\./', '', $own)) . '%'])->fetchCol() as $uri) {
        if (preg_match($pattern, (string) $uri, $m) && $m[0] === $uri && ($l = $local($m)) !== NULL) {
          $n = $db->update($table)->fields([$col => 'internal:' . $l])->condition($col, $uri)->execute();
          $link_fields += str_contains($table, 'revision') ? 0 : (int) $n;
        }
      }
    }
    if ($link_fields) {
      $out['notes'][] = "Links to the live D7 site ($own) in link fields (cards, buttons): $link_fields now point at the migrated page.";
    }
    foreach (\Drupal::entityTypeManager()->getStorage('menu_link_content')->loadMultiple() as $link) {
      $uri = (string) $link->get('link')->uri;
      if (preg_match($pattern, $uri, $m) && $m[0] === $uri) {
        if (($l = $local($m)) !== NULL) {
          $link->set('link', ['uri' => 'internal:' . $l] + ($link->get('link')->first()?->getValue() ?? []))->save();
        }
        else {
          $link->set('enabled', FALSE)->save();
          $menu_off[] = '"' . $link->label() . '"';
        }
      }
    }
    if ($moved || $stale) {
      Cache::invalidateTags(['rendered', 'block_content_view']);
      $out['notes'][] = "Links to the live D7 site ($own): $moved now point at the migrated page" . ($stale ? '; ' . count($stale) . " point at pages that did not migrate: $unlinked_total text link(s) now point at that page's address on this site (a 404 until it's added; listed on the broken links page)" . ($menu_off ? ', and menu link(s) ' . implode(', ', $menu_off) . ' were disabled' : '') . ' (d7-hotlinks-never-ship). The pages: ' . implode(', ', array_slice(array_keys($stale), 0, 10)) . (count($stale) > 10 ? ', ...' : '') : '') . '.';
    }
  }

  // --- Links to D7 node numbers (hub scan, 2026-10-28): D7 content links to
  // /node/1280, but the node comes over with a new number, so the link 404s
  // (123 broken links on the 18 hub sites, 99 on Andover Newton). A link whose
  // node migrated points at the migrated page; the rest are listed.
  // Hub feedback (2026-10-28): /node/N on the new site is another node, so a
  // link to an unmigrated D7 node points at its D7 alias (an honest 404 until
  // that type migrates); with no D7 alias the link goes and its text stays.
  $alias_manager = \Drupal::service('path_alias.manager');
  $renumbered = 0;
  $unmigrated = [];
  $unlinked = [];
  $to_page = static function (int $d7_nid, bool $can_unlink = TRUE) use ($node_for, $lookup, $alias_manager, $d7, $webform_nids, &$webform_links, &$renumbered, &$unmigrated, &$unlinked, &$old_site_forms): string|false|null {
    $nid = $node_for($d7_nid) ?: $lookup('migrate_map_spike_person_nodes', $d7_nid);
    // Open-calls board (webforms): a link to a D7 webform loses the link,
    // text kept.
    if (!$nid && $can_unlink && isset($webform_nids[$d7_nid])) {
      // Michael's ruling (Dec 8): the live D7 form, flagged in the hand-off.
      $live_host = preg_replace('/^www\./', '', strtolower((string) \Drupal::state()->get('ys_migrate_spike.host', '')));
      if ($live_host !== '') {
        $alias = trim((string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$d7_nid"])->fetchField(), '/');
        $form_url = "https://$live_host/" . ($alias !== '' ? $alias : "node/$d7_nid");
        $old_site_forms[$form_url] = ($old_site_forms[$form_url] ?? 0) + 1;
        return $form_url;
      }
      $webform_links++;
      return FALSE;
    }
    if (!$nid) {
      $unmigrated[$d7_nid] = TRUE;
      $alias = '/' . trim((string) $d7->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$d7_nid"])->fetchField(), '/');
      // An alias the new site already uses for something else isn't D7's page.
      if ($alias !== '/' && $alias_manager->getPathByAlias($alias) === $alias) {
        return str_replace(['"', "'", ' '], ['%22', '%27', '%20'], $alias);
      }
      $unlinked[$d7_nid] = TRUE;
      return FALSE;
    }
    $renumbered++;
    return $alias_manager->getAliasByPath('/node/' . $nid);
  };
  // Text blocks, and link fields on blocks and paragraphs (Andover Newton's
  // annual report cards store internal:/node/1117). Current tables before
  // revision tables, so the counts aren't doubled.
  $targets = ['current' => [['block_content__field_text', 'field_text_value']], 'revision' => [['block_content_revision__field_text', 'field_text_value']]];
  $link_columns = $db->query("SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE()
    AND column_name LIKE :uri AND (table_name LIKE :b OR table_name LIKE :p)", [':uri' => '%\\_uri', ':b' => 'block\\_content%', ':p' => 'paragraph%'])->fetchAll();
  foreach ($link_columns as $col) {
    $targets[str_contains($col->t, '_revision__') ? 'revision' : 'current'][] = [$col->t, $col->c];
  }
  foreach ($targets as $set => $list) {
    if ($set === 'revision') {
      [$counted, $listed, $dropped, $webform_counted] = [$renumbered, $unmigrated, $unlinked, $webform_links];
    }
    foreach ($list as [$table, $column]) {
      if (!$db->schema()->tableExists($table)) {
        continue;
      }
      $rows = $db->query("SELECT entity_id, revision_id, delta, $column AS v FROM {{$table}} WHERE $column LIKE :n", [':n' => '%/node/%'])->fetchAll();
      foreach ($rows as $r) {
        if (str_ends_with($column, '_uri')) {
          // A link field can't keep text without its link: one with no D7
          // alias is left as is (listed).
          $new = preg_match('#^internal:/node/(\d+)/?([?\#].*)?$#', (string) $r->v, $m) && is_string($path = $to_page((int) $m[1], FALSE)) ? 'internal:' . $path . ($m[2] ?? '') : $r->v;
        }
        else {
          $new = HtmlToLayoutBuilder::remapNodeLinks((string) $r->v, $to_page);
        }
        if ($new !== $r->v) {
          $db->update($table)->fields([$column => $new])
            ->condition('entity_id', $r->entity_id)->condition('revision_id', $r->revision_id)->condition('delta', $r->delta)->execute();
        }
      }
    }
  }
  // Michael's ruling (Dec 8): one note per form linked on the old site, for
  // the owner hand-off's "Very important" section (poc/handoff.py).
  foreach ($old_site_forms as $form_url => $c) {
    $out['notes'][] = "Form link to the old site: $form_url ($c link" . ($c === 1 ? '' : 's') . "): links to a form on the old site; rebuild the form (Microsoft Forms or Qualtrics) and replace this link.";
  }
  if ($webform_counted = $webform_counted ?? $webform_links) {
    Cache::invalidateTags(['rendered', 'block_content_view']);
    $out['notes'][] = "Links to D7 webforms (not rebuilt): $webform_counted lost the link, text kept.";
  }
  if (!empty($counted) || !empty($listed)) {
    Cache::invalidateTags(['rendered', 'block_content_view']);
    $out['notes'][] = "Links to D7 node numbers: $counted now point at the migrated page" . ($listed ? '; links to ' . count($listed) . ' D7 nodes that did not migrate point at their D7 address and 404 until that type migrates'
      . (!empty($dropped) ? ' (' . count($dropped) . ' with no D7 address lost the link, text kept)' : '') . ': /node/' . implode(', /node/', array_slice(array_keys($listed), 0, 10)) . (count($listed) > 10 ? ', ...' : '') : '') . '.';
  }

  // --- Landing pages' hand-picked pages (Michael, chat 2026-11-13,
  // andovernewton People & Impact): the converter placed a pages View filtered
  // by the landing page's own tag; tag each picked page with it here, once
  // every page exists.
  $tagged = 0;
  // Loop board (Michael, 2026-12-21, call-collection-lists): each record a
  // D7 term-narrowed list showed gets the category or tag its View lists.
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.term_lists', []) as $tl) {
    $tl_n = 0;
    // A member's list (call-author-pages) names its D7 pages outright.
    $tl_d7 = isset($tl['nids']) ? array_map('intval', (array) $tl['nids']) : $d7->query('SELECT DISTINCT n.nid FROM {node} n JOIN {taxonomy_index} ti ON ti.nid = n.nid WHERE n.type = :t AND n.status = 1 AND ti.tid IN (:tids[])', [':t' => $tl['type'], ':tids[]' => array_map('intval', $tl['tids'] ?? $tl['d7'])])->fetchCol();
    foreach ($tl_d7 as $tl_nid) {
      $tl_new = $node_for((int) $tl_nid);
      $tl_node = $tl_new ? \Drupal::entityTypeManager()->getStorage('node')->load($tl_new) : NULL;
      if (!$tl_node || !$tl_node->hasField($tl['field'])) {
        continue;
      }
      $tl_have = array_map('intval', array_column($tl_node->get($tl['field'])->getValue(), 'target_id'));
      $tl_save = FALSE;
      if (!in_array((int) $tl['tid'], $tl_have, TRUE)) {
        $tl_node->get($tl['field'])->appendItem(['target_id' => (int) $tl['tid']]);
        $tl_save = TRUE;
      }
      // D7 showed each record's write-up in the list; the list rows show the
      // teaser text, so a record without one takes its D7 text (cut at a
      // sentence near 600 characters).
      if ($tl_node->hasField('field_teaser_text') && trim(strip_tags((string) $tl_node->get('field_teaser_text')->value)) === '') {
        $tl_body = (string) $d7->query("SELECT body_value FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => (int) $tl_nid])->fetchField();
        $tl_text = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', html_entity_decode(strip_tags(str_replace('</p>', '</p> ', $tl_body)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (mb_strlen($tl_text) > 600) {
          $tl_cut = mb_strrpos(mb_substr($tl_text, 0, 600), '. ');
          $tl_text = $tl_cut ? mb_substr($tl_text, 0, $tl_cut + 1) : mb_substr($tl_text, 0, 600) . '...';
        }
        if ($tl_text !== '') {
          $tl_node->set('field_teaser_text', ['value' => '<p>' . htmlspecialchars($tl_text, ENT_NOQUOTES) . '</p>', 'format' => 'basic_html']);
          $tl_save = TRUE;
        }
      }
      // Loop board call-highlights-list (Michael, 2026-12-22, "List mode
      // with photos"): D7 showed each record's own photo, so a record with no
      // teaser image takes the first image its D7 node carried (Meg Urry's
      // highlights).
      if ($tl_node->hasField('field_teaser_media') && $tl_node->get('field_teaser_media')->isEmpty()) {
        static $tl_image_fields;
        $tl_image_fields ??= $d7->query("SELECT field_name FROM {field_config} WHERE type = 'image' AND deleted = 0 ORDER BY id")->fetchCol();
        foreach ($tl_image_fields as $tl_if) {
          if (!preg_match('/^[a-z0-9_]+$/', (string) $tl_if) || !$d7->schema()->tableExists("field_data_$tl_if")) {
            continue;
          }
          $tl_fid = (int) $d7->query("SELECT {$tl_if}_fid FROM {field_data_$tl_if} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => (int) $tl_nid])->fetchField();
          if ($tl_fid && ($tl_mid = $lookup('migrate_map_spike_media', $tl_fid))) {
            $tl_node->set('field_teaser_media', ['target_id' => (int) $tl_mid]);
            $tl_save = TRUE;
            break;
          }
        }
      }
      if ($tl_save) {
        $tl_node->save();
      }
      $tl_n++;
    }
    $tl_term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load((int) $tl['tid']);
    $out['notes'][] = sprintf('List of D7 %s by term: %d record(s) given the %s "%s" its View lists (call-collection-lists).', $tl['type'], $tl_n, $tl['field'] === 'field_category' ? 'category' : 'tag', $tl_term ? $tl_term->label() : $tl['tid']);
  }
  \Drupal::state()->delete('ys_migrate_spike.term_lists');
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.featured_pages', []) as $tid => $ref) {
    $field = (string) ($ref['field'] ?? '');
    if (!preg_match('/^field_[a-z0-9_]+$/', $field)) {
      continue;
    }
    foreach ($d7->query("SELECT {$field}_target_id FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => (int) ($ref['nid'] ?? 0)])->fetchCol() as $d7_nid) {
      $page = ($nid = $node_for($d7_nid)) ? \Drupal::entityTypeManager()->getStorage('node')->load($nid) : NULL;
      if (!$page || $page->bundle() !== 'page' || !$page->hasField('field_tags')) {
        continue;
      }
      $tids = array_column($page->get('field_tags')->getValue(), 'target_id');
      if (!in_array((string) $tid, array_map('strval', $tids), TRUE)) {
        $page->get('field_tags')->appendItem(['target_id' => (int) $tid]);
        $page->save();
        $tagged++;
      }
    }
  }
  if ($tagged) {
    $out['notes'][] = "Landing pages: tagged $tagged hand-picked pages so each landing page's pages View lists them (A to Z, not D7's order).";
  }

  // --- Demo board (Michael, Dec 8, Chubb homepage News): a list of only some
  // of the site's post types (news, not fellows) is filtered by a post
  // category named after them; tag those posts with it here.
  foreach ((array) \Drupal::state()->get('ys_migrate_spike.post_type_categories', []) as $tid => $types) {
    $count = 0;
    foreach ($d7->query('SELECT nid FROM {node} WHERE type IN (:t[]) AND status = 1', [':t[]' => array_values((array) $types)])->fetchCol() as $d7_nid) {
      $post = ($nid = $node_for($d7_nid)) ? \Drupal::entityTypeManager()->getStorage('node')->load($nid) : NULL;
      if (!$post || $post->bundle() !== 'post' || !$post->hasField('field_category')) {
        continue;
      }
      $have = array_map('intval', array_column($post->get('field_category')->getValue(), 'target_id'));
      if (!in_array((int) $tid, $have, TRUE)) {
        $post->get('field_category')->appendItem(['target_id' => (int) $tid]);
        $post->save();
        $count++;
      }
    }
    $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load($tid);
    $out['notes'][] = sprintf('Post lists of only %s: %d post(s) tagged with the category "%s", and those lists show only it (the site has other post types).', implode(', ', (array) $types), $count, $term ? $term->label() : $tid);
  }

  // --- Rule gaps (Michael, 2026-12-03, empty-upcoming-events): a site with
  // no published upcoming events gets its upcoming-events lists as past
  // events, newest first, with the same display and count. A page that
  // already shows a past list (a calendar landing page) keeps its upcoming
  // list, which shows its own empty message.
  $list_nodes = static function () use ($db): array {
    if (!$db->schema()->tableExists('node__layout_builder__layout')) {
      return [];
    }
    $q = $db->select('node__layout_builder__layout', 'l')->fields('l', ['entity_id'])->distinct();
    $or = $q->orConditionGroup();
    foreach (['inline_block:view', 'inline_block:resource_view', 'inline_block:event_', 'inline_block:post_', 'inline_block:page_', 'inline_block:profile_', 'inline_block:resource_'] as $id) {
      $or->condition('l.layout_builder__layout_section', '%' . $db->escapeLike($id) . '%', 'LIKE');
    }
    return \Drupal::entityTypeManager()->getStorage('node')->loadMultiple($q->condition($or)->execute()->fetchCol());
  };
  $list_params = static function ($block): ?array {
    foreach (['field_view_params', 'field_view_resource_params'] as $f) {
      if ($block->hasField($f) && !$block->get($f)->isEmpty()) {
        return json_decode((string) $block->get($f)->params, TRUE) ?: [];
      }
    }
    return NULL;
  };
  $block_store = \Drupal::entityTypeManager()->getStorage('block_content');
  if ($db->schema()->tableExists('node__field_event_date')) {
    $future = (int) $db->query("SELECT COUNT(*) FROM {node_field_data} n JOIN {node__field_event_date} e ON e.entity_id = n.nid
      WHERE n.type = 'event' AND n.status = 1 AND COALESCE(e.field_event_date_end_value, e.field_event_date_value) >= :now", [':now' => \Drupal::time()->getRequestTime()])->fetchField();
    $events = (int) $db->query("SELECT COUNT(*) FROM {node_field_data} WHERE type = 'event' AND status = 1")->fetchField();
    $flipped = [];
    if (!$future && $events) {
      foreach ($list_nodes() as $node) {
        if (!$node->hasField('layout_builder__layout')) {
          continue;
        }
        $upcoming = [];
        $has_past = FALSE;
        foreach ($node->get('layout_builder__layout')->getSections() as $section) {
          foreach ($section->getComponents() as $component) {
            $rev = (int) ($component->get('configuration')['block_revision_id'] ?? 0);
            $block = $rev ? $block_store->loadRevision($rev) : NULL;
            $params = $block ? $list_params($block) : NULL;
            if (!$params || (array) ($params['filters']['types'] ?? []) !== ['event']) {
              continue;
            }
            if (($params['filters']['event_time_period'] ?? 'future') === 'past') {
              $has_past = TRUE;
            }
            elseif (($params['filters']['event_time_period'] ?? 'future') === 'future') {
              $upcoming[] = [$block, $params];
            }
          }
        }
        if ($has_past) {
          continue;
        }
        foreach ($upcoming as [$block, $params]) {
          $params['filters']['event_time_period'] = 'past';
          $params['sort_by'] = 'field_event_date:DESC';
          $field = $block->hasField('field_view_params') ? 'field_view_params' : 'field_view_resource_params';
          $block->set($field, ['params' => json_encode($params)]);
          if ($block->hasField('field_heading') && !$block->get('field_heading')->isEmpty()) {
            $h = $block->get('field_heading')->getValue();
            $h[0]['value'] = preg_replace('/\bupcoming\b/i', 'Recent', (string) $h[0]['value']);
            $block->set('field_heading', $h);
          }
          $block->save();
          $flipped[] = sprintf('%s (%s)', $block->label(), $node->toUrl()->toString());
        }
      }
    }
    if ($flipped) {
      $out['notes'][] = 'No upcoming events when this site migrated, so these event lists show past events, newest first: ' . implode('; ', $flipped) . '. When you add upcoming events, switch each list back to Upcoming in its settings.';
    }
  }

  // --- Sparse teaser images (Michael, hub feedback 2026-10-27, music and
  // instrumentation): a list where most items have no teaser image shows a
  // row of empty image slots, so its teaser images go off.
  // Batch-2 calls board (Michael, 2026-10-29): judged by the list's first page
  // as D7 sorted it (sticky first, then newest), not by every item of the type:
  // Hebrew's /news has images on 8 of 17 posts, but on its 6 newest.
  $sticky = [];
  foreach ($d7->query('SELECT nid FROM {node} WHERE status = 1 AND sticky = 1')->fetchCol() as $d7_nid) {
    if ($nid = $node_for($d7_nid)) {
      $sticky[$nid] = TRUE;
    }
  }
  $has_teaser = $db->schema()->tableExists('node__field_teaser_media');
  $has_dates = $db->schema()->tableExists('node__field_event_date');
  $blocks = \Drupal::entityTypeManager()->getStorage('block_content');
  $off = [];
  foreach ($blocks->loadByProperties(['type' => 'view']) as $block) {
    $params = json_decode((string) $block->get('field_view_params')->params, TRUE) ?: [];
    $types = array_values(array_intersect((array) ($params['filters']['types'] ?? []), ['post', 'event', 'resource', 'page']));
    if (empty($params['field_options']['show_thumbnail']) || !$types) {
      continue;
    }
    $period = (string) ($params['filters']['event_time_period'] ?? '');
    $event = $types === ['event'] && $has_dates;
    $query = $db->select('node_field_data', 'n')->fields('n', ['nid', 'created'])->condition('n.status', 1)->condition('n.type', $types, 'IN');
    $query->leftJoin('node__field_publish_date', 'p', 'p.entity_id = n.nid');
    $query->addField('p', 'field_publish_date_value', 'pub');
    if ($has_teaser) {
      $query->leftJoin('node__field_teaser_media', 'm', 'm.entity_id = n.nid AND m.delta = 0');
      $query->addField('m', 'field_teaser_media_target_id', 'image');
    }
    if ($event) {
      $query->leftJoin('node__field_event_date', 'e', 'e.entity_id = n.nid AND e.delta = 0');
      $query->addField('e', 'field_event_date_value', 'start');
      if ($period === 'future' || $period === 'past') {
        $query->condition('e.field_event_date_end_value', \Drupal::time()->getRequestTime(), $period === 'future' ? '>=' : '<');
      }
    }
    if ($terms = array_filter((array) ($params['filters']['terms_include'] ?? []))) {
      $query->condition('n.nid', $db->select('taxonomy_index', 't')->fields('t', ['nid'])->condition('t.tid', $terms, 'IN'), 'IN');
    }
    $items = array_map(static fn($r) => [
      'sticky' => isset($sticky[$r->nid]),
      'sort' => $event ? (int) $r->start : ($r->pub ?? '') . '|' . str_pad((string) $r->created, 12, '0', STR_PAD_LEFT),
      'image' => !empty($r->image),
    ], $query->execute()->fetchAll());
    $per_page = ($d7_page_size[$block->id()] ?? 0) ?: (($params['display'] ?? '') === 'limit' ? (int) ($params['limit'] ?? 0) : 0) ?: 10;
    $share = HtmlToLayoutBuilder::firstPageImageShare($items, $per_page, !($event && $period === 'future'));
    if ($share < 0.5) {
      unset($params['field_options']['show_thumbnail']);
      // Michael (chat 2026-11-13): a news or page card grid with no images
      // reads better as a list.
      if (($params['view_mode'] ?? '') === 'card' && in_array($types, [['post'], ['page']], TRUE)) {
        $params['view_mode'] = 'list_item';
      }
      $block->set('field_view_params', ['params' => json_encode($params)])->save();
      $off[] = sprintf('%s (%d%% of the first %d %s items as D7 sorted them have one)', $block->label(), round($share * 100), min($per_page, count($items)), implode('/', $types));
    }
  }
  if ($off) {
    $out['notes'][] = 'Teaser images turned off on lists whose first page mostly has none: ' . implode('; ', $off) . '.';
  }

  // --- Empty filters (loop round 4, EPE Essay Library): a post, event or
  // resource list whose items have no category or no date offers no
  // Category or Year filter (it would read "No options available").
  $empty_filters = [];
  $filter_ids = [];
  foreach (['block_content__field_view_params', 'block_content__field_view_resource_params'] as $t) {
    if ($db->schema()->tableExists($t)) {
      $filter_ids = array_merge($filter_ids, $db->query("SELECT DISTINCT entity_id FROM {{$t}}")->fetchCol());
    }
  }
  $type_has = static function (array $types, string $table, string $column) use ($db): bool {
    return $db->schema()->tableExists($table) && (bool) $db->query("SELECT 1 FROM {{$table}} f JOIN {node_field_data} n ON n.nid = f.entity_id WHERE n.status = 1 AND n.type IN (:t[]) AND f.$column IS NOT NULL LIMIT 1", [':t[]' => $types])->fetchField();
  };
  foreach ($block_store->loadMultiple(array_unique($filter_ids)) as $block) {
    $params = $list_params($block);
    $types = array_values((array) ($params['filters']['types'] ?? []));
    $opts = (array) ($params['exposed_filter_options'] ?? []);
    if (!$params || !$types || array_diff($types, ['post', 'event', 'resource']) || (!isset($opts['show_category_filter']) && !isset($opts['show_year_filter']))) {
      continue;
    }
    $date_table = $types === ['event'] ? ['node__field_event_date', 'field_event_date_value'] : ['node__field_publish_date', 'field_publish_date_value'];
    [$params, $dropped] = HtmlToLayoutBuilder::withoutEmptyFilters($params, $type_has($types, 'node__field_category', 'field_category_target_id'), $type_has($types, ...$date_table));
    if ($dropped) {
      $field = $block->hasField('field_view_params') && !$block->get('field_view_params')->isEmpty() ? 'field_view_params' : 'field_view_resource_params';
      $block->set($field, ['params' => json_encode($params)])->save();
      $empty_filters[] = sprintf('%s (%s)', $block->label(), implode(' and ', $dropped));
    }
  }
  if ($empty_filters) {
    $out['notes'][] = 'Filters with nothing to pick left off: ' . implode('; ', $empty_filters) . '.';
  }

  // --- Rule gaps (Michael, 2026-12-03, list-blocks): every list is the
  // platform's per-type list block (Posts, Events, Pages, Profiles or
  // Resources, in its card, condensed or list display), not the generic View
  // or Resource View block. Lists are built as View blocks above (so every
  // earlier rule still reads one shape) and switched here, last. A list with
  // no per-type equivalent (several types, a calendar) stays a View block and
  // is named in the hand-off notes. DAVE TO REVIEW: that the per-type blocks
  // honor every params key the View block did (pager, exposed filters, terms).
  $bundles = \Drupal::service('entity_type.bundle.info')->getBundleInfo('block_content');
  $switched = 0;
  $kept_views = [];
  foreach ($list_nodes() as $node) {
    if (!$node->hasField('layout_builder__layout')) {
      continue;
    }
    $sections = $node->get('layout_builder__layout')->getSections();
    $changed = FALSE;
    foreach ($sections as $section) {
      foreach ($section->getComponents() as $component) {
        $conf = $component->get('configuration');
        if (!in_array($conf['id'] ?? '', ['inline_block:view', 'inline_block:resource_view'], TRUE)) {
          continue;
        }
        $old = $block_store->loadRevision((int) ($conf['block_revision_id'] ?? 0));
        if (!$old) {
          continue;
        }
        $resource = $old->bundle() === 'resource_view';
        $params = $list_params($old) ?? [];
        $bundle = HtmlToLayoutBuilder::listBlockType($params, $resource);
        if (!$bundle || !isset($bundles[$bundle])) {
          $kept_views[] = sprintf('%s (%s)', $old->label(), $node->toUrl()->toString());
          continue;
        }
        // Loop round 11 (walpole Fellows' Bookshelf): the Resources list
        // block reads authors, publish date and publication name from
        // resource_field_options (yalesites-org/YaleSites-Internal#1723);
        // the Resource View kept them in field_options, so they never showed.
        if ($resource && method_exists(ViewsBasicManager::class, 'normalizeResourceParams')) {
          $params = ViewsBasicManager::normalizeResourceParams($params);
        }
        $fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('block_content', $bundle);
        $values = ['type' => $bundle, 'info' => $old->label(), 'reusable' => FALSE, 'field_view_params' => ['params' => json_encode($params)]];
        foreach (['field_heading', 'field_heading_links', 'field_padding_options'] as $f) {
          if (isset($fields[$f]) && $old->hasField($f) && !$old->get($f)->isEmpty()) {
            $values[$f] = $old->get($f)->getValue();
          }
        }
        $new = $block_store->create($values);
        $new->save();
        $conf['id'] = "inline_block:$bundle";
        $conf['block_revision_id'] = $new->getRevisionId();
        $component->setConfiguration($conf);
        $changed = TRUE;
        $switched++;
      }
    }
    if ($changed) {
      $node->set('layout_builder__layout', $sections);
      $node->save();
    }
  }
  if ($switched) {
    $out['notes'][] = "Lists: $switched built with the per-type list blocks (Posts, Events, Pages, Profiles, Resources) instead of the generic View block.";
  }
  if ($kept_views) {
    $out['notes'][] = 'Lists kept as the generic View block (no per-type list block fits them; check each): ' . implode('; ', $kept_views) . '.';
  }
}

print json_encode($out) . "\n";
