<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (hub feedback 2026-10-27): a D7 person node's profile fields.
 *
 * Michael's ruling R3: a D7 person, people, staff or coordinator node becomes
 * a Profile. Every site names its fields differently (Title IX:
 * field_coordinator_title, field_coordinator_email, field_contact_phone_number,
 * field_coordinator_image), so the fields are picked by type and name.
 * Source: [nid, type]; configuration "part": position, email, phone, photo,
 * group or used (the D7 fields picked, for the extra fields step to skip).
 */
#[MigrateProcess(id: 'spike_person_node', handle_multiples: TRUE)]
class PersonNode extends ProcessPluginBase {

  /**
   * Per-type field picks, so each type is worked out once.
   */
  private static array $picks = [];

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$nid, $type] = array_pad((array) $value, 2, '');
    $part = $this->configuration['part'] ?? 'position';
    $pick = self::picks((string) $type);
    if ($part === 'used') {
      return array_values(array_filter($pick));
    }
    $field = $pick[$part] ?? NULL;
    if (!$field) {
      return NULL;
    }
    $db = D7Context::db();
    $col = match ($part) {
      'email' => $db->schema()->fieldExists("field_data_$field", "{$field}_email") ? "{$field}_email" : "{$field}_value",
      'photo' => "{$field}_fid",
      'group' => $db->schema()->fieldExists("field_data_$field", "{$field}_tid") ? "{$field}_tid" : "{$field}_value",
      default => "{$field}_value",
    };
    $v = $db->query("SELECT $col FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => (int) $nid])->fetchField();
    if ($v === FALSE || $v === NULL || $v === '') {
      return NULL;
    }
    if ($part === 'group' && str_ends_with($col, '_tid')) {
      $v = $db->query('SELECT name FROM {taxonomy_term_data} WHERE tid = :t', [':t' => (int) $v])->fetchField() ?: NULL;
    }
    elseif ($part === 'group') {
      // A list field stores a key; its label is what D7 showed.
      $info = @unserialize((string) $db->query('SELECT data FROM {field_config} WHERE field_name = :f', [':f' => $field])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
      $v = $info['settings']['allowed_values'][$v] ?? $v;
    }
    return is_string($v) ? trim(strip_tags(html_entity_decode($v))) : $v;
  }

  /**
   * Which D7 field holds each profile part, for one node type.
   *
   * @return array<string, string|null>
   *   Keys position, email, phone, photo and group.
   */
  public static function picks(string $type): array {
    if (isset(self::$picks[$type])) {
      return self::$picks[$type];
    }
    $fields = D7Context::db()->query("SELECT i.field_name, c.type FROM {field_config_instance} i JOIN {field_config} c USING (field_name)
      WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0", [':b' => $type])->fetchAllKeyed();
    $first = static function (callable $test) use ($fields): ?string {
      foreach ($fields as $name => $ftype) {
        if ($test($name, $ftype)) {
          return $name;
        }
      }
      return NULL;
    };
    $text = ['text', 'text_long'];
    return self::$picks[$type] = [
      'position' => $first(static fn($n, $t) => in_array($t, $text, TRUE) && preg_match('/title|position|job/', $n)),
      'email' => $first(static fn($n, $t) => $t === 'email' || (in_array($t, $text, TRUE) && str_contains($n, 'email'))),
      'phone' => $first(static fn($n, $t) => in_array($t, $text, TRUE) && preg_match('/phone|tel/', $n)),
      'photo' => $first(static fn($n, $t) => $t === 'image'),
      'group' => $first(static fn($n, $t) => in_array($t, ['list_text', 'taxonomy_term_reference'], TRUE) && preg_match('/section|role|type|group|category/', $n)),
    ];
  }

}
