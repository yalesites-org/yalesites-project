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
 * @code
 * field_event_date:
 *   plugin: spike_smartdate
 *   source: field_event_time/0
 *   timezone: America/New_York
 * @endcode
 */
#[MigrateProcess(id: 'spike_smartdate', handle_multiples: TRUE)]
class SmartDate extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): array {
    if (empty($value['value'])) {
      throw new MigrateSkipProcessException();
    }
    $tz = new \DateTimeZone($this->configuration['timezone'] ?? 'America/New_York');
    $start = (new \DateTime($value['value'], $tz))->getTimestamp();
    $end = !empty($value['value2']) ? (new \DateTime($value['value2'], $tz))->getTimestamp() : $start;
    if ($end <= $start) {
      $end = $start + 3600;
    }
    return [
      'value' => $start,
      'end_value' => $end,
      'duration' => intdiv($end - $start, 60),
      'rrule' => NULL,
      'timezone' => $this->configuration['timezone'] ?? 'America/New_York',
    ];
  }

}
