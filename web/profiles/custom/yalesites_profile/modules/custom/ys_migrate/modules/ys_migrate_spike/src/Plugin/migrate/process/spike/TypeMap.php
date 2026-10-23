<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): keeps only the D7 types that map to this bundle.
 *
 * The site settings step stores the D7 type -> YaleSites bundle map in state
 * (news, blogs and "reflections" -> post). Rows of other types are skipped
 * quietly: another migration handles them, or the run report lists them.
 *
 * @code
 * _type: { plugin: spike_type_map, source: type, bundle: post }
 * @endcode
 */
#[MigrateProcess(id: 'spike_type_map')]
class TypeMap extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $map = \Drupal::state()->get('ys_migrate_spike.type_map', ['news' => 'post']);
    if (($map[(string) $value] ?? NULL) !== $this->configuration['bundle']) {
      throw new MigrateSkipRowException('', FALSE);
    }
    return $value;
  }

}
