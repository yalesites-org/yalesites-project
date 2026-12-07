<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for the sample-30 fixes and Michael's Dec 6 rulings.
 *
 * @group ys_migrate_spike
 */
class SampleThirtyFixesTest extends UnitTestCase {

  /**
   * Upcoming Events (yalesite187): Date module filter keeps "now" in default_date.
   */
  public function testDateFilterDefaultNowIsUpcoming(): void {
    $filters = [
      'status' => ['id' => 'status', 'table' => 'node', 'field' => 'status', 'value' => 1],
      'date_filter' => ['id' => 'date_filter', 'table' => 'node', 'field' => 'date_filter', 'operator' => '>=', 'default_date' => 'now'],
    ];
    $this->assertSame('future', D7Context::periodFromFilters($filters));
    $filters['date_filter']['operator'] = '<';
    $this->assertSame('past', D7Context::periodFromFilters($filters));
  }

  /**
   * An h5 with no heading above it is a label, not an H2 (yalesite1048).
   */
  public function testOrphanSmallHeadingBecomesBold(): void {
    $stack = [];
    [$html] = HtmlToLayoutBuilder::fixHeadings('<h5>Inscription 1</h5><p>x</p>', $stack);
    $this->assertSame('<p><strong>Inscription 1</strong></p><p>x</p>', $html);
    // Nested under real headings it keeps its place in the order.
    $stack = [];
    [$html] = HtmlToLayoutBuilder::fixHeadings('<h2>A</h2><h3>B</h3><h5>C</h5>', $stack);
    $this->assertSame('<h2>A</h2><h3>B</h3><h4>C</h4>', $html);
  }

  /**
   * A small image floated inside a span in a paragraph wraps (yalesite218/bio).
   */
  public function testFloatedImageInSpanWraps(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><span><img alt="" src="/sites/default/files/a.jpeg" style="width:157px; height:200px; float:right" width="157" height="200" />Damon grew up in California.</span> <a href="http://x.edu/">Sam</a><span> on brains.</span></p><p>More text.</p>');
    $this->assertSame('wrapped', $parts[0]['type']);
    $this->assertSame('right', $parts[0]['position']);
    $this->assertTrue($parts[0]['small']);
    $this->assertStringContainsString('<a href="http://x.edu/">Sam</a>', $parts[0]['html']);
    $this->assertStringContainsString('More text.', $parts[0]['html']);
    $this->assertCount(1, $parts);
  }

  /**
   * Event contact link with no scheme gets https (yalesite956, yalesite1048).
   */
  public function testContactLinkGetsScheme(): void {
    $this->assertSame('<p><strong>Contact:</strong><br><a href="https://www.ypp.org">YPP</a></p>', HtmlToLayoutBuilder::contactLine(['title' => 'YPP', 'url' => 'www.ypp.org'], '', ''));
  }

  /**
   * A resized D7 image with no width attribute reads at its file width.
   */
  public function testResizedImageWidthFromFileName(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<img src="/sites/default/files/resize/images/IMG_2796-157x200.jpeg">');
    $this->assertSame(157, HtmlToLayoutBuilder::drawnWidth($doc->getElementsByTagName('img')->item(0)));
  }

  /**
   * Adjacent links to one URL merge into one link (yalesite956).
   */
  public function testAdjacentSameLinksMerge(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>(<a href="http://cdips.physics.berkeley.edu">U</a><a href="http://cdips.physics.berkeley.edu">C</a><a href="http://cdips.physics.berkeley.edu"> Berkeley CDIPS</a>)</p>');
    $this->assertStringContainsString('<a href="http://cdips.physics.berkeley.edu">UC Berkeley CDIPS</a>', $parts[0]['html']);
  }

  /**
   * Ruling 7: likely person pages are spotted for the owner list.
   */
  public function testLikelyPersonPage(): void {
    $bio = '<p><img src="/a.jpg">Damon grew up in California. <a href="mailto:d@yale.edu">Email</a></p>';
    $this->assertNotSame('', HtmlToLayoutBuilder::likelyPersonPage('Bio', $bio));
    $this->assertNotSame('', HtmlToLayoutBuilder::likelyPersonPage('Damon A. Clark', $bio));
    $this->assertSame('', HtmlToLayoutBuilder::likelyPersonPage('Research Projects', $bio));
    $this->assertSame('', HtmlToLayoutBuilder::likelyPersonPage('Bio', '<p><img src="/a.jpg"><img src="/b.jpg"></p>'));
  }

  /**
   * A slide banner centers its crop on the upper third.
   */
  public function testBannerFocusPoint(): void {
    $this->assertSame([600, 266], HtmlToLayoutBuilder::bannerFocusPoint(1200, 800));
  }

  /**
   * Ruling 5: only a D7 grid style stays cards.
   */
  public function testGridStyle(): void {
    $this->assertTrue(D7Context::isGridStyle('grid'));
    $this->assertFalse(D7Context::isGridStyle('default'));
    $this->assertFalse(D7Context::isGridStyle('list'));
  }

}
