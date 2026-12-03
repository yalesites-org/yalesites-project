<?php

namespace Drupal\Tests\ys_localist\Unit;

use Drupal\Core\Datetime\DateFormatter;
use Drupal\Core\Entity\EntityTypeManager;
use Drupal\Core\Field\FieldItemInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Url;
use Drupal\Tests\UnitTestCase;
use Drupal\node\NodeInterface;
use Drupal\ys_localist\LocalistManager;
use Drupal\ys_localist\MetaFieldsManager;

/**
 * Unit tests for the event page's Add to Calendar link.
 *
 * On a multi-date event the page heading shows the featured date, the next
 * one that has not ended. The calendar file used to take the earliest date
 * instead, so once that one had passed, visitors saved a day the event was
 * already over (yalesites-org/YaleSites-Internal#2295).
 *
 * Recurring events need no case of their own here: smart_date_recur stores
 * each instance as its own field_event_date value, so they reach getIcsUrl()
 * as an ordinary list of dates.
 *
 * @coversDefaultClass \Drupal\ys_localist\MetaFieldsManager
 *
 * @group yalesites
 * @group ys_localist
 */
class MetaFieldsManagerIcsTest extends UnitTestCase {

  /**
   * Builds an event node mock, optionally carrying a Localist ICS URL.
   */
  protected function event(?string $localistIcsUrl): NodeInterface {
    $item = NULL;
    if ($localistIcsUrl !== NULL) {
      $item = $this->createMock(FieldItemInterface::class);
      $item->method('getValue')->willReturn(['uri' => $localistIcsUrl]);
    }
    $list = $this->createMock(FieldItemListInterface::class);
    $list->method('first')->willReturn($item);

    $url = $this->createMock(Url::class);
    $url->method('setAbsolute')->willReturnSelf();
    $url->method('toString')->willReturn('https://example.yale.edu/events/advising-session');

    $node = $this->createMock(NodeInterface::class);
    $node->method('get')->with('field_localist_ics_url')->willReturn($list);
    $node->method('getTitle')->willReturn('Advising Session');
    $node->method('toUrl')->willReturn($url);
    return $node;
  }

  /**
   * Calls getIcsUrl() on a manager with mocked dependencies.
   */
  protected function icsUrl(NodeInterface $node, array $dates): ?string {
    $manager = new MetaFieldsManager(
      $this->createMock(DateFormatter::class),
      $this->createMock(EntityTypeManager::class),
      $this->createMock(LocalistManager::class),
    );
    $method = new \ReflectionMethod($manager, 'getIcsUrl');
    $method->setAccessible(TRUE);
    return $method->invoke($manager, $node, $dates);
  }

  /**
   * Decodes a generated calendar file and returns each event's DTSTART.
   */
  protected function startDates(string $icsUrl): array {
    $prefix = 'data:text/calendar;charset=utf8;base64,';
    $this->assertStringStartsWith($prefix, $icsUrl);
    preg_match_all('/^DTSTART:(\w+)/m', base64_decode(substr($icsUrl, strlen($prefix))), $matches);
    return $matches[1];
  }

  /**
   * Event dates relative to now, and which of them the page heading shows.
   *
   * Each date is a pair of start and end offsets in seconds, listed in the
   * ascending order orderEventDates() leaves them in.
   *
   * @return array<string, array{array<array{int, int}>, int}>
   *   Test cases of the dates and the index of the date the page shows.
   */
  public static function providerDates(): array {
    $hour = 3600;
    $day = 86400;
    return [
      'single upcoming date' => [
        [[14 * $day, 14 * $day + $hour]],
        0,
      ],
      'first date past, next upcoming' => [
        [
          [-13 * $day, -13 * $day + $hour],
          [16 * $day, 16 * $day + $hour],
          [30 * $day, 30 * $day + $hour],
        ],
        1,
      ],
      'a date in progress' => [
        [
          [-13 * $day, -13 * $day + $hour],
          [-$hour / 2, $hour / 2],
          [16 * $day, 16 * $day + $hour],
        ],
        1,
      ],
      'every date past' => [
        [
          [-30 * $day, -30 * $day + $hour],
          [-13 * $day, -13 * $day + $hour],
        ],
        1,
      ],
    ];
  }

  /**
   * The calendar file holds one date: the one the page heading shows.
   *
   * @covers ::getIcsUrl
   *
   * @dataProvider providerDates
   */
  public function testCalendarFileHoldsTheDateThePageShows(array $offsets, int $shown): void {
    $now = time();
    $dates = array_map(fn(array $offset) => [
      'value' => $now + $offset[0],
      'end_value' => $now + $offset[1],
      'is_all_day' => FALSE,
    ], $offsets);

    $icsUrl = $this->icsUrl($this->event(NULL), $dates);

    $this->assertSame([gmdate('Ymd\THis\Z', $dates[$shown]['value'])], $this->startDates($icsUrl));
  }

  /**
   * A Localist event links to the ICS file Localist publishes.
   *
   * @covers ::getIcsUrl
   */
  public function testLocalistIcsUrlIsUsedAsIs(): void {
    $localistIcsUrl = 'https://events.yale.edu/event/advising-session.ics';
    $dates = [['value' => time() + 86400, 'end_value' => time() + 90000, 'is_all_day' => FALSE]];

    $this->assertSame($localistIcsUrl, $this->icsUrl($this->event($localistIcsUrl), $dates));
  }

  /**
   * An event with no dates and no Localist ICS URL gets no link.
   *
   * @covers ::getIcsUrl
   */
  public function testNoDatesGivesNoLink(): void {
    $this->assertNull($this->icsUrl($this->event(NULL), []));
  }

}
