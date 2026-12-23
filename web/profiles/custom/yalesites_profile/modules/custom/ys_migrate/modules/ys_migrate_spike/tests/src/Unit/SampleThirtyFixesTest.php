<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\DocumentUsed;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\SmartDate;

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
   * An h5 with no heading above it (yalesite1048).
   *
   * Demo board round 3 (Michael, Dec 8) replaces the Dec 6 fix: it is a
   * heading at the next free level (bold text is what Editoria11y flags).
   */
  public function testOrphanSmallHeadingBecomesBold(): void {
    $stack = [];
    [$html] = HtmlToLayoutBuilder::fixHeadings('<h5>Inscription 1</h5><p>x</p>', $stack);
    $this->assertSame('<h2>Inscription 1</h2><p>x</p>', $html);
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

  /**
   * Dec 7 (pbe-yale-edu): sidebar_left / sidebar_right themes have sidebars.
   */
  public function testLeftRightSidebarRegions(): void {
    $this->assertContains('sidebar_right', D7Context::SIDEBAR_REGIONS);
    $this->assertContains('sidebar_left', D7Context::SIDEBAR_REGIONS);
    $this->assertSame('left', D7Context::sidebarSide('sidebar_left', []));
    $this->assertSame('right', D7Context::sidebarSide('sidebar_right', []));
    $this->assertSame('right', D7Context::sidebarSide('sidebar_left', ['sidebar_left' => 'right']));
  }

  /**
   * Dec 7 (yalesite283): a mailto link goes to the address it shows.
   */
  public function testMailtoFollowsShownAddress(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Director (<a href="mailto:richard.prum@yale.edu">priyamvada.natarajan@yale.edu</a>)</p><p>Ask <a href="mailto:ty.kamp@yale.edu">Ty Kamp</a> or <a href="mailto:Ty.Kamp@yale.edu">ty.kamp@yale.edu</a>.</p>');
    $html = $parts[0]['html'];
    $this->assertStringContainsString('<a href="mailto:priyamvada.natarajan@yale.edu">priyamvada.natarajan@yale.edu</a>', $html);
    $this->assertStringNotContainsString('richard.prum', $html);
    // A name as the words, or the same address in other case, is left alone.
    $this->assertStringContainsString('<a href="mailto:ty.kamp@yale.edu">Ty Kamp</a>', $html);
    $this->assertStringContainsString('<a href="mailto:Ty.Kamp@yale.edu">ty.kamp@yale.edu</a>', $html);
  }

  /**
   * Dec 7 (yalesite313): a document on another site keeps its own address.
   */
  public function testOtherSiteDocumentKeepsItsHref(): void {
    $ehs = 'https://ehs.yale.edu/sites/default/files/files/laboratory-chemical-hygiene-plan.pdf';
    $this->assertSame($ehs, HtmlToLayoutBuilder::documentHref($ehs, 'd7', 'hollandgroup.yale.edu'));
    // The site's own files, with or without www, still point at the copy.
    $this->assertSame('/sites/default/files/d7/files/a.pdf', HtmlToLayoutBuilder::documentHref('https://www.hollandgroup.yale.edu/sites/default/files/files/a.pdf', 'd7', 'hollandgroup.yale.edu'));
    $this->assertSame('/sites/default/files/d7/files/a.pdf', HtmlToLayoutBuilder::documentHref('/sites/default/files/files/a.pdf', 'd7', 'hollandgroup.yale.edu'));
  }

  /**
   * Dec 7 (yalesite561, yalesite317): no extra link under a linked image.
   */
  public function testRedundantImageLinkDropped(): void {
    $parts = HtmlToLayoutBuilder::redundantImageLinks([
      ['type' => 'text', 'html' => '<p><a href="https://campuspress.yale.edu/weaponofchoice/">Weapon of Choice</a></p>'],
      ['type' => 'image', 'src' => '/a.jpg', 'alt' => '', 'link' => 'https://campuspress.yale.edu/weaponofchoice', 'link_text' => ''],
      ['type' => 'image', 'src' => '/b.jpeg', 'alt' => '', 'link' => '/sites/default/files/images/Innovation%20Sticks%20Tile.jpeg', 'link_text' => ''],
      ['type' => 'text', 'html' => '<p>Unrelated <a href="/elsewhere">link</a></p>'],
      ['type' => 'image', 'src' => '/c.png', 'alt' => '', 'link' => 'https://only-here.example.org', 'link_text' => ''],
    ]);
    // Same address as the text above it, and a link to the image file: gone.
    $this->assertSame('', $parts[1]['link']);
    $this->assertSame('', $parts[2]['link']);
    // A link found nowhere else is kept.
    $this->assertSame('https://only-here.example.org', $parts[4]['link']);
  }

  /**
   * Dec 7 (review finding 2): a linked file name with raw spaces is seen.
   */
  public function testLinkedUrisWithRawSpaces(): void {
    $uris = DocumentUsed::linkedUris('<a href="/sites/default/files/files/My File (3).pdf">x</a> <a href=\'/sites/default/files/a b.docx\'>y</a>', 'sites/default/files');
    $this->assertContains('public://files/My File (3).pdf', $uris);
    $this->assertContains('public://a b.docx', $uris);
    // A menu or link field path with no quotes is read whole.
    $this->assertContains('public://docs/Annual Plan.pdf', DocumentUsed::linkedUris('/sites/default/files/docs/Annual Plan.pdf', 'sites/default/files'));
  }

  /**
   * Dec 7 (review finding 3): a sidebar or column list renders as its slot.
   */
  public function testSlotListUsesSlotViewMode(): void {
    $this->assertSame('condensed', json_decode(HtmlToLayoutBuilder::slotViewParams('post_list', '', 'condensed'), TRUE)['view_mode']);
    $this->assertSame('card', json_decode(HtmlToLayoutBuilder::slotViewParams('event_list', '', 'card', 'future'), TRUE)['view_mode']);
  }

  /**
   * Dec 7 (review finding 5): year headings stay headings.
   */
  public function testYearHeadingsStayHeadings(): void {
    foreach (['2024', '2025-2026', '2025-26', 'May 2024', 'Fall 2024', '2024 (4)', '2020 (12)'] as $t) {
      $this->assertFalse(HtmlToLayoutBuilder::isDateTimeText($t), $t);
    }
    foreach (['7:00 PM - 9:00 PM', 'March 3, 2026', '10am-12pm', 'Noon'] as $t) {
      $this->assertSame($t !== 'Noon', HtmlToLayoutBuilder::isDateTimeText($t), $t);
    }
    $stack = [];
    $this->assertSame('<h2>2024</h2><p>x</p><h2>2023</h2>', HtmlToLayoutBuilder::fixHeadings('<h2>2024</h2><p>x</p><h2>2023</h2>', $stack)[0]);
  }

  /**
   * Dec 7 (review finding 10): an all-day event is 00:00 to 23:59.
   */
  public function testAllDayEvent(): void {
    $one = SmartDate::allDay('2026-03-03 00:00:00', '2026-03-03 00:00:00', 'America/New_York');
    $this->assertSame((new \DateTime('2026-03-03 00:00', new \DateTimeZone('America/New_York')))->getTimestamp(), $one['value']);
    $this->assertSame(1439, $one['duration']);
    $this->assertSame(1439 + 2 * 1440, SmartDate::allDay('2026-03-03T00:00:00', '2026-03-05T00:00:00', 'America/New_York')['duration']);
    $this->assertSame(1439, SmartDate::allDay('2026-03-03', '', 'America/New_York')['duration']);
    // Any time of day is not all-day.
    $this->assertNull(SmartDate::allDay('2026-03-03 00:00:00', '2026-03-03 10:00:00', 'America/New_York'));
    $this->assertNull(SmartDate::allDay('2026-03-03 19:00:00', '', 'America/New_York'));
  }

  /**
   * Dec 7 (review finding 6): a links box with inner headings is not a grid.
   */
  public function testLinkBoxWithInnerHeadingsIsNotAGrid(): void {
    $this->assertSame([], HtmlToLayoutBuilder::linkListLinks('<ul><li><a href="/a">A</a></li></ul><h3>Related sites</h3><ul><li><a href="/b">B</a></li></ul>'));
    // A heading above the first link is the box title: still a grid.
    $this->assertCount(2, HtmlToLayoutBuilder::linkListLinks('<h3>Resources</h3><ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li></ul>'));
  }

  /**
   * Dec 7 second pass (yalesite218 /bio): a float in a span wraps the paragraph.
   */
  public function testFloatInSpanWrapsWholeParagraph(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><span><img alt="" src="/sites/default/files/images/a.jpeg" style="width:157px; height:200px; float:right" />Damon worked with </span><a href="http://x.edu/">Sam Wang</a><span> on brains.</span></p>');
    $this->assertCount(1, $parts);
    $this->assertSame('wrapped', $parts[0]['type']);
    $this->assertSame('right', $parts[0]['position']);
    $this->assertStringContainsString('Sam Wang</a>', $parts[0]['html']);
    $this->assertStringContainsString('on brains.', $parts[0]['html']);
  }

  /**
   * Dec 7 second pass (yalesite561 books): a YouTube text link isn't a video.
   */
  public function testOnlyPlayersAreVideos(): void {
    $doc = new \DOMDocument();
    @$doc->loadHTML('<div id="r"><p>Watch <a href="https://www.youtube.com/watch?v=abcdefghijk">the talk</a>.</p><a href="https://youtu.be/bbbbbbbbbbb"><img src="t.jpg"></a><iframe src="https://www.youtube.com/embed/ccccccccccc"></iframe></div>');
    $urls = D7Context::playerUrls($doc->getElementById('r'));
    $this->assertStringNotContainsString('abcdefghijk', $urls);
    $this->assertStringContainsString('bbbbbbbbbbb', $urls);
    $this->assertStringContainsString('ccccccccccc', $urls);
  }

  /**
   * Dec 7 second pass: an image's key is the same for its sizes and styles.
   */
  public function testImageKey(): void {
    $this->assertSame('book cover.jpg', HtmlToLayoutBuilder::imageKey('/sites/default/files/styles/thumbnail/public/Book%20Cover.jpg?itok=x'));
    $this->assertSame('book cover.jpg', HtmlToLayoutBuilder::imageKey('/sites/default/files/resize/Book%20Cover-194x300.jpg'));
    $this->assertSame(['a.png', 'b.png'], HtmlToLayoutBuilder::imageKeys('<img src="/x/a.png"><p><img alt="" src="/y/B.png"></p>'));
  }

  /**
   * Dec 7 second pass (pbe-yale-edu): content_after is below the body.
   */
  public function testContentAfterIsBelow(): void {
    $this->assertContains('content_after', D7Context::BELOW_REGIONS);
  }

  /**
   * Dec 7 second pass (yalesite671 /rental_faq): question headings.
   */
  public function testFaqHeadingsBecomeAccordion(): void {
    $faq = '<p>Intro</p><h4><strong>How many seats?</strong></h4><p>2,651.</p><h4>When is payment due?</h4><p>Before.</p><h4>Can I see photos?</h4><p>Yes.</p>';
    $out = HtmlToLayoutBuilder::faqHeadingsAccordion($faq);
    $this->assertStringContainsString('<p>[accordion]</p><h4>', $out);
    $this->assertStringEndsWith('<p>[/accordion]</p>', $out);
    $parts = HtmlToLayoutBuilder::splitHtml($out);
    $acc = array_values(array_filter($parts, static fn($p) => $p['type'] === 'accordion'));
    $this->assertCount(3, $acc[0]['items']);
    // Mostly not questions, or only two: unchanged.
    $mixed = '<h2>About</h2><h2>Staff</h2><h2>Rooms</h2><h2>Hours</h2><h3>A?</h3><p>x</p><h3>B?</h3><p>y</p><h3>C?</h3><p>z</p>';
    $this->assertSame($mixed, HtmlToLayoutBuilder::faqHeadingsAccordion($mixed));
    // Hub note (yalesite170 /faq): bold question paragraphs count too.
    $bold = '<p><strong>Can I join second year?</strong></p><p><em>Take the test.</em></p><p><strong>Do you have degrees?</strong></p><p>Yes.</p><p><strong>Is there a club?</strong></p><p>Yes.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml(HtmlToLayoutBuilder::faqHeadingsAccordion($bold));
    $this->assertSame('accordion', $parts[0]['type']);
    $this->assertSame('Can I join second year?', $parts[0]['items'][0]['heading']);
    $this->assertSame('<p>No questions here.</p>', HtmlToLayoutBuilder::faqHeadingsAccordion('<p>No questions here.</p>'));
    $two = '<h3>A?</h3><p>x</p><h3>B?</h3><p>y</p><h3>Notes</h3>';
    $this->assertSame($two, HtmlToLayoutBuilder::faqHeadingsAccordion($two));
  }

  /**
   * Dec 7 second pass (yalesite170): homepage cards take longer text.
   */
  public function testHomepageCardsTakeLongText(): void {
    $long = str_repeat('Program details and more words. ', 15);
    $card = static fn($h, $href) => '<h3>' . $h . '</h3><p>' . $long . '</p><p><a href="' . $href . '">Learn more</a></p>';
    $front = HtmlToLayoutBuilder::cardGroups([[1, $card('Modern Arabic', '/a'), NULL], [2, $card('Classical Arabic', '/b'), NULL]], TRUE);
    $this->assertCount(1, $front);
    $this->assertStringContainsString('data-spike-cards="long"', $front[0][1]);
    $inner = HtmlToLayoutBuilder::cardGroups([[1, $card('A', '/a'), NULL], [2, $card('B', '/b'), NULL], [3, $card('C', '/c'), NULL]]);
    $this->assertCount(3, $inner);
  }

  /**
   * Dec 7 second pass (yalesite801): a link split at a span edge is one link.
   */
  public function testLinkSplitAtSpanMerges(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Yale is &quot;<a href="http://president.yale.edu/goals">t</a><span><a href="http://president.yale.edu/goals">o be the research university</a> most committed</span></p>');
    $this->assertSame(1, substr_count($parts[0]['html'], '<a '));
    $this->assertStringContainsString('>to be the research university</a>', $parts[0]['html']);
  }

  /**
   * Dec 7 second pass (yalesite801): a table with headings in it is flagged.
   */
  public function testLayoutTableFlagged(): void {
    HtmlToLayoutBuilder::splitHtml('<table><tr><td><h5>Principles</h5></td><td><p>Text one.</p></td></tr><tr><td><h5>Search</h5></td><td><p>Text two.</p></td></tr><tr><td><h5>Offer</h5></td><td><p>Text three.</p></td></tr></table>');
    $this->assertNotEmpty(array_filter(HtmlToLayoutBuilder::splitNotes(), static fn($n) => str_starts_with($n, 'Table used for page layout')));
    HtmlToLayoutBuilder::splitHtml('<table><tr><th>Name</th><th>Room</th></tr><tr><td>A</td><td>101</td></tr></table>');
    $this->assertEmpty(array_filter(HtmlToLayoutBuilder::splitNotes(), static fn($n) => str_starts_with($n, 'Table used for page layout')));
  }

}
