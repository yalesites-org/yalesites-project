<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from the POC round 2 boards, all 8 answered (2026-10-23).
 *
 * @group ys_migrate_spike
 */
class BoardRoundThreeTest extends UnitTestCase {

  /**
   * Saga FAQ: <div> paragraphs and <div>&nbsp;</div> spacers stay paragraphs.
   */
  public function testDivParagraphs(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<div>First <strong>bold</strong> line.</div><div>&nbsp;</div><div>Second line.</div>');
    $this->assertSame('text', $parts[0]['type']);
    $this->assertSame('<p>First <strong>bold</strong> line.</p><p>Second line.</p>', $parts[0]['html']);
  }

  /**
   * Sharecenter: <li><p>..</p></li> isn't double spaced.
   */
  public function testListItemParagraphs(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<ul><li><p>yoga</p></li><li><p>journaling</p></li></ul>');
    $this->assertSame('<ul><li>yoga</li><li>journaling</li></ul>', $parts[0]['html']);
  }

  /**
   * Stem-perl: a bold link on its own line stays a link, not a heading.
   */
  public function testBoldLinkIsNotHeading(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><strong><a href="https://news.example/a">https://news.example/a</a></strong></p><p>Next.</p>');
    $this->assertStringNotContainsString('<h2', $parts[0]['html']);
    $this->assertStringContainsString('<a href="https://news.example/a">', $parts[0]['html']);
  }

  /**
   * Queue ruling: jump links keep their targets.
   */
  public function testAnchorsKeepIds(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><a href="#hours">Hours</a></p><h2 id="hours">Hours</h2><p><a name="fees"></a>Fees apply.</p>');
    $this->assertStringContainsString('<h2 id="hours">', $parts[0]['html']);
    $this->assertStringContainsString('<a id="fees"></a>', $parts[0]['html']);
    $this->assertStringContainsString('href="#hours"', $parts[0]['html']);
  }

  /**
   * Queue ruling: a list of 6+ links becomes a Link Grid; 5 stays a list.
   */
  public function testLinkGrid(): void {
    $li = static fn(int $n) => implode('', array_map(static fn($i) => "<li><a href=\"/p$i\">Page $i</a></li>", range(1, $n)));
    $parts = HtmlToLayoutBuilder::splitHtml("<ul>{$li(6)}</ul>");
    $this->assertSame('link_grid', $parts[0]['type']);
    $this->assertCount(6, $parts[0]['links']);
    $this->assertSame('text', HtmlToLayoutBuilder::splitHtml("<ul>{$li(5)}</ul>")[0]['type']);
    $this->assertSame('internal:/p1', HtmlToLayoutBuilder::linkUri('/p1'));
  }

  /**
   * Queue ruling: D7 news/blog/reflection lists are Post Lists; calendars are Event Lists.
   */
  public function testListBlockFor(): void {
    $this->assertSame('post_list', D7Context::listBlockFor('news-block_2'));
    $this->assertSame('post_list', D7Context::listBlockFor('reflections-block'));
    $this->assertSame('event_list', D7Context::listBlockFor('calendar_list-block_5'));
    $this->assertNull(D7Context::listBlockFor('Congregations-block_1'));
  }

  /**
   * The list marker paragraph becomes a list piece.
   */
  public function testListMarker(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Intro.</p><p>[[spike:post_list:Reflections]]</p>');
    $this->assertSame(['text', 'list'], array_column($parts, 'type'));
    $this->assertSame('post_list', $parts[1]['bundle']);
    $this->assertSame('Reflections', $parts[1]['heading']);
  }

  /**
   * Rotc: an image's title is its caption (the D7 theme showed it).
   */
  public function testImageTitleIsCaption(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/a.jpg" alt="Cadets" title="Cadets at the 2019 parade"></p>');
    $this->assertSame('Cadets at the 2019 parade', $parts[0]['caption']);
  }

  /**
   * Saga: pasted image data D7 broke (no "data:") is dropped quietly.
   */
  public function testBrokenImageDataSkipped(): void {
    $this->assertSame([], HtmlToLayoutBuilder::splitHtml('<p><img src="image/jpeg;base64,AAAA"></p>'));
  }

  /**
   * Live check: D7's wrapper id for a views block, to see if the page shows it.
   */
  public function testBlockCssId(): void {
    $this->assertSame('block-views-reflections-block-1', D7Context::blockCssId('views', 'reflections-block_1'));
    $this->assertSame('block-views-calendar-list-block-5', D7Context::blockCssId('views', 'calendar_list-block_5'));
  }

  /**
   * Round 3: the D7 event contact is a contact line, not the event website.
   */
  public function testContactLine(): void {
    $this->assertSame('<p><strong>Contact:</strong><br><a href="https://x.edu/a">Alison Cunningham</a><br><a href="mailto:a@yale.edu">a@yale.edu</a><br>203-432-0000</p>',
      HtmlToLayoutBuilder::contactLine(['title' => 'Alison Cunningham', 'url' => 'https://x.edu/a'], 'a@yale.edu', '203-432-0000'));
    $this->assertSame('', HtmlToLayoutBuilder::contactLine([], '', ''));
  }

  /**
   * Round 4 (stem-perl): two images side by side, no text, become one.
   */
  public function testTwoSideBySideImagesMerge(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/a.png" style="width:200px"><img src="/sites/default/files/b.jpg" style="width:308px"></p>');
    $this->assertSame('merged', $parts[0]['type']);
    $this->assertCount(2, $parts[0]['images']);
    // Too wide together, or with text: not one picture.
    $this->assertNotSame('merged', HtmlToLayoutBuilder::splitHtml('<p><img src="/a.png" style="width:600px"><img src="/b.png" style="width:600px"></p>')[0]['type'] ?? '');
  }

  /**
   * Round 4: lists use the View block with posts or events.
   */
  public function testViewParams(): void {
    $post = json_decode(HtmlToLayoutBuilder::viewParams('post_list'), TRUE);
    $this->assertSame(['post'], $post['filters']['types']);
    $this->assertSame('field_publish_date:DESC', $post['sort_by']);
    $event = json_decode(HtmlToLayoutBuilder::viewParams('event_list'), TRUE);
    $this->assertSame('future', $event['filters']['event_time_period']);
  }

  /**
   * Round 5 (sharecenter): text after a link in <li><p> isn't doubled.
   */
  public function testListItemTextNotDoubled(): void {
    $parts = HtmlToLayoutBuilder::splitHtml("<ul>\n<li>\n<p><a href=\"/y\">Two</a>&nbsp;[ug]</p>\n</li>\n</ul>");
    $this->assertSame(1, substr_count($parts[0]['html'], '[ug]'));
  }

}
