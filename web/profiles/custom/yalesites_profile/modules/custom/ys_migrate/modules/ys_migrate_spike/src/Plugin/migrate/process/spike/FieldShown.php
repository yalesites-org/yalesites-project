<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipProcessException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (overnight round 6): a D7 field value only when D7's display shows it.
 *
 * Profiles showed department codes ("MEDNEU Neurology", "ENVOTH Other") that
 * D7 kept hidden on the people pages of four sites.
 *
 * @code
 * field_department:
 *   - { plugin: get, source: 'field_department/0/value' }
 *   - { plugin: spike_field_shown, field: field_department, entity_type: user, bundle: user }
 * @endcode
 */
#[MigrateProcess(id: 'spike_field_shown')]
class FieldShown extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    try {
      $data = D7Context::db()->query('SELECT data FROM {field_config_instance} WHERE field_name = :f AND entity_type = :e AND bundle = :b AND deleted = 0', [
        ':f' => (string) ($this->configuration['field'] ?? ''),
        ':e' => (string) ($this->configuration['entity_type'] ?? 'node'),
        ':b' => (string) ($this->configuration['bundle'] ?? ''),
      ])->fetchField();
    }
    catch (\Exception) {
      return $value;
    }
    if (!static::shown(@unserialize((string) $data, ['allowed_classes' => FALSE]) ?: [])) {
      throw new MigrateSkipProcessException();
    }
    return $value;
  }

  /**
   * FALSE when the instance's default display hides the field.
   *
   * A CSS class formatter shows no text: the value only styles the item
   * (Green Chemistry's homepage tile icons, "Icon" in a field collection).
   */
  public static function shown(array $instance): bool {
    return !in_array($instance['display']['default']['type'] ?? '', ['hidden', 'cssclass_formatter'], TRUE);
  }

}
