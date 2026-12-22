<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (day board 2026-10-24): D7 post fields with no YaleSites home.
 *
 * Michael: fields D7 shows on a post that no YaleSites post field holds come
 * over as labeled lines in the body (an author line at the top, the rest at
 * the bottom), and D7 topic tags become post tags (environment-review's
 * articles: author, citation with its DOI link, image credit, story tags).
 * Labels are D7's own, and only when D7 showed them (no-new-content rule).
 *
 * Returns ['top' => html, 'bottom' => html, 'tags' => [names]].
 *
 * @code
 * _extra:
 *   plugin: spike_extra_fields
 *   source: [nid, type]
 *   skip: [field_date, field_author, field_link_to_external_story]
 * @endcode
 */
#[MigrateProcess(id: 'spike_extra_fields')]
class ExtraFields extends ProcessPluginBase {

  /**
   * Field types that read as a line of text.
   */
  private const TEXT_TYPES = ['text', 'text_long', 'text_with_summary', 'link_field', 'email', 'list_text', 'list_integer', 'number_integer', 'number_decimal', 'number_float', 'datetime', 'date', 'datestamp'];

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$nid, $type] = array_pad((array) $value, 2, '');
    // Profiles (Michael, 2026-10-24 evening): the D7 user's fields, all as
    // lines above the bio, terms included (they aren't post topics there).
    $entity = (string) ($this->configuration['entity_type'] ?? 'node');
    if ($entity === 'user') {
      $type = 'user';
    }
    // Hub feedback (2026-10-27): person nodes become profiles too.
    $profile = $entity === 'user' || !empty($this->configuration['profile']);
    $out = ['top' => '', 'bottom' => '', 'tags' => [], 'category' => [], 'sections' => ''];
    // Michael (chat, 2026-12-15, funding.yale.edu): the Fellowships family's
    // homepage fields are its banner and panels (HtmlToLayoutBuilder), not
    // lines or a Gallery under the body.
    if ($entity === 'node' && $nid !== '' && $nid !== NULL) {
      try {
        if (D7Context::homePanels((int) $nid) !== NULL) {
          return $out;
        }
      }
      catch (\Exception) {
      }
    }
    // Courses ruling (2026-10-25): on pages, only the D7 types mapped to
    // pages get their extra fields (a course's term, instructor, times);
    // D7 basic pages and homepage nodes keep their own handling.
    // Parity scan (2026-11-03, Green Chemistry): their field collections
    // still come, as text under the body (the homepage's four tiles, the
    // About page's boxed lists), since nothing else carries them.
    $collections_only = !empty($this->configuration['page_types_only'])
      && !in_array((string) $type, TypeMap::pageTypes((array) \Drupal::state()->get('ys_migrate_spike.type_map', [])), TRUE);
    try {
      $db = D7Context::db();
      $instances = $db->query("SELECT i.field_name, i.data, c.type, c.data cdata, c.cardinality FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = :e AND i.bundle = :b AND i.deleted = 0", [':e' => $entity, ':b' => (string) $type])->fetchAll();
    }
    catch (\Exception) {
      return $out;
    }
    // Michael (approvals board, 2026-12-19): a Resource type's long text
    // fields with no Resource home are labeled sections under the body.
    if (!empty($this->configuration['resource_picks']) && $entity === 'node') {
      $picks = \Drupal::state()->get('ys_migrate_spike.resource_types', [])[(string) $type] ?? NULL;
      if (is_array($picks)) {
        $field_types = [];
        $shown = [];
        foreach ($instances as $i) {
          $field_types[(string) $i->field_name] = (string) $i->type;
          $data = @unserialize((string) $i->data, ['allowed_classes' => FALSE]) ?: [];
          $shown[(string) $i->field_name] = ['label' => trim((string) ($data['label'] ?? '')), 'shown' => FieldShown::shown($data)];
        }
        $sections = [];
        foreach (TypeMap::sectionFields($field_types, $picks) as $sf) {
          if (!$shown[$sf]['shown'] || !preg_match('/^[a-z0-9_]+$/', $sf)) {
            continue;
          }
          try {
            $values = $db->query("SELECT {$sf}_value FROM {field_data_$sf} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => (int) $nid])->fetchCol();
          }
          catch (\Exception) {
            continue;
          }
          $sections[] = ['label' => $shown[$sf]['label'], 'values' => $values];
        }
        $out['sections'] = self::sectionsHtml($sections);
      }
    }
    $skip = array_merge(['body'], (array) ($this->configuration['skip'] ?? []));
    // Publications ruling (2026-12-18): a term field the publications rule
    // reads as authors (Tropical Resources' "Authors") isn't a topic.
    if (!empty($this->configuration['resource_picks'])) {
      $skip = array_merge($skip, array_map('strval', (array) ((\Drupal::state()->get('ys_migrate_spike.resource_types', [])[(string) $type] ?? [])['authors'] ?? [])));
    }
    // Event-like ruling (Michael, 2026-12-18): the date field an event-like
    // type's start came from is the event date, not a line.
    $skip[] = (string) (((array) \Drupal::state()->get('ys_migrate_spike.event_date_fields', []))[(string) $type] ?? '');
    $page_mode = !empty($this->configuration['page_types_only']);
    if ($page_mode) {
      // The field a page-like type keeps its text in is the body (PageBody).
      $skip[] = (string) (\Drupal::state()->get('ys_migrate_spike.page_body', [])[$type] ?? '');
    }
    if (!empty($this->configuration['profile']) && $entity === 'node') {
      $skip = array_merge($skip, array_values(array_filter(PersonNode::picks((string) $type))));
    }
    $fields = [];
    // Loop round 7 (wggc papers): a page-like type's own image and file
    // fields D7 showed (the paper's photo above its text, the PDF link) were
    // dropped; only galleries came over.
    $lead_images = [];
    $file_fields = [];
    foreach ($instances as $i) {
      $data = @unserialize((string) $i->data, ['allowed_classes' => FALSE]) ?: [];
      if (in_array($i->field_name, $skip, TRUE) || !FieldShown::shown($data)) {
        continue;
      }
      if ($page_mode && !$collections_only && $entity === 'node') {
        if ($i->type === 'image' && (int) $i->cardinality === 1) {
          $lead_images[] = (string) $i->field_name;
        }
        elseif ($i->type === 'file') {
          $file_fields[] = ['name' => (string) $i->field_name, 'label' => ($data['display']['default']['label'] ?? 'above') === 'hidden' ? '' : trim((string) ($data['label'] ?? ''))];
        }
      }
      // Rule gaps (Michael, 2026-12-03, terms): every migrated node keeps its
      // D7 terms as real terms, pages included.
      $term_field = $i->type === 'taxonomy_term_reference' && !$profile;
      // Nursing-notes board (Michael, 2026-12-21, hand-picked-cards-placed):
      // items D7 draws in place (a homepage's picked cards) come over on
      // pages and homepage nodes alike.
      $picked = $page_mode && $i->type === 'entityreference' && ($data['display']['default']['type'] ?? '') === 'entityreference_entity_view';
      if (!$term_field && !$picked && (in_array($i->type, ['field_collection', 'paragraphs'], TRUE) ? !$page_mode : ($collections_only || (!in_array($i->type, ['taxonomy_term_reference', 'entityreference'], TRUE) && !in_array($i->type, self::TEXT_TYPES, TRUE))))) {
        continue;
      }
      $fields[] = [
        'name' => $i->field_name,
        'type' => $i->type,
        'label' => ($data['display']['default']['label'] ?? 'above') === 'hidden' ? '' : trim((string) ($data['label'] ?? '')),
        'weight' => (int) ($data['display']['default']['weight'] ?? 0),
        'entity' => $entity,
        'allowed' => (@unserialize((string) $i->cdata, ['allowed_classes' => FALSE]) ?: [])['settings']['allowed_values'] ?? [],
        'link_pages' => $page_mode,
        'cardinality' => (int) ($i->cardinality ?? -1),
        'widget' => (string) ($data['widget']['type'] ?? ''),
        'view_mode' => ($data['display']['default']['type'] ?? '') === 'entityreference_entity_view' ? (string) ($data['display']['default']['settings']['view_mode'] ?? 'default') : '',
        'number' => str_starts_with((string) $i->type, 'number_') ? ['display' => (array) ($data['display']['default']['settings'] ?? []), 'instance' => (array) ($data['settings'] ?? [])] : NULL,
      ];
    }
    // Loop round 8 (naturewalk trees): D7 drew a page-like type's fields in
    // its field groups (Basic Information, Location, Bark, Research), in the
    // groups' order, each fieldset under its label. A field's own weight
    // counts only inside its group, so sorting by it alone mixed the groups.
    $grouped = [];
    if ($page_mode && $entity === 'node' && !$profile) {
      try {
        $grouped = self::groupKeys(self::fieldGroups((string) $type), array_column($fields, 'weight', 'name'));
      }
      catch (\Exception) {
      }
    }
    foreach ($fields as &$f) {
      // Keys of one length: PHP compares shorter arrays as smaller first.
      $f['key'] = array_pad($grouped[$f['name']]['key'] ?? [$f['weight']], 4, 0);
      $f['heading'] = $grouped[$f['name']]['heading'] ?? '';
    }
    unset($f);
    usort($fields, static fn($a, $b) => $a['key'] <=> $b['key']);
    // A group's heading goes over the first field of it that shows anything.
    $mark = 0;
    $mark_heading = '';
    $current = '';
    $flush = static function () use (&$out, &$mark, &$mark_heading, &$current): void {
      if (strlen($out['bottom']) <= $mark) {
        return;
      }
      if ($mark_heading !== '' && $mark_heading !== $current) {
        $out['bottom'] = substr($out['bottom'], 0, $mark) . '<h2>' . htmlspecialchars($mark_heading, ENT_NOQUOTES) . '</h2>' . substr($out['bottom'], $mark);
      }
      $current = $mark_heading;
    };
    foreach ($fields as $f) {
      $flush();
      $mark = strlen($out['bottom']);
      $mark_heading = $f['heading'];
      // Nursing-notes board (Michael, 2026-12-21, page-field-boxes-as-shown):
      // a field D7 also places as a sidebar box (Related Links, the contact
      // box) comes over once, in that box (HtmlToLayoutBuilder), not again
      // as a line under the body.
      if ($entity === 'node' && $f['type'] !== 'taxonomy_term_reference') {
        try {
          if (D7Context::fieldIsFieldblock((string) $type, $f['name'], D7Context::SIDEBAR_REGIONS)) {
            continue;
          }
        }
        catch (\Exception) {
        }
      }
      if ($f['type'] === 'field_collection') {
        // Live check (2026-11-13, andovernewton homepage): a collection D7
        // also places as a field block (the About, Academics, People tiles)
        // already comes over there; printing it under the body doubled it.
        if (D7Context::fieldIsFieldblock((string) $type, $f['name'])) {
          continue;
        }
        try {
          $out['bottom'] .= self::collectionHtml($f['name'], (int) $nid);
        }
        catch (\Exception) {
        }
        continue;
      }
      // Michael (chat 2026-11-13, andovernewton Faculty & Staff): a D7
      // paragraphs list (a heading per group, then its people) comes over as
      // that heading and those people, so the people list rules build the
      // profiles and a profile View per group.
      if ($f['type'] === 'paragraphs') {
        // A people list the runner already planned (detect_lists.py) is built
        // as profiles from the plan; don't print it a second time.
        if (isset(HtmlToLayoutBuilder::listPlan()[(string) $nid])) {
          continue;
        }
        try {
          $out['bottom'] .= self::paragraphsHtml($f['name'], (int) $nid);
        }
        catch (\Exception) {
        }
        continue;
      }
      // Michael (chat, 2026-12-14, yale.edu): a page's picked sections are
      // built as blocks in place (HtmlToLayoutBuilder::sectionParts()).
      if ($page_mode && $f['type'] === 'entityreference' && in_array($f['name'], D7Context::SECTION_FIELDS, TRUE) && D7Context::sectionSite()) {
        try {
          $out['bottom'] .= self::sectionMarkers($f['name'], (int) $nid);
        }
        catch (\Exception) {
        }
        continue;
      }
      // Nursing-notes board (Michael, 2026-12-21, hand-picked-cards-placed,
      // replaces landing-featured-pages-view): items D7 draws in place come
      // over hand-placed, in D7's order, with D7's words, photo and button.
      if ($page_mode && $f['type'] === 'entityreference' && $f['view_mode'] !== '') {
        try {
          $refs = D7Context::db()->query("SELECT {$f['name']}_target_id FROM {field_data_{$f['name']}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => (int) $nid])->fetchCol();
          $picked = D7Context::pickedHtml(array_map('intval', $refs), $f['view_mode'], TRUE);
          // call-home-cards-heading: on the homepage, a title D7's layout
          // draws right above the cards is their heading.
          if ($picked !== '' && D7Context::isFrontPath('node/' . (int) $nid) && D7Context::dsTitleBeforeField((string) $type, $f['name'])) {
            $ntitle = trim(html_entity_decode((string) D7Context::db()->query('SELECT title FROM {node} WHERE nid = :n', [':n' => (int) $nid])->fetchField()));
            $picked = $ntitle !== '' ? '<h2>' . htmlspecialchars($ntitle, ENT_NOQUOTES) . '</h2>' . $picked : $picked;
          }
          $out['bottom'] .= $picked;
        }
        catch (\Exception) {
        }
        continue;
      }
      // Michael (chat 2026-11-13, andovernewton People & Impact): a landing
      // page's hand-picked pages are a View of those pages, not a link list.
      if ($page_mode && $f['type'] === 'entityreference' && ($marker = self::featuredPagesMarker($f['name'], (int) $nid)) !== '') {
        $out['bottom'] .= $marker;
        continue;
      }
      try {
        $values = self::values($f, (int) $nid);
      }
      catch (\Exception) {
        continue;
      }
      if (!$values) {
        continue;
      }
      if ($f['type'] === 'taxonomy_term_reference') {
        // An author kept as a term (environment-review's authorslug) is the
        // byline, not a topic.
        // Rule gaps (Michael, 2026-12-03, terms): pages keep their terms as
        // terms too (no more "Label: term" lines), each vocabulary to Tags or
        // Category (termTarget()).
        if (!$profile && !self::isByline($f)) {
          [$vocab, $vocab_label, $count] = self::vocabulary($f['name']);
          $target = self::termTarget($f['cardinality'], $count, $f['widget']);
          array_push($out[$target], ...$values);
          $seen = (array) \Drupal::state()->get('ys_migrate_spike.vocab_targets', []);
          if ($vocab !== '' && !isset($seen[$vocab])) {
            $seen[$vocab] = ['label' => $vocab_label, 'target' => $target];
            \Drupal::state()->set('ys_migrate_spike.vocab_targets', $seen);
          }
          continue;
        }
        $values = array_map(static fn($v) => htmlspecialchars($v, ENT_NOQUOTES), $values);
      }
      // Ask-once-then-rule (2026-10-27): a page-like type's list of
      // featured pages (andover newton's landing pages) reads as a list.
      $out[$profile || self::isByline($f) ? 'top' : 'bottom'] .= $page_mode && count($values) > 1 && $f['type'] === 'entityreference'
        ? self::listLine($f['label'], $values) : self::line($f['label'], $values);
    }
    $flush();
    $gallery = $page_mode && (\Drupal::state()->get('ys_migrate_spike.listed_types', [])[(string) $type] ?? '') === 'gallery';
    if ($lead_images && !$gallery) {
      try {
        $out['top'] = self::galleryHtml($lead_images, (int) $nid) . $out['top'];
      }
      catch (\Exception) {
      }
    }
    foreach ($file_fields as $ff) {
      try {
        if ($links = self::fileLinks($ff['name'], (int) $nid)) {
          $out['bottom'] .= self::line($ff['label'], $links);
        }
      }
      catch (\Exception) {
      }
    }
    // Batch-3 calls board (Michael, 2026-11-02, menu-linked-views-pages): a
    // listed type with a multi-image field (eall's galleries) shows those
    // images under the body; three or more become a Gallery block.
    if ($gallery) {
      try {
        $out['bottom'] .= self::galleryHtml(array_values(array_filter(array_map(static fn($i) => $i->type === 'image' ? (string) $i->field_name : '', $instances))), (int) $nid);
      }
      catch (\Exception) {
      }
    }
    $out['tags'] = array_values(array_unique($out['tags']));
    $out['category'] = array_values(array_unique($out['category']));
    return $out;
  }

  /**
   * Labeled sections: each field's label as a heading, then its text.
   *
   * Michael (approvals board, 2026-12-19): long text fields of a Resource
   * type with no Resource home come under the body this way. A field with
   * no text on the node adds nothing; plain text is a paragraph.
   *
   * @param array $sections
   *   Each ['label' => field label, 'values' => [D7 text values]].
   */
  public static function sectionsHtml(array $sections): string {
    $html = '';
    foreach ($sections as $section) {
      $parts = [];
      foreach ((array) ($section['values'] ?? []) as $v) {
        $v = trim((string) $v);
        if (preg_replace('/[\s\x{00a0}]+/u', '', strip_tags(html_entity_decode($v, ENT_QUOTES | ENT_HTML5))) === '') {
          continue;
        }
        $parts[] = preg_match('/^\s*</', $v) ? $v : '<p>' . str_replace("\n", '<br>', str_replace("\r", '', htmlspecialchars($v, ENT_NOQUOTES))) . '</p>';
      }
      if (!$parts) {
        continue;
      }
      $label = trim((string) ($section['label'] ?? ''));
      $html .= ($label !== '' ? '<h2>' . htmlspecialchars($label, ENT_NOQUOTES) . '</h2>' : '') . implode('', $parts);
    }
    return $html;
  }

  /**
   * Tags or Category for a D7 vocabulary's terms.
   *
   * Rule gaps (Michael, 2026-12-03, terms): a single-select or small (15
   * terms or fewer) vocabulary that isn't free tagging reads like a section
   * or type, so Category; free tagging or a larger one is Tags. Unsure is
   * Tags.
   */
  public static function termTarget(int $cardinality, int $term_count, string $widget): string {
    if ($widget === 'taxonomy_autocomplete' || $term_count <= 0) {
      return 'tags';
    }
    return $cardinality === 1 || $term_count <= 15 ? 'category' : 'tags';
  }

  /**
   * A D7 term field's vocabulary: [machine name, label, term count].
   */
  private static function vocabulary(string $field): array {
    static $cache = [];
    if (isset($cache[$field])) {
      return $cache[$field];
    }
    $db = D7Context::db();
    $data = @unserialize((string) $db->query('SELECT data FROM {field_config} WHERE field_name = :f', [':f' => $field])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
    $machine = (string) ($data['settings']['allowed_values'][0]['vocabulary'] ?? '');
    $row = $machine !== '' ? $db->query('SELECT vid, name FROM {taxonomy_vocabulary} WHERE machine_name = :m', [':m' => $machine])->fetchAssoc() : NULL;
    $count = $row ? (int) $db->query('SELECT COUNT(*) FROM {taxonomy_term_data} WHERE vid = :v', [':v' => $row['vid']])->fetchField() : 0;
    return $cache[$field] = [$machine, (string) ($row['name'] ?? $machine), $count];
  }

  /**
   * One image-and-link tile as card HTML (cardPiece() reads it).
   *
   * The link's words are the card (its heading and link); the image is a
   * public D7 file.
   */
  public static function tileHtml(string $url, string $title, string $uri, string $alt): string {
    $title = trim(strip_tags(html_entity_decode($title)));
    if ($title === '') {
      $title = trim(preg_replace('#^https?://(www\.)?#', '', rtrim($url, '/')));
    }
    $img = '';
    if (str_starts_with($uri, 'public://')) {
      $rel = substr($uri, strlen('public://'));
      $img = '<img src="/sites/default/files/' . htmlspecialchars(implode('/', array_map('rawurlencode', explode('/', $rel))), ENT_QUOTES) . '" alt="' . htmlspecialchars(trim($alt) !== '' ? trim($alt) : $title, ENT_QUOTES) . '">';
    }
    return '<div>' . $img . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($title, ENT_NOQUOTES) . '</a></p></div>';
  }

  /**
   * A node's D7 paragraphs items, in order, as HTML.
   *
   * Each item's short text subfield is its heading (h2); its field collection
   * subfields follow as their items (collectionItemHtml()).
   */
  public static function paragraphsHtml(string $field, int $nid): string {
    $db = D7Context::db();
    $html = '';
    // Demo board (Michael, Dec 8, Environmental Humanities /about/programs):
    // items that are only an image and a link (D7's tiles) were dropped. In
    // a run they are Custom Cards: the image, the link's words as the card.
    $tiles = [];
    $flush = static function () use (&$tiles, &$html): void {
      if ($tiles) {
        $html .= '<div data-spike-cards="">' . implode('', $tiles) . '</div>';
        $tiles = [];
      }
    };
    foreach ($db->query("SELECT {$field}_value FROM {field_data_{$field}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol() as $item) {
      $bundle = (string) $db->query('SELECT bundle FROM {paragraphs_item} WHERE item_id = :i', [':i' => (int) $item])->fetchField();
      $subs = $db->query("SELECT i.field_name, c.type, i.data FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'paragraphs_item' AND i.bundle = :b AND i.deleted = 0", [':b' => $bundle])->fetchAll();
      usort($subs, static fn($a, $b) => ((@unserialize((string) $a->data, ['allowed_classes' => FALSE]) ?: [])['display']['default']['weight'] ?? 0) <=> ((@unserialize((string) $b->data, ['allowed_classes' => FALSE]) ?: [])['display']['default']['weight'] ?? 0));
      $types = array_column($subs, 'type');
      if (in_array('image', $types, TRUE) && in_array('link_field', $types, TRUE) && !array_intersect($types, ['text', 'text_long', 'text_with_summary', 'field_collection'])) {
        $img = NULL;
        $link = NULL;
        foreach ($subs as $sub) {
          $f = $sub->field_name;
          if ($sub->type === 'image' && !$img) {
            $img = $db->query("SELECT fm.uri, a.{$f}_alt AS alt FROM {field_data_$f} a JOIN {file_managed} fm ON fm.fid = a.{$f}_fid
              WHERE a.entity_type = 'paragraphs_item' AND a.entity_id = :i AND a.deleted = 0 ORDER BY a.delta LIMIT 1", [':i' => (int) $item])->fetchObject() ?: NULL;
          }
          if ($sub->type === 'link_field' && !$link) {
            $link = $db->query("SELECT {$f}_url AS url, {$f}_title AS title FROM {field_data_$f} WHERE entity_type = 'paragraphs_item' AND entity_id = :i AND deleted = 0 ORDER BY delta LIMIT 1", [':i' => (int) $item])->fetchObject() ?: NULL;
          }
        }
        if ($link && trim((string) $link->url) !== '') {
          $tiles[] = self::tileHtml((string) $link->url, (string) $link->title, $img ? (string) $img->uri : '', $img ? (string) $img->alt : '');
          continue;
        }
      }
      $flush();
      foreach ($subs as $sub) {
        $where = "WHERE entity_type = 'paragraphs_item' AND entity_id = :i AND deleted = 0 ORDER BY delta";
        if (in_array($sub->type, ['text', 'text_long'], TRUE)) {
          foreach ($db->query("SELECT {$sub->field_name}_value FROM {field_data_{$sub->field_name}} $where", [':i' => (int) $item])->fetchCol() as $v) {
            $v = trim((string) $v);
            $html .= $sub->type === 'text' && mb_strlen(strip_tags($v)) <= 120 ? '<h2>' . htmlspecialchars(strip_tags($v), ENT_NOQUOTES) . '</h2>' : $v;
          }
        }
        elseif ($sub->type === 'field_collection') {
          foreach ($db->query("SELECT {$sub->field_name}_value FROM {field_data_{$sub->field_name}} $where", [':i' => (int) $item])->fetchCol() as $ci) {
            $html .= '<div>' . D7Context::collectionItemHtml($sub->field_name, (int) $ci) . '</div>';
          }
        }
      }
    }
    $flush();
    return $html;
  }

  /**
   * A yale.edu page's picked sections, in order, as section markers.
   */
  public static function sectionMarkers(string $field, int $nid): string {
    $refs = D7Context::db()->query("SELECT {$field}_target_id FROM {field_data_{$field}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol();
    return implode('', array_map(static fn($r) => '<p>[[spike:section:' . (int) $r . ']]</p>', $refs));
  }

  /**
   * A landing page's hand-picked pages as a pages list marker, or ''.
   *
   * Michael (chat 2026-11-13): a View of the pages, tagged with the landing
   * page's own term in the post phase (site_settings.php). Only when there
   * are two or more and every one becomes a YaleSites page. Cards when most
   * of them have an image, like D7's tiles; a list otherwise.
   */
  public static function featuredPagesMarker(string $field, int $nid): string {
    $db = D7Context::db();
    $refs = array_map('intval', $db->query("SELECT {$field}_target_id FROM {field_data_{$field}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol());
    if (count($refs) < 2) {
      return '';
    }
    $map = (array) \Drupal::state()->get('ys_migrate_spike.type_map', []);
    $types = $db->query('SELECT nid, type FROM {node} WHERE nid IN (:n[])', [':n[]' => $refs])->fetchAllKeyed();
    foreach ($refs as $ref) {
      $t = (string) ($types[$ref] ?? '');
      if ($t === '' || ($t !== 'page' && ($map[$t] ?? '') !== 'page')) {
        return '';
      }
    }
    $with_image = 0;
    foreach ($refs as $ref) {
      foreach ($db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name WHERE i.entity_type = 'node' AND i.bundle = :b AND c.type = 'image' AND i.deleted = 0", [':b' => $types[$ref]])->fetchCol() as $f) {
        if ($db->query("SELECT 1 FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 LIMIT 1", [':n' => $ref])->fetchField()) {
          $with_image++;
          break;
        }
      }
    }
    $mode = $with_image * 2 >= count($refs) ? 'card' : 'list_item';
    return '<p>[[spike:pages:' . $field . '.' . $nid . ':' . $mode . '|]]</p>';
  }

  /**
   * The field's shown values on the node: plain text, a link, or term names.
   */

  /**
   * A node's items of a D7 field collection, in order, as HTML.
   *
   * Each item's shown subfields (D7Context::collectionItemHtml()): the first
   * short one is its heading, a multi-value text subfield is a list.
   */
  public static function collectionHtml(string $field, int $nid): string {
    $html = '';
    foreach (D7Context::db()->query("SELECT {$field}_value FROM {field_data_{$field}} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid])->fetchCol() as $item) {
      $html .= D7Context::collectionItemHtml($field, (int) $item);
    }
    return $html;
  }

  /**
   * A node's images in the given image fields, as <img> tags in a paragraph.
   *
   * The file URLs use /sites/default/files/, as D7Context::attachmentsHtml().
   */
  public static function galleryHtml(array $fields, int $nid): string {
    $imgs = '';
    foreach (self::galleryImages($fields, $nid) as $img) {
      $imgs .= '<img src="' . htmlspecialchars($img['src'], ENT_QUOTES) . '" alt="' . htmlspecialchars($img['alt'], ENT_QUOTES) . '">';
    }
    return $imgs !== '' ? "<div>$imgs</div>" : '';
  }

  /**
   * Links to a node's files in a D7 file field, as D7's file formatter drew.
   *
   * @return string[]
   *   Each an <a> to the file's /sites/default/files/ URL, named by its
   *   description or file name.
   */
  public static function fileLinks(string $field, int $nid): array {
    if (!preg_match('/^field_[a-z0-9_]+$/', $field)) {
      return [];
    }
    $db = D7Context::db();
    if (!$db->schema()->tableExists("field_data_$field")) {
      return [];
    }
    $desc = $db->schema()->fieldExists("field_data_$field", "{$field}_description") ? "a.{$field}_description" : "''";
    $links = [];
    foreach ($db->query("SELECT fm.uri, fm.filename, $desc AS description FROM {field_data_$field} a JOIN {file_managed} fm ON fm.fid = a.{$field}_fid
      WHERE a.entity_type = 'node' AND a.entity_id = :n AND a.deleted = 0 AND fm.uri LIKE 'public://%' ORDER BY a.delta", [':n' => $nid])->fetchAll() as $f) {
      $links[] = self::fileLink((string) $f->uri, (string) $f->filename, (string) $f->description);
    }
    return $links;
  }

  /**
   * One file link: its public URL, named by its description or file name.
   */
  public static function fileLink(string $uri, string $filename, string $description = ''): string {
    $rel = substr($uri, strlen('public://'));
    $url = '/sites/default/files/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
    $name = trim($description) !== '' ? trim($description) : $filename;
    return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($name, ENT_NOQUOTES) . '</a>';
  }

  /**
   * A node's images in the given image fields, in field and delta order.
   *
   * @return array
   *   Each: 'src' (a /sites/default/files/ URL) and 'alt'.
   */
  public static function galleryImages(array $fields, int $nid): array {
    $db = D7Context::db();
    $imgs = [];
    foreach ($fields as $field) {
      if (!preg_match('/^field_[a-z0-9_]+$/', $field) || !$db->schema()->tableExists("field_data_$field")) {
        continue;
      }
      foreach ($db->query("SELECT fm.uri, a.{$field}_alt AS alt FROM {field_data_$field} a JOIN {file_managed} fm ON fm.fid = a.{$field}_fid
        WHERE a.entity_type = 'node' AND a.entity_id = :n AND a.deleted = 0 AND fm.uri LIKE 'public://%' ORDER BY a.delta", [':n' => $nid])->fetchAll() as $img) {
        $rel = substr((string) $img->uri, strlen('public://'));
        $imgs[] = ['src' => '/sites/default/files/' . implode('/', array_map('rawurlencode', explode('/', $rel))), 'alt' => trim((string) $img->alt)];
      }
    }
    return $imgs;
  }

  /**
   *
   */
  private static function values(array $f, int $nid): array {
    $db = D7Context::db();
    $table = 'field_data_' . $f['name'];
    $n = $f['name'];
    if ($f['type'] === 'taxonomy_term_reference') {
      $names = $db->query("SELECT t.name FROM {{$table}} d JOIN {taxonomy_term_data} t ON t.tid = d.{$n}_tid
        WHERE d.entity_type = :e AND d.entity_id = :n AND d.deleted = 0 ORDER BY d.delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchCol();
      return array_values(array_filter(array_map(static fn($t) => trim(preg_replace('/[\s\x{00a0}]+/u', ' ', (string) $t)), $names)));
    }
    if ($f['type'] === 'entityreference') {
      // Day round 16 (environmentalfellows): "Contributing Fellow" names a
      // person node; D7 showed its title.
      $data = @unserialize((string) $db->query('SELECT data FROM {field_config} WHERE field_name = :f', [':f' => $n])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
      $target = (string) ($data['settings']['target_type'] ?? 'node');
      $ids = $db->query("SELECT {$n}_target_id FROM {{$table}} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchCol();
      if (!$ids || !in_array($target, ['node', 'user'], TRUE)) {
        return [];
      }
      $labels = $target === 'node'
        ? $db->query('SELECT nid, title FROM {node} WHERE nid IN (:ids[]) AND status = 1', [':ids[]' => $ids])->fetchAllKeyed()
        : $db->query('SELECT uid, name FROM {users} WHERE uid IN (:ids[])', [':ids[]' => $ids])->fetchAllKeyed();
      // On a page-like type, a referenced node that migrated links to its
      // D7 address (aliases carry over).
      $paths = [];
      if ($target === 'node' && !empty($f['link_pages'])) {
        $migrates = ['page', ...array_keys((array) \Drupal::state()->get('ys_migrate_spike.type_map', []))];
        foreach ($db->query('SELECT nid, type FROM {node} WHERE nid IN (:ids[]) AND status = 1', [':ids[]' => $ids])->fetchAllKeyed() as $rid => $rtype) {
          $alias = in_array($rtype, $migrates, TRUE) ? (string) $db->query('SELECT alias FROM {url_alias} WHERE source = :s ORDER BY pid DESC', [':s' => "node/$rid"])->fetchField() : '';
          if ($alias !== '') {
            $paths[$rid] = '/' . $alias;
          }
        }
      }
      return array_values(array_filter(array_map(static fn($id) => isset($labels[$id])
        ? (isset($paths[$id]) ? '<a href="' . htmlspecialchars($paths[$id], ENT_QUOTES) . '">' . htmlspecialchars((string) $labels[$id], ENT_NOQUOTES) . '</a>' : htmlspecialchars((string) $labels[$id], ENT_NOQUOTES))
        : '', $ids)));
    }
    if ($f['type'] === 'link_field') {
      $rows = $db->query("SELECT {$n}_url AS url, {$n}_title AS title FROM {{$table}} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchAll();
      return array_values(array_filter(array_map(static function ($r) {
        $url = trim((string) $r->url);
        if ($url === '') {
          return '';
        }
        $title = trim((string) $r->title) !== '' ? (string) $r->title : $url;
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($title, ENT_NOQUOTES) . '</a>';
      }, $rows)));
    }
    $col = $f['type'] === 'email' ? "{$n}_email" : "{$n}_value";
    if (in_array($f['type'], ['list_text', 'list_integer'], TRUE)) {
      // A list field shows its label for the stored key.
      $keys = $db->query("SELECT $col FROM {{$table}} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchCol();
      return array_values(array_filter(array_map(static fn($k) => htmlspecialchars((string) ($f['allowed'][$k] ?? $k), ENT_NOQUOTES), $keys)));
    }
    if (!empty($f['number'])) {
      $nums = $db->query("SELECT $col FROM {{$table}} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchCol();
      return array_values(array_filter(array_map(static fn($v) => htmlspecialchars(self::numberText((string) $v, $f['number']['display'], $f['number']['instance']), ENT_NOQUOTES), $nums), static fn($v) => $v !== ''));
    }
    if (in_array($f['type'], ['datetime', 'date', 'datestamp'], TRUE)) {
      $dates = $db->query("SELECT $col FROM {{$table}} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchCol();
      return array_values(array_filter(array_map(static function ($d) {
        $ts = is_numeric($d) ? (int) $d : strtotime((string) $d);
        // A year-only date ("Year joined") shows as the year.
        return $ts ? (preg_match('/-01-01([ T]00:00:00)?$/', (string) $d) ? date('Y', $ts) : date('F j, Y', $ts)) : '';
      }, $dates)));
    }
    $vals = $db->query("SELECT $col FROM {{$table}} WHERE entity_type = :e AND entity_id = :n AND deleted = 0 ORDER BY delta", [':n' => $nid, ':e' => $f['entity'] ?? 'node'])->fetchCol();
    return array_values(array_filter(array_map(static fn($v) => self::inline((string) $v), $vals), static fn($v) => $v !== ''));
  }

  /**
   * A D7 number field value as D7's formatter showed it.
   *
   * Loop round 8 (naturewalk trees): "Height: 5.85 m", "Tree ID: 195". The
   * display's scale and separators, then the field's prefix and suffix when
   * the display shows them.
   */
  public static function numberText(string $value, array $display, array $instance): string {
    if (trim($value) === '' || !is_numeric($value)) {
      return trim($value);
    }
    $scale = isset($display['scale']) ? (int) $display['scale'] : (str_contains($value, '.') ? strlen(substr(strrchr($value, '.'), 1)) : 0);
    $text = number_format((float) $value, $scale, (string) ($display['decimal_separator'] ?? '.'), (string) ($display['thousand_separator'] ?? ''));
    if (!empty($display['prefix_suffix'])) {
      // D7 prefixes and suffixes can hold singular|plural forms.
      // naturewalk's DBH suffix is " m <p>": D7 printed it as markup.
      $pick = static fn(string $s): string => preg_replace('/\s+/u', ' ', strip_tags(explode('|', $s)[(float) $value == 1.0 ? 0 : (str_contains($s, '|') ? 1 : 0)]));
      $text = trim($pick((string) ($instance['prefix'] ?? '')) . $text . $pick((string) ($instance['suffix'] ?? '')));
    }
    return $text;
  }

  /**
   * A D7 bundle's field groups on its default display, by group name.
   *
   * @return array
   *   name => ['label', 'weight', 'children', 'format'].
   */
  public static function fieldGroups(string $bundle, string $entity = 'node'): array {
    $db = D7Context::db();
    if (!$db->schema()->tableExists('field_group')) {
      return [];
    }
    $groups = [];
    foreach ($db->query("SELECT group_name, data FROM {field_group} WHERE entity_type = :e AND bundle = :b AND mode = 'default'", [':e' => $entity, ':b' => $bundle])->fetchAll() as $g) {
      $d = @unserialize((string) $g->data, ['allowed_classes' => FALSE]) ?: [];
      $groups[(string) $g->group_name] = [
        'label' => trim((string) ($d['label'] ?? '')),
        'weight' => (int) ($d['weight'] ?? 0),
        'children' => array_map('strval', (array) ($d['children'] ?? [])),
        'format' => (string) ($d['format_type'] ?? ''),
      ];
    }
    return $groups;
  }

  /**
   * Each grouped field's sort key and heading, from D7's field groups.
   *
   * The key is the weights from the outermost group in, then the field's
   * own weight is added by the caller's field list order (stable sort on
   * equal keys keeps it). A fieldset's label is the heading, except for the
   * group that holds the body: its fields follow the page text, which
   * already sits under the page title.
   *
   * @return array
   *   field name => ['key' => int[], 'heading' => string].
   */
  public static function groupKeys(array $groups, array $field_weights = []): array {
    $parent = [];
    foreach ($groups as $name => $g) {
      foreach ($g['children'] as $child) {
        $parent[$child] = $name;
      }
    }
    $out = [];
    foreach ($parent as $child => $group) {
      if (isset($groups[$child])) {
        continue;
      }
      $chain = [];
      for ($g = $group, $seen = []; $g !== NULL && isset($groups[$g]) && !isset($seen[$g]); $g = $parent[$g] ?? NULL) {
        $seen[$g] = TRUE;
        array_unshift($chain, $g);
      }
      if (!$chain) {
        continue;
      }
      $top = $groups[$chain[0]];
      $holds_body = in_array('body', $top['children'], TRUE);
      $out[$child] = [
        'key' => array_merge(array_map(static fn($g) => $groups[$g]['weight'], $chain), [$field_weights[$child] ?? 0]),
        'heading' => !$holds_body && $top['format'] === 'fieldset' ? $top['label'] : '',
      ];
    }
    return $out;
  }

  /**
   * A field value as inline HTML: links and emphasis kept, blocks flattened.
   */
  public static function inline(string $html): string {
    $html = preg_replace('#<(br|/p|/div|/li)\b[^>]*>#i', ' ', $html);
    $html = strip_tags($html, '<a><em><i><strong><b>');
    return trim(preg_replace('/\s+/u', ' ', $html));
  }

  /**
   * One labeled line: "<strong>Label:</strong> value; value".
   */
  public static function line(string $label, array $values): string {
    // Day round 18 (reflections): "By" + "By Teresa Berger" read "By: By".
    // A value that already starts with the label shows on its own.
    $label = rtrim($label, ': ');
    if ($label !== '' && $values && stripos(ltrim(strip_tags((string) $values[0])), $label) === 0) {
      $label = '';
    }
    return '<p>' . ($label !== '' ? '<strong>' . htmlspecialchars(rtrim($label, ': '), ENT_NOQUOTES) . ':</strong> ' : '') . implode('; ', $values) . '</p>';
  }

  /**
   * A labeled list: "<p><strong>Label:</strong></p><ul>...</ul>".
   *
   * Ask-once-then-rule (2026-10-27): andover newton's landing pages showed
   * their featured pages as tiles; they come over as a list of links.
   */
  public static function listLine(string $label, array $values): string {
    $label = rtrim($label, ': ');
    return ($label !== '' ? '<p><strong>' . htmlspecialchars($label, ENT_NOQUOTES) . ':</strong></p>' : '')
      . '<ul><li>' . implode('</li><li>', $values) . '</li></ul>';
  }

  /**
   * An author or byline field goes at the top of the post.
   */
  public static function isByline(array $f): bool {
    $text = $f['name'] . ' ' . $f['label'];
    // An author's note or bio is not the byline ("Contributor Note").
    return (bool) preg_match('/author|byline|writer|contribut(ing|or)\b/i', $text) && !preg_match('/note|bio|about/i', $text);
  }

}
