<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\Citation;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\SmartDate;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TeaserText;

/**
 * Unit tests for the POC round 2 process plugins (events and publications).
 *
 * @group ys_migrate_spike
 */
class RoundTwoPluginsTest extends UnitTestCase {

  /**
   * Runs a plugin's transform with throwaway executable and row.
   */
  private function transform(object $plugin, $value) {
    return $plugin->transform($value, $this->createMock(MigrateExecutableInterface::class), new Row(), 'x');
  }

  /**
   * A D7 event keeps start and end; D7 stored Yale wall-clock time.
   */
  public function testSmartDateStartAndEnd(): void {
    $v = $this->transform(new SmartDate([], 'spike_smartdate', []), ['value' => '2024-03-05 18:00:00', 'value2' => '2024-03-05 19:30:00']);
    // 6pm in New Haven on March 5 (EST, UTC-5) is 23:00 UTC.
    $this->assertSame(gmmktime(23, 0, 0, 3, 5, 2024), $v['value']);
    $this->assertSame(90, $v['duration']);
    $this->assertSame('America/New_York', $v['timezone']);
  }

  /**
   * A D7 event with no end gets a one-hour end (Michael, 2026-10-24 evening).
   *
   * YaleSites shows only the time, no date, for an event whose end equals
   * its start; each added end is logged in the migration log for a person
   * to check. Restored Dec 7 (yalesite956 lost its event date on Dec 6).
   */
  public function testSmartDateNoEndIsOneHour(): void {
    $v = $this->transform(new SmartDate([], 'spike_smartdate', []), ['value' => '2024-03-05 18:00:00', 'value2' => NULL]);
    $this->assertSame(60, $v['duration']);
    $this->assertSame($v['value'] + 3600, $v['end_value']);
  }

  /**
   * D7 often stores a start-only event with value2 equal to value (Dec 7).
   */
  public function testSmartDateEndEqualToStartIsOneHour(): void {
    $v = $this->transform(new SmartDate([], 'spike_smartdate', []), ['value' => '2024-03-05 13:00:00', 'value2' => '2024-03-05 13:00:00']);
    $this->assertSame(60, $v['duration']);
    $this->assertGreaterThan($v['value'], $v['end_value']);
  }

  /**
   * A full citation, and one with most parts missing, read cleanly.
   */
  public function testCitation(): void {
    $plugin = new Citation([], 'spike_citation', []);
    $this->assertSame(
      '<p>Smith J, Doe K (2019). <em>Cell 12(3):45-67</em>. <a href="https://doi.org/1">https://doi.org/1</a></p>',
      $this->transform($plugin, ['Smith J, Doe K', '2019', 'Cell', '12', '3', '45-67', 'https://doi.org/1']));
    $this->assertSame('<p>(2020).</p>', $this->transform($plugin, ['', '2020', '', '', '', '', '']));
    $this->assertNull($this->transform($plugin, ['', '', '', '', '', '', '']));
  }

  /**
   * Round 5: no D7 summary, so the teaser is the start of the body.
   */
  public function testTeaserFromBody(): void {
    $this->assertSame('<p>Use this one.</p>', $this->transform(new TeaserText([], 'spike_teaser_text', []), ['<p>Use this one.</p>', '<p>Body.</p>']));
    $body = '<p>&nbsp;</p><p>St. Martin\'s, St. Monica\'s, St. Stephen\'s. In their distinctive way each church has been found holy.</p>';
    $this->assertSame("<p>St. Martin&#039;s, St. Monica&#039;s, St. Stephen&#039;s. In their distinctive way each church has been found holy.</p>",
      $this->transform(new TeaserText([], 'spike_teaser_text', []), ['', $body]));
  }

}
