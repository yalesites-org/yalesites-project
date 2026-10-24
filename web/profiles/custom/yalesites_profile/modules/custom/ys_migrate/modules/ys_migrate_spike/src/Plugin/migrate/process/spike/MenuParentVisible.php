<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 4, holdout): skips a D7 menu link that D7 never showed.
 *
 * A link under a hidden (or deleted) ancestor isn't in the D7 menu visitors
 * see. Checked against the D7 menu_links table, not the migration's progress:
 * looking up the parent among migrated links skipped children whose parent
 * simply hadn't been processed yet (sharecenter lost its third level).
 *
 * Holdout test: D7 also leaves out a link (and everything under it) whose
 * path no longer has a route, like the page of a deleted View, and a link to
 * a deleted or unpublished node. Six of 13 holdout sites got duplicate menu
 * items ("Research" twice) from these.
 *
 * @code
 * _visible: { plugin: spike_menu_parent_visible, source: mlid }
 * @endcode
 */
#[MigrateProcess(id: 'spike_menu_parent_visible')]
class MenuParentVisible extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $db = D7Context::db();
    $self = TRUE;
    for ($mlid = (int) $value, $guard = 0; $mlid && $guard < 10; $guard++) {
      $link = $db->query('SELECT plid, hidden, external, link_path, router_path FROM {menu_links} WHERE mlid = :m', [':m' => $mlid])->fetchAssoc();
      if (!$link) {
        throw new MigrateSkipRowException('Menu link under a hidden or deleted D7 parent: left out (D7 never showed it)');
      }
      $link['router_exists'] = $link['router_path'] === '' || (bool) $db->query('SELECT 1 FROM {menu_router} WHERE path = :p', [':p' => $link['router_path']])->fetchField();
      if (preg_match('#^(node|user)/(\d+)$#', $link['link_path'], $m)) {
        $table = $m[1] === 'node' ? 'node' : 'users';
        $key = $m[1] === 'node' ? 'nid' : 'uid';
        $link['target_published'] = (bool) $db->query("SELECT status FROM {{$table}} WHERE $key = :id", [':id' => (int) $m[2]])->fetchField();
      }
      if ($why = static::hiddenReason($link, $self)) {
        throw new MigrateSkipRowException($why);
      }
      $mlid = (int) $link['plid'];
      $self = FALSE;
    }
    return $value;
  }

  /**
   * Why D7 doesn't show this link (or a link under it), or NULL if it does.
   *
   * @param array $link
   *   A menu_links row plus router_exists and, for node and user links,
   *   target_published.
   * @param bool $self
   *   TRUE for the link itself (its own hidden flag is checked elsewhere),
   *   FALSE for an ancestor.
   */
  public static function hiddenReason(array $link, bool $self): ?string {
    $whose = $self ? 'Menu link' : 'Menu link under a D7 parent that';
    if (!$self && (int) $link['hidden']) {
      return 'Menu link under a hidden or deleted D7 parent: left out (D7 never showed it)';
    }
    if ((int) ($link['external'] ?? 0)) {
      return NULL;
    }
    if (empty($link['router_exists'])) {
      return "$whose points at a D7 path that no longer exists: left out (D7 never showed it)";
    }
    if (array_key_exists('target_published', $link) && !$link['target_published']) {
      return "$whose points at a deleted or unpublished D7 page: left out (D7 never showed it)";
    }
    return NULL;
  }

}
