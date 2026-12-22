<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Loop board (Michael, 2026-12-21, call-author-pages "profiles").
 *
 * WGGC keeps its members as D7 login accounts with no people type: each has
 * a public page (title, address, email) listing the papers they wrote. Such
 * an account is a profile too, with its pages listed under it.
 *
 * part: type (source: [people type, uid]) gives the people type, or
 * "member" for a public account on a site that has no people types; an empty
 * result skips the row as before.
 * part: bio (source: [bio, uid, people type]) adds, for a member, a list of
 * the public pages they wrote (a pages View by a tag named after them; the
 * site settings step tags those pages).
 *
 * @code
 * _type:
 *   - { plugin: spike_public_member, source: ['field_people_type/0/value', uid], part: type }
 *   - { plugin: skip_on_empty, method: row }
 * @endcode
 */
#[MigrateProcess(id: 'spike_public_member', handle_multiples: TRUE)]
class PublicMember extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $value = array_values((array) $value);
    if (($this->configuration['part'] ?? 'type') === 'bio') {
      [$bio, $uid, $ptype] = $value + [NULL, 0, ''];
      // Everyone else keeps the bio exactly as it came (NULL included).
      if ((string) $ptype !== 'member' || !($list = self::authoredList((int) $uid))) {
        return $bio;
      }
      return (string) $bio . $list;
    }
    [$ptype, $uid] = $value + ['', 0];
    if (trim((string) $ptype) !== '') {
      return $ptype;
    }
    try {
      return self::isMember(D7Context::db(), (int) $uid) ? 'member' : '';
    }
    catch (\Exception) {
      return '';
    }
  }

  /**
   * Whether a D7 account is a public member page on a site with no people types.
   *
   * The site has no people type field, lists content by author and lets
   * visitors see accounts. The account has its own address, is active with a
   * last name and a detail (title, email, address or phone), and is the
   * account of that name with the most published content (WGGC has "madeleine.han@yale.edu" and
   * "Madeleine Han", both Madeleine Han).
   */
  public static function isMember($d7, int $uid): bool {
    static $site = [];
    $key = spl_object_id($d7);
    if (!isset($site[$key])) {
      // A site with the people type field (the Yale template's People), used
      // or not, keeps the old rule: editors there have accounts with emails.
      $typed = $d7->schema()->tableExists('field_data_field_people_type');
      $open = (bool) $d7->query("SELECT 1 FROM {role_permission} WHERE rid = 1 AND permission = 'access user profiles'")->fetchField();
      // And the site lists content by its author somewhere (WGGC's "Papers"
      // on each member page): caas also opens accounts to visitors, but its
      // accounts are ITS staff and editors, listed nowhere.
      $by_author = FALSE;
      if (!$typed && $open && $d7->schema()->tableExists('views_display')) {
        foreach ($d7->query('SELECT display_options FROM {views_display}')->fetchCol() as $opts) {
          $o = @unserialize((string) $opts, ['allowed_classes' => FALSE]) ?: [];
          if (self::listsByAuthor($o)) {
            $by_author = TRUE;
            break;
          }
        }
      }
      $site[$key] = ['ok' => $by_author && $d7->schema()->tableExists('field_data_field_lastname'), 'best' => NULL];
    }
    if (!$site[$key]['ok'] || $uid <= 0) {
      return FALSE;
    }
    if ($site[$key]['best'] === NULL) {
      $best = [];
      $details = [];
      foreach (['field_title' => 'value', 'field_email' => 'email', 'field_address' => 'value', 'field_phone' => 'value'] as $f => $col) {
        if ($d7->schema()->tableExists("field_data_$f")) {
          $details[] = "EXISTS (SELECT 1 FROM {field_data_$f} x WHERE x.entity_type = 'user' AND x.entity_id = u.uid AND x.{$f}_$col <> '')";
        }
      }
      if ($details) {
        $first = $d7->schema()->tableExists('field_data_field_firstname') ? "(SELECT f.field_firstname_value FROM {field_data_field_firstname} f WHERE f.entity_type = 'user' AND f.entity_id = u.uid LIMIT 1)" : "''";
        $rows = $d7->query("SELECT u.uid, u.name, $first AS fn, l.field_lastname_value AS ln, (SELECT COUNT(*) FROM {node} n WHERE n.uid = u.uid AND n.status = 1) AS made
          FROM {users} u JOIN {field_data_field_lastname} l ON l.entity_type = 'user' AND l.entity_id = u.uid
          WHERE u.uid > 0 AND u.status = 1 AND l.field_lastname_value <> ''
            AND EXISTS (SELECT 1 FROM {url_alias} a WHERE a.source = CONCAT('user/', u.uid)) AND (" . implode(' OR ', $details) . ')
          ORDER BY made DESC, u.uid ASC')->fetchAll();
        $best = self::pick(array_map(static fn($r) => (array) $r, $rows));
      }
      $site[$key]['best'] = array_flip($best);
    }
    return isset($site[$key]['best'][$uid]);
  }

  /**
   * Whether a D7 Views display takes an author (user id) as its argument.
   */
  public static function listsByAuthor(array $display_options): bool {
    foreach ((array) ($display_options['arguments'] ?? []) as $arg) {
      if (is_array($arg) && ($arg['field'] ?? '') === 'uid') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * One account per person: the one with the most published content.
   *
   * @param array $rows
   *   Rows with uid, name (account name), fn, ln and made (published count),
   *   most content first.
   *
   * @return int[]
   *   The account ids kept.
   */
  public static function pick(array $rows): array {
    $best = [];
    foreach ($rows as $r) {
      $name = mb_strtolower(trim(($r['fn'] ?? '') . ' ' . ($r['ln'] ?? '')));
      // An account named by its email address loses a tie to a named one.
      if (!isset($best[$name]) || ((int) $r['made'] === $best[$name][1] && str_contains($best[$name][2], '@') && !str_contains((string) $r['name'], '@'))) {
        $best[$name] = [(int) $r['uid'], (int) $r['made'], (string) $r['name']];
      }
    }
    return array_values(array_map(static fn($b) => $b[0], $best));
  }

  /**
   * The list of public pages a member wrote, as a converter pages marker.
   *
   * Pages are the D7 nodes they authored, published, of a type that becomes a
   * page, and not Yale-only on D7 (WGGC: 10 papers by Michael Denning; his
   * 109 Yale-only blog notes stay off). The heading is the type's D7 name
   * when there is one type ("Papers").
   */
  public static function authoredList(int $uid): string {
    try {
      $d7 = D7Context::db();
      $page_types = TypeMap::pageTypes((array) \Drupal::state()->get('ys_migrate_spike.type_map', []));
      if (!$page_types) {
        return '';
      }
      $rows = $d7->query('SELECT n.nid, n.type FROM {node} n WHERE n.uid = :u AND n.status = 1 AND n.type IN (:t[]) ORDER BY n.created DESC', [':u' => $uid, ':t[]' => $page_types])->fetchAllKeyed();
      $rows = array_diff_key($rows, array_flip(self::yaleOnly()));
      if (!$rows) {
        return '';
      }
      $types = array_values(array_unique($rows));
      $heading = count($types) === 1 ? (string) $d7->query('SELECT name FROM {node_type} WHERE type = :t', [':t' => $types[0]])->fetchField() : '';
      $first = $d7->schema()->tableExists('field_data_field_firstname') ? (string) $d7->query("SELECT field_firstname_value FROM {field_data_field_firstname} WHERE entity_type = 'user' AND entity_id = :u", [':u' => $uid])->fetchField() : '';
      $last = (string) $d7->query("SELECT field_lastname_value FROM {field_data_field_lastname} WHERE entity_type = 'user' AND entity_id = :u", [':u' => $uid])->fetchField();
      $name = trim("$first $last");
      $terms = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
      $found = $terms->loadByProperties(['vid' => 'tags', 'name' => $name]);
      $tag = $found ? reset($found) : $terms->create(['vid' => 'tags', 'name' => $name]);
      $tag->isNew() && $tag->save();
      $pending = (array) \Drupal::state()->get('ys_migrate_spike.term_lists', []);
      $pending["author:$uid"] = ['type' => implode(', ', $types), 'nids' => array_map('intval', array_keys($rows)), 'd7' => [], 'field' => 'field_tags', 'tid' => (int) $tag->id()];
      \Drupal::state()->set('ys_migrate_spike.term_lists', $pending);
      return '<p>[[spike:pages:tag.' . $tag->id() . ':list_item|' . str_replace(['|', ']'], '', $heading ?: 'Pages') . ']]</p>';
    }
    catch (\Exception) {
      return '';
    }
  }

  /**
   * D7 node ids anonymous visitors can't see (the runner's cas_only.json).
   */
  private static function yaleOnly(): array {
    static $ids = NULL;
    if ($ids === NULL) {
      $path = \Drupal::service('file_system')->realpath('public://d7_source/cas_only.json');
      $ids = [];
      foreach (($path && is_file($path) ? json_decode((string) file_get_contents($path), TRUE) : []) ?: [] as $p) {
        if (preg_match('#^node/(\d+)$#', (string) ($p['src'] ?? ''), $m)) {
          $ids[] = (int) $m[1];
        }
      }
    }
    return $ids;
  }

}
