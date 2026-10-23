<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 4): skips a D7 menu link that D7 never showed.
 *
 * A link under a hidden (or deleted) ancestor isn't in the D7 menu visitors
 * see. Checked against the D7 menu_links table, not the migration's progress:
 * looking up the parent among migrated links skipped children whose parent
 * simply hadn't been processed yet (sharecenter lost its third level).
 *
 * @code
 * _visible: { plugin: spike_menu_parent_visible, source: plid }
 * @endcode
 */
#[MigrateProcess(id: 'spike_menu_parent_visible')]
class MenuParentVisible extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $db = D7Context::db();
    for ($plid = (int) $value, $guard = 0; $plid && $guard < 10; $guard++) {
      $parent = $db->query('SELECT plid, hidden FROM {menu_links} WHERE mlid = :m', [':m' => $plid])->fetchAssoc();
      if (!$parent || (int) $parent['hidden']) {
        throw new MigrateSkipRowException('Menu link under a hidden or deleted D7 parent: left out (D7 never showed it)');
      }
      $plid = (int) $parent['plid'];
    }
    return $value;
  }

}
