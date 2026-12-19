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
 * groups (every role or section value, as affiliation names) or used.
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
    if ($part === 'groups') {
      // People records ruling (Michael, 2026-12-18): a people-like type the
      // recovery rule mapped gives each of its profiles its own Affiliation.
      $names = array_filter([(string) (((array) \Drupal::state()->get('ys_migrate_spike.people_affiliation', []))[(string) $type] ?? '')]);
      foreach (self::groupFields((string) $type) as $field) {
        foreach (D7Context::db()->query("SELECT * FROM {field_data_$field} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0", [':n' => (int) $nid]) as $r) {
          $names[] = self::groupName($field, $r->{"{$field}_tid"} ?? $r->{"{$field}_value"} ?? NULL);
        }
      }
      return array_values(array_unique(array_filter($names)));
    }
    $field = $pick[$part] ?? NULL;
    if (!$field) {
      return NULL;
    }
    $db = D7Context::db();
    if (!preg_match('/^field_[a-z0-9_]+$/', $field)) {
      return NULL;
    }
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
   * The role and section fields that group a person type's people.
   */
  public static function groupFields(string $type): array {
    return D7Context::db()->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c USING (field_name)
      WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type IN ('list_text', 'taxonomy_term_reference')
      AND i.field_name REGEXP 'section|role|type|group|category'", [':b' => $type])->fetchCol();
  }

  /**
   * A grouping field value as D7 showed it: a term name or a list label.
   */
  public static function groupName(string $field, $value): ?string {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $db = D7Context::db();
    if ($db->schema()->fieldExists("field_data_$field", "{$field}_tid")) {
      return $db->query('SELECT name FROM {taxonomy_term_data} WHERE tid = :t', [':t' => (int) $value])->fetchField() ?: NULL;
    }
    $info = @unserialize((string) $db->query('SELECT data FROM {field_config} WHERE field_name = :f', [':f' => $field])->fetchField(), ['allowed_classes' => FALSE]) ?: [];
    return trim(strip_tags((string) ($info['settings']['allowed_values'][$value] ?? $value))) ?: NULL;
  }

  /**
   * Which D7 field holds each profile part, for one node type.
   *
   * The field types are read from D7 once per type; fromFields() decides.
   *
   * @return array<string, string|null>
   *   Keys position, email, phone, photo, first, last and group.
   */
  public static function picks(string $type): array {
    if (isset(self::$picks[$type])) {
      return self::$picks[$type];
    }
    $fields = D7Context::db()->query("SELECT i.field_name, c.type FROM {field_config_instance} i JOIN {field_config} c USING (field_name)
      WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0", [':b' => $type])->fetchAllKeyed();
    return self::$picks[$type] = self::fromFields($fields);
  }

  /**
   * The profile part picks from a type's fields (field name => field type).
   *
   * @return array<string, string|null>
   *   Keys position, email, phone, photo, first, last and group.
   */
  public static function fromFields(array $fields): array {
    $first = static function (callable $test) use ($fields): ?string {
      foreach ($fields as $name => $ftype) {
        if ($test($name, $ftype)) {
          return $name;
        }
      }
      return NULL;
    };
    $text = ['text', 'text_long'];
    return [
      'position' => $first(static fn($n, $t) => in_array($t, $text, TRUE) && preg_match('/title|position|job/', $n)),
      'email' => $first(static fn($n, $t) => $t === 'email' || (in_array($t, $text, TRUE) && str_contains($n, 'email'))),
      'phone' => $first(static fn($n, $t) => in_array($t, $text, TRUE) && preg_match('/phone|tel/', $n)),
      // light.yale.edu's fellows keep their photo in an imagefield_crop field.
      'photo' => $first(static fn($n, $t) => in_array($t, ['image', 'imagefield_crop'], TRUE)),
      // People records ruling (Michael, 2026-12-18): first and last name
      // where D7 has them (light.yale.edu's field_fellow_first_name).
      'first' => $first(static fn($n, $t) => $t === 'text' && preg_match('/first_?name|given_?name/', $n)),
      'last' => $first(static fn($n, $t) => $t === 'text' && preg_match('/last_?name|family_?name|surname/', $n)),
      'group' => $first(static fn($n, $t) => in_array($t, ['list_text', 'taxonomy_term_reference'], TRUE) && preg_match('/section|role|type|group|category/', $n)),
    ];
  }

}
