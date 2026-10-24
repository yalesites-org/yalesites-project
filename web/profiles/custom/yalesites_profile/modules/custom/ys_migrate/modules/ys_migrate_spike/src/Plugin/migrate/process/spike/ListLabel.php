<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (overnight round 5): a D7 list field's stored key to the label D7 shows.
 *
 * D7 event "Admission" is a list field: it stores a key and shows its label
 * ("Free"). 41 fleet sites have it.
 *
 * @code
 * field_ticket_cost:
 *   - { plugin: skip_on_empty, source: 'field_admission/0/value', method: process }
 *   - { plugin: spike_list_label, field: field_admission }
 * @endcode
 */
#[MigrateProcess(id: 'spike_list_label')]
class ListLabel extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    try {
      $data = D7Context::db()->query('SELECT data FROM {field_config} WHERE field_name = :f AND deleted = 0', [':f' => (string) ($this->configuration['field'] ?? '')])->fetchField();
    }
    catch (\Exception) {
      return $value;
    }
    $allowed = (@unserialize((string) $data, ['allowed_classes' => FALSE]) ?: [])['settings']['allowed_values'] ?? [];
    return static::label((string) $value, is_array($allowed) ? $allowed : []);
  }

  /**
   * The label for $key in a D7 allowed_values list, or the key itself.
   */
  public static function label(string $key, array $allowed): string {
    return isset($allowed[$key]) && trim((string) $allowed[$key]) !== '' ? trim(strip_tags((string) $allowed[$key])) : $key;
  }

}
