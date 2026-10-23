<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\Core\Database\Database;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): a D7 location field (lid) to one line of text.
 *
 * "Luce Hall, Room 202, 34 Hillhouse Avenue, New Haven, CT". YaleSites' event
 * place is a taxonomy term; a plain line in the location details is the
 * low-risk default until someone rules on places.
 *
 * @code
 * field_event_location_details/value:
 *   plugin: spike_d7_location
 *   source: field_location/0/lid
 * @endcode
 */
#[MigrateProcess(id: 'spike_d7_location')]
class D7Location extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): ?string {
    if (!$value) {
      return NULL;
    }
    $loc = Database::getConnection('default', $this->configuration['key'] ?? 'd7_spike')
      ->query('SELECT name, street, additional, city, province FROM {location} WHERE lid = :lid', [':lid' => $value])
      ->fetchAssoc();
    if (!$loc) {
      return NULL;
    }
    $parts = array_filter(array_map('trim', $loc), 'strlen');
    return $parts ? implode(', ', array_unique($parts)) : NULL;
  }

}
