<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * The event's format (In-person, Online, or both) and its meeting link.
 *
 * Rule gaps (Michael, 2026-12-03, event-format): every D7 event used to come
 * over In-person. A meeting link (Zoom, Teams, Webex, Google Meet) or a
 * location of "Zoom" or "Teams" means Online; a meeting link plus a physical
 * place means Hybrid (both values, the field holds several); otherwise
 * In-person, as before. The meeting link fills Stream URL.
 *
 * Configuration: part: format (the field_event_format values) or url (the
 * field_stream_url item, or NULL).
 */
#[MigrateProcess(id: 'spike_event_format')]
class EventFormat extends ProcessPluginBase {

  private const MEETING_URL = '#https?://[^\s"\'<>]*(?:zoom\.us|zoomgov\.com|teams\.microsoft\.com|teams\.live\.com|webex\.com|meet\.google\.com)[^\s"\'<>]*#i';

  private const MEETING_WORD = '/^\s*(?:via\s+|on\s+)?(?:zoom|microsoft\s+teams|teams|webex|google\s+meet|online|virtual|virtually|remote)\b/i';

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): mixed {
    $nid = (int) $value;
    [$place, $body] = $nid ? static::d7Text($nid) : ['', ''];
    $result = static::eventFormat($place, $body);
    if (($this->configuration['part'] ?? 'format') === 'url') {
      return $result['url'] !== NULL ? ['uri' => $result['url'], 'title' => ''] : NULL;
    }
    return $result['formats'];
  }

  /**
   * Formats and meeting link from a D7 event's location text and body.
   *
   * @return array
   *   ['formats' => ['inperson'] | ['online'] | ['inperson', 'online'],
   *   'url' => the meeting link or NULL].
   */
  public static function eventFormat(string $place, string $body): array {
    $place_text = trim(html_entity_decode(strip_tags($place), ENT_QUOTES | ENT_HTML5));
    $url = NULL;
    foreach ([$place, $body] as $text) {
      if (preg_match(self::MEETING_URL, html_entity_decode($text, ENT_QUOTES | ENT_HTML5), $m)) {
        $url = rtrim($m[0], '.,;)');
        break;
      }
    }
    $online = $url !== NULL || (bool) preg_match(self::MEETING_WORD, $place_text);
    // A physical place: what's left of the location once meeting words and
    // links are gone, if it still names something.
    $rest = preg_replace(self::MEETING_URL, ' ', $place_text);
    $rest = preg_replace('/\b(?:via|on|zoom|microsoft|teams|webex|google|meet|online|virtual|virtually|remote|link|tbd|tba|and|or|meeting|webinar|event)\b/i', ' ', (string) $rest);
    $physical = (bool) preg_match('/\pL{3,}|\d+\s+\pL{2,}/u', (string) $rest);
    if ($online && $physical) {
      return ['formats' => ['inperson', 'online'], 'url' => $url];
    }
    return ['formats' => [$online ? 'online' : 'inperson'], 'url' => $url];
  }

  /**
   * A D7 event's location text (location module and location-like text
   * fields) and body.
   */
  private static function d7Text(int $nid): array {
    $db = D7Context::db();
    $place = [];
    try {
      $type = (string) $db->query('SELECT type FROM {node} WHERE nid = :n', [':n' => $nid])->fetchField();
      if ($db->schema()->tableExists('field_data_field_location') && $db->schema()->tableExists('location')) {
        $lid = $db->query("SELECT field_location_lid FROM {field_data_field_location} WHERE entity_type = 'node' AND entity_id = :n", [':n' => $nid])->fetchField();
        if ($lid && ($loc = $db->query('SELECT name, street, additional, city FROM {location} WHERE lid = :l', [':l' => $lid])->fetchAssoc())) {
          $place[] = (string) D7Location::line($loc);
        }
      }
      $fields = $db->query("SELECT i.field_name FROM {field_config_instance} i JOIN {field_config} c ON c.field_name = i.field_name
        WHERE i.entity_type = 'node' AND i.bundle = :t AND i.deleted = 0 AND c.type IN ('text', 'text_long', 'link_field')
        AND i.field_name REGEXP 'location|venue|where|room|place|address|zoom|link'", [':t' => $type])->fetchCol();
      foreach ($fields as $f) {
        if (!preg_match('/^field_[a-z0-9_]+$/', $f) || !$db->schema()->tableExists("field_data_$f")) {
          continue;
        }
        $col = $db->schema()->fieldExists("field_data_$f", "{$f}_value") ? "{$f}_value" : ($db->schema()->fieldExists("field_data_$f", "{$f}_url") ? "{$f}_url" : NULL);
        if ($col) {
          $place[] = implode(' ', $db->query("SELECT $col FROM {field_data_$f} WHERE entity_type = 'node' AND entity_id = :n", [':n' => $nid])->fetchCol());
        }
      }
      $body = (string) $db->query("SELECT body_value FROM {field_data_body} WHERE entity_type = 'node' AND entity_id = :n", [':n' => $nid])->fetchField();
    }
    catch (\Exception) {
      return [implode(' ', $place), ''];
    }
    return [trim(implode(' ', array_filter($place))), $body];
  }

}
