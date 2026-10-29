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

  /**
   * Yale-Smithsonian's homepage block: Yale's logo and the Smithsonian's.
   *
   * @covers ::footerLogos
   */
  public function testHomepagePartnerLogoGoesToTheFooter(): void {
    $html = '<hr /> <p><a href="http://www.yale.edu"><img alt="yale logo" src="/sites/default/files/images/yaleuniv-blue.png" style="width:150px; height:60px; float:left" width="150" height="60" /></a> '
      . '<a href="http://www.si.edu"><img alt="smithsonian logo" src="/sites/default/files/images/SI%20logo_75.png" style="width:75px; height:75px; float:right" width="75" height="75" /></a></p>';
    $found = HtmlToLayoutBuilder::footerLogos($html, 'yale-smithsonian.yale.edu');
    $this->assertSame([['src' => '/sites/default/files/images/SI%20logo_75.png', 'alt' => 'smithsonian logo', 'url' => 'http://www.si.edu']], $found['logos']);
    $this->assertSame(1, $found['yale']);
    $this->assertSame('', $found['html']);
    // An unnamed small image linking to an outside org counts too; the rest of
    // the body stays.
    $found = HtmlToLayoutBuilder::footerLogos('<p>Welcome.</p><p><a href="https://www.si.edu"><img src="/files/si.png" width="90" height="90" alt="Smithsonian"></a></p>', 'x.yale.edu');
    $this->assertCount(1, $found['logos']);
    $this->assertStringContainsString('Welcome.', $found['html']);
    $this->assertStringNotContainsString('si.png', $found['html']);
  }

  /**
   * A logo beside text, a photo, or a small image linking inside stays put.
   *
   * @covers ::footerLogos
   */
  public function testImagesThatAreNotLoneLogosStay(): void {
    $cases = [
      '<p><img src="/files/partner-logo.png" alt="Partner logo"> Our partner since 2010.</p>',
      '<p><a href="https://www.si.edu"><img src="/files/field-trip.jpg" width="800" height="500" alt="Students at the museum"></a></p>',
      '<p><a href="/about"><img src="/files/icon.png" width="60" height="60" alt="About"></a></p>',
      '<p>No images here.</p>',
    ];
    foreach ($cases as $html) {
      $found = HtmlToLayoutBuilder::footerLogos($html, 'x.yale.edu');
      $this->assertSame([], $found['logos'], $html);
      $this->assertSame(0, $found['yale'], $html);
      $this->assertSame($html, $found['html']);
    }
  }

}
