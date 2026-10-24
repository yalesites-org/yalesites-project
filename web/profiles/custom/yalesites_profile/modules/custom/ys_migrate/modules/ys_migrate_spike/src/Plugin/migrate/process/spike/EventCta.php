<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipProcessException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (day round 16): the D7 event's registration link, as D7 showed it.
 *
 * Sites name it differently (field_link, field_registration_link_,
 * legacy.yalesites' field_link_to_external_story labeled "Register Here").
 * The first link field D7 shows on the event whose name says registration
 * (not a contact link) becomes the YaleSites event's call to action. The
 * title is D7's own: the link's title, else the field's static link title.
 *
 * Returns ['uri' => ..., 'title' => ...].
 *
 * @code
 * field_event_cta:
 *   plugin: spike_event_cta
 *   source: [nid, type]
 * @endcode
 */
#[MigrateProcess(id: 'spike_event_cta')]
class EventCta extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    [$nid, $type] = array_pad((array) $value, 2, '');
    try {
      $db = D7Context::db();
      $instances = $db->query("SELECT i.field_name, i.data FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = :b AND i.deleted = 0 AND c.type = 'link_field'", [':b' => (string) $type])->fetchAll();
    }
    catch (\Exception) {
      throw new MigrateSkipProcessException();
    }
    $fields = [];
    foreach ($instances as $i) {
      $data = @unserialize((string) $i->data, ['allowed_classes' => FALSE]) ?: [];
      if (!self::isRegistration($i->field_name, (string) ($data['label'] ?? '')) || !FieldShown::shown($data)) {
        continue;
      }
      $fields[] = [(int) ($data['display']['default']['weight'] ?? 0), $i->field_name, $data];
    }
    sort($fields);
    foreach ($fields as [, $f, $data]) {
      $link = $db->query("SELECT {$f}_url AS url, {$f}_title AS title FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n AND deleted = 0 ORDER BY delta LIMIT 1", [':n' => (int) $nid])->fetchObject();
      if (!$link || trim((string) $link->url) === '') {
        continue;
      }
      $static = ($data['settings']['title'] ?? '') === 'value' ? trim((string) ($data['settings']['title_value'] ?? '')) : '';
      return [
        'uri' => LinkUri::uri(trim((string) $link->url)),
        'title' => $static !== '' ? $static : trim((string) $link->title),
      ];
    }
    throw new MigrateSkipProcessException();
  }

  /**
   * A link field for registering, not a contact or a story link.
   */
  public static function isRegistration(string $name, string $label): bool {
    $text = "$name $label";
    return !preg_match('/contact|email|map|directions/i', $text)
      && ($name === 'field_link' || (bool) preg_match('/regist|rsvp|ticket|sign.?up|enrol/i', $text));
  }

}
