<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (loop round 9, lgbts): the node a D7 nid became, in any migration.
 *
 * Core's migration_lookup stops at the first migration whose map has a row
 * for the nid, even a skipped row with no destination. A news item that is
 * mainly a report PDF is skipped by spike_posts and created by
 * spike_report_resources, so its alias, menu links and redirects found
 * nothing ("Exposing Hidden Bias at Google" was a 404). This takes the first
 * migration that actually made a node. Configuration: migration (list).
 */
#[MigrateProcess(id: 'spike_node_lookup')]
class NodeLookup extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    if ($value === NULL || $value === '' || !is_scalar($value)) {
      return NULL;
    }
    $db = \Drupal::database();
    return static::firstMade((array) ($this->configuration['migration'] ?? []), static function (string $migration) use ($db, $value) {
      $table = 'migrate_map_' . $migration;
      if (!$db->schema()->tableExists($table)) {
        return NULL;
      }
      $dest = $db->query("SELECT destid1 FROM {{$table}} WHERE sourceid1 = :v AND destid1 IS NOT NULL LIMIT 1", [':v' => $value])->fetchField();
      return $dest === FALSE ? NULL : $dest;
    });
  }

  /**
   * The first destination id a migration made, in the order given, or NULL.
   *
   * @param string[] $migrations
   *   Migration ids, in lookup order.
   * @param callable $made
   *   Takes a migration id, returns its destination id or NULL.
   */
  public static function firstMade(array $migrations, callable $made): mixed {
    foreach ($migrations as $migration) {
      $dest = $made((string) $migration);
      if ($dest !== NULL && $dest !== '') {
        return $dest;
      }
    }
    return NULL;
  }

}
