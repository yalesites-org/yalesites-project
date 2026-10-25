<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipProcessException;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * SPIKE (POC round 2): a D7 datetime field item to a smart_date value.
 *
 * D7 stores 'Y-m-d H:i:s' (value, optional value2). The Yale D7 template's
 * event field uses tz_handling "none": wall-clock time at Yale, so it's read
 * in the configured timezone, not UTC (board round 3). An event with no
 * end gets a one-hour duration; an all-day D7 event (00:00 to 00:00) stays a
 * full day.
 *
 *
 * Overnight round 1 (jst.chem): a D7 date field with any other tz_handling
 * ("site", "user", "date") stores UTC (its timezone_db), so it's read there
 * and shown in Yale time. jst.chem's 8:30am meeting came over at 12:30 PM.
 *
 * @code
 * field_event_date:
 *   plugin: spike_smartdate
 *   source: field_event_time/0
 *   field: field_event_time
 *   timezone: America/New_York
 * @endcode
 */
#[MigrateProcess(id: 'spike_smartdate', handle_multiples: TRUE)]
class SmartDate extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): array {
    // Day round 18 (environmentalhistory): sites name the date field
    // differently; take the first of `fields` this event has. The plugin is
    // reused across rows, so the field is chosen afresh on every top call.
    if (!empty($this->configuration['fields']) && is_array($value) && array_is_list($value) || empty($value)) {
      $this->configuration['field_default'] ??= $this->configuration['field'] ?? '';
      $this->configuration['field'] = $this->configuration['field_default'];
      if (empty($value)) {
        foreach ((array) ($this->configuration['fields'] ?? []) as $f) {
          if ($v = $row->getSourceProperty($f)) {
            $this->configuration['field'] = $f;
            $value = $v;
            break;
          }
        }
      }
    }
    // A list of D7 date items (round 2: every date of a multi-day event).
    // Round 4 (yibs): only as many as the D7 field allows; a field cut back
    // to one value keeps old extra values in its table, which D7 never shows.
    if (is_array($value) && array_is_list($value)) {
      $limit = static::cardinality((string) ($this->configuration['field'] ?? ''));
      if ($limit > 0) {
        $value = array_slice($value, 0, $limit);
      }
      $items = [];
      foreach ($value as $item) {
        if (is_array($item) && !empty($item['value'])) {
          $items[] = $this->transform($item, $migrate_executable, $row, $destination_property);
        }
      }
      if (!$items) {
        throw new MigrateSkipProcessException();
      }
      return $items;
    }
    if (empty($value['value'])) {
      throw new MigrateSkipProcessException();
    }
    $shown = $this->configuration['timezone'] ?? 'America/New_York';
    $settings = [];
    if (!empty($this->configuration['field'])) {
      try {
        $data = D7Context::db()->query('SELECT data FROM {field_config} WHERE field_name = :f AND deleted = 0', [':f' => $this->configuration['field']])->fetchField();
        $settings = (@unserialize((string) $data, ['allowed_classes' => FALSE]) ?: [])['settings'] ?? [];
      }
      catch (\Exception) {
        $settings = [];
      }
    }
    $tz = new \DateTimeZone(static::storedZone($settings, $shown));
    $start = (new \DateTime($value['value'], $tz))->getTimestamp();
    $end = !empty($value['value2']) ? (new \DateTime($value['value2'], $tz))->getTimestamp() : $start;
    // Michael (2026-10-24 evening): a D7 event with no end time gets a
    // one-hour end, because YaleSites shows a wrong time for an event whose
    // end equals its start (platform bug, drafted). The end isn't from D7, so
    // each one is logged for a person to check.
    if ($end <= $start) {
      $end = $start + 3600;
      $migrate_executable->saveMessage('Event has no end time on D7: a one-hour end was added, check it (' . $value['value'] . ')', 3);
    }
    return [
      'value' => $start,
      'end_value' => $end,
      'duration' => intdiv($end - $start, 60),
      'rrule' => NULL,
      'timezone' => $shown,
    ];
  }

  /**
   * How many values the D7 field allows (-1 for unlimited, 0 if unknown).
   */
  public static function cardinality(string $field): int {
    if ($field === '') {
      return 0;
    }
    try {
      return (int) D7Context::db()->query('SELECT cardinality FROM {field_config} WHERE field_name = :f AND deleted = 0', [':f' => $field])->fetchField();
    }
    catch (\Exception) {
      return 0;
    }
  }

  /**
   * The timezone a D7 date field's stored values are in.
   *
   * @param array $settings
   *   The field's settings (tz_handling, timezone_db).
   * @param string $shown
   *   The site's timezone, for wall-clock ("none") fields.
   */
  public static function storedZone(array $settings, string $shown): string {
    $handling = (string) ($settings['tz_handling'] ?? 'none');
    if ($handling === 'none' || $handling === '') {
      return $shown;
    }
    return (string) ($settings['timezone_db'] ?? '') ?: 'UTC';
  }

}
