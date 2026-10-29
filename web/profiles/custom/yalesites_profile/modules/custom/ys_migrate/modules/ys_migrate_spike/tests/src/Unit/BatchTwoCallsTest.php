<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from Michael's batch-2 calls board (2026-10-29).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class BatchTwoCallsTest extends UnitTestCase {

  /**
   * Hebrew's 17 news posts, D7 order: the 6 newest and 2 old ones have images.
   */
  private static function hebrewNews(): array {
    $images = [1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 0];
    $items = [];
    foreach ($images as $i => $image) {
      // Shuffled on purpose: the helper sorts.
      $items[($i * 7) % 17] = ['sticky' => FALSE, 'sort' => sprintf('2025-%02d-01|%012d', 17 - $i, 1000 - $i), 'image' => (bool) $image];
    }
    ksort($items);
    return array_values($items);
  }

  /**
   * Hebrew /news: 8 of 17 have images, but D7's first page was full of them.
   *
   * @covers ::firstPageImageShare
   */
  public function testFirstPageWithImagesKeepsThem(): void {
    $this->assertGreaterThanOrEqual(0.5, HtmlToLayoutBuilder::firstPageImageShare(self::hebrewNews(), 10));
    $this->assertEqualsWithDelta(6 / 7, HtmlToLayoutBuilder::firstPageImageShare(self::hebrewNews(), 7), 0.001);
  }

  /**
   * A list whose newest items have no image still turns them off.
   *
   * @covers ::firstPageImageShare
   */
  public function testFirstPageWithoutImagesTurnsThemOff(): void {
    $items = array_map(static fn($i) => ['sticky' => FALSE, 'sort' => sprintf('2025-01-%02d', $i), 'image' => $i <= 8], range(1, 20));
    // 8 of 20 overall, none of the 10 newest.
    $this->assertSame(0.0, HtmlToLayoutBuilder::firstPageImageShare($items, 10));
    // Upcoming events read soonest first: the 8 earliest have images.
    $this->assertSame(0.8, HtmlToLayoutBuilder::firstPageImageShare($items, 10, FALSE));
  }

  /**
   * Sticky items lead D7's first page, whatever their date.
   *
   * @covers ::firstPageImageShare
   */
  public function testStickyItemsLeadTheFirstPage(): void {
    $items = [
      ['sticky' => FALSE, 'sort' => '2025-03-01', 'image' => TRUE],
      ['sticky' => TRUE, 'sort' => '2019-01-01', 'image' => FALSE],
      ['sticky' => TRUE, 'sort' => '2018-01-01', 'image' => FALSE],
    ];
    $this->assertSame(0.0, HtmlToLayoutBuilder::firstPageImageShare($items, 2));
    $this->assertSame(1.0, HtmlToLayoutBuilder::firstPageImageShare([], 10));
  }

}
