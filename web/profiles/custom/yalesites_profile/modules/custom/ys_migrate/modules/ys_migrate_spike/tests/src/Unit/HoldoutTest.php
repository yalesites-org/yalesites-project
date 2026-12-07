<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Location;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\EventCta;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExternalRedirect;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FieldShown;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FrontOnly;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\LinkUri;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ListLabel;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\MenuParentVisible;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonName;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceAuthors;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\SmartDate;

/**
 * Fixtures from the holdout test: 13 sites the rules never saw (2026-10-23).
 *
 * @group ys_migrate_spike
 */
class HoldoutTest extends UnitTestCase {

  /**
   * A D7 menu_links row plus the facts the plugin looks up.
   */
  private static function link(string $path, bool $routed = TRUE, ?bool $published = NULL, int $hidden = 0, int $external = 0): array {
    $link = [
      'hidden' => $hidden,
      'external' => $external,
      'link_path' => $path,
      'router_exists' => $routed,
    ];
    if ($published !== NULL) {
      $link['target_published'] = $published;
    }
    return $link;
  }

  /**
   * Hazarigroup: "Research" twice. One was a deleted View's page (no route).
   */
  public function testMenuLinkWithNoRouteIsLeftOut(): void {
    $link = self::link('research', FALSE);
    $this->assertStringContainsString('no longer exists', MenuParentVisible::hiddenReason($link, TRUE));
    // Its "Overview" child goes with it.
    $this->assertStringContainsString('parent that points at a D7 path', MenuParentVisible::hiddenReason($link, FALSE));
  }

  /**
   * Science: "About Us" twice. One pointed at a deleted node.
   */
  public function testMenuLinkToDeletedNodeIsLeftOut(): void {
    $link = self::link('node/6', TRUE, FALSE);
    $this->assertStringContainsString('deleted or unpublished', MenuParentVisible::hiddenReason($link, TRUE));
  }

  /**
   * Links D7 does show stay: a live node, <front>, an external link.
   */
  public function testShownMenuLinksStay(): void {
    $this->assertNull(MenuParentVisible::hiddenReason(self::link('node/29', TRUE, TRUE), TRUE));
    $this->assertNull(MenuParentVisible::hiddenReason(self::link('<front>'), TRUE));
    $this->assertNull(MenuParentVisible::hiddenReason(self::link('https://yale.edu', FALSE, NULL, 0, 1), TRUE));
    // A hidden ancestor still hides its children (round 4).
    $this->assertNotNull(MenuParentVisible::hiddenReason(self::link('node/3', TRUE, NULL, 1), FALSE));
  }

  /**
   * Eight homepages lost their hero: three D7 slideshow views were unknown.
   */
  public function testSlideshowViews(): void {
    $this->assertSame('rotating_header_image', D7Context::slideshowFor('rotating_header_image-block')['type']);
    $this->assertSame('DESC', D7Context::slideshowFor('rotating_header_image-block')['order']);
    $this->assertSame('yale_rotating_feature', D7Context::slideshowFor('yale_rotating_feature-block')['type']);
    $this->assertSame('rotating_feature', D7Context::slideshowFor('Feature-block')['type']);
    $this->assertSame('rotating_feature', D7Context::slideshowFor('rotating_feature-block')['type']);
    // Hub feedback (2026-12-03, archaeology): the longer view name.
    $this->assertSame('rotating_feature', D7Context::slideshowFor('home_page_rotating_feature-block')['type']);
    $this->assertSame('yale_rotating_feature', D7Context::slideshowFor('yale_rotating_feature-block')['type']);
    $this->assertNull(D7Context::slideshowFor('news-block'));
  }

  /**
   * Science: the live page, not the region name, says above or below.
   *
   * Its theme draws "preface" blocks under the body.
   */
  public function testLivePosition(): void {
    $html = '<div id="block-system-main">Intro</div><div id="block-views-news-block">News</div>';
    $main = D7Context::livePosition($html, 'block-system-main');
    $this->assertGreaterThan($main, D7Context::livePosition($html, 'block-views-news-block'));
    $this->assertNull(D7Context::livePosition($html, 'block-block-9'));
    $this->assertNull(D7Context::livePosition(NULL, 'block-system-main'));
  }

  /**
   * Titleix: the cards mini panel shows on "<front>" and "test" only.
   */
  public function testFrontOnlyPages(): void {
    $this->assertTrue(D7Context::matchPath([], "<front>\ntest", TRUE));
    $this->assertFalse(D7Context::matchPath([], "node/464", TRUE));
  }

  /**
   * Cbic: the banner is the slide live D7 shows first, not the newest.
   */
  public function testSlideLiveShowsFirstLeads(): void {
    $html = '<div id="block-views-rotating-header-image-block"><img src="/sites/default/files/styles/adaptive/public/img_0156.jpg?itok=x"></div>';
    $this->assertSame('img_0156.jpg', D7Context::firstImageIn($html, 'block-views-rotating-header-image-block'));
    $slides = [['uri' => 'public://cbic_banner3.png'], ['uri' => 'public://img_0156.jpg']];
    $this->assertSame('public://img_0156.jpg', D7Context::slideFirst($slides, 'img_0156.jpg')[0]['uri']);
    $this->assertSame($slides, D7Context::slideFirst($slides, NULL));
    $bg = '<div id="block-views-feature-block"><span style="background-image: url(\'/files/group%20photo.jpg\')"></span></div>';
    $this->assertSame('group photo.jpg', D7Context::firstImageIn($bg, 'block-views-feature-block'));
  }

  /**
   * World-toolkit: the "news" view's block listed policy pages, not news.
   */
  public function testListKindNeedsMatchingTypes(): void {
    $this->assertFalse(D7Context::kindMatchesTypes('post_list', ['guidance_and_policies_list']));
    $this->assertTrue(D7Context::kindMatchesTypes('post_list', ['news']));
    $this->assertTrue(D7Context::kindMatchesTypes('post_list', []));
    $this->assertTrue(D7Context::kindMatchesTypes('event_list', ['event']));
  }

  /**
   * Jst.chem: a "user" timezone field stores UTC; "none" is Yale wall-clock.
   */
  public function testDateFieldStoredZone(): void {
    $this->assertSame('UTC', SmartDate::storedZone(['tz_handling' => 'user', 'timezone_db' => 'UTC'], 'America/New_York'));
    $this->assertSame('America/New_York', SmartDate::storedZone(['tz_handling' => 'none', 'timezone_db' => ''], 'America/New_York'));
    $this->assertSame('America/New_York', SmartDate::storedZone([], 'America/New_York'));
  }

  /**
   * Yalewell: D7 stored "false" in an empty address line and hid it.
   */
  public function testLocationDropsFalse(): void {
    $loc = [
      'name' => 'Silliman College (SM)',
      'street' => '505 College Street',
      'additional' => 'false',
      'city' => 'New Haven',
      'province' => 'CT',
    ];
    $this->assertSame('Silliman College (SM), 505 College Street, New Haven, CT', D7Location::line($loc));
  }

  /**
   * Englishinstitute: a header logo is not a banner; sharecenter's is.
   */
  public function testBannerSized(): void {
    $this->assertFalse(D7Context::bannerSized(220, 60));
    $this->assertTrue(D7Context::bannerSized(978, 300));
    $this->assertFalse(D7Context::bannerSized(800, 600));
  }

  /**
   * Epe: a lecture series on three days keeps all three dates.
   */
  public function testEventKeepsEveryDate(): void {
    $plugin = new SmartDate(['timezone' => 'America/New_York'], 'spike_smartdate', []);
    $executable = $this->createMock(MigrateExecutableInterface::class);
    $row = $this->createMock(Row::class);
    $items = [
      ['value' => '2019-11-12 17:00:00', 'value2' => '2019-11-12 18:30:00'],
      ['value' => '2019-11-13 17:00:00', 'value2' => '2019-11-13 18:30:00'],
      ['value' => '2019-11-14 17:00:00', 'value2' => ''],
    ];
    $out = $plugin->transform($items, $executable, $row, 'field_event_date');
    $this->assertCount(3, $out);
    $this->assertSame(90, $out[1]['duration']);
    // No end on D7: a one-hour end, logged (Michael, 2026-10-24 evening;
    // restored Dec 7 after end-at-start dropped the date on event pages).
    $this->assertSame(60, $out[2]['duration']);
  }

  /**
   * Developers: code samples in <pre> keep their line breaks.
   */
  public function testPreKeepsLineBreaks(): void {
    $parts = HtmlToLayoutBuilder::splitHtml("<p>Run   this:</p><pre>curl \\\n  https://x.yale.edu/api</pre>");
    $this->assertStringContainsString("<pre>curl \\\n  https://x.yale.edu/api</pre>", $parts[0]['html']);
    $this->assertStringContainsString('<p>Run this:</p>', $parts[0]['html']);
  }

  /**
   * Neuroscience: D7 FAQ field pairs become one Accordion block.
   */
  public function testFaqFieldBecomesAccordion(): void {
    $html = D7Context::faqHtml([
      ['q' => 'How do I join the major?', 'a' => '<p>Apply any time.</p>'],
      ['q' => 'Which courses are required?', 'a' => 'NSCI 1600 and NSCI 3200.'],
    ]);
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame('accordion', $parts[0]['type']);
    $this->assertCount(2, $parts[0]['items']);
    $this->assertSame('Which courses are required?', $parts[0]['items'][1]['heading']);
    $this->assertSame('', D7Context::faqHtml([]));
  }

  /**
   * Ygdp: a <style> block in the body is dropped, not printed as text.
   */
  public function testStyleBlockDropped(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<style>.tooltip { color: red; }</style><p>Example (1a)</p>');
    $this->assertStringNotContainsString('tooltip', $parts[0]['html']);
    $this->assertStringContainsString('Example (1a)', $parts[0]['html']);
  }

  /**
   * Mlk: a D7 list field shows its label, not the stored key.
   */
  public function testListLabel(): void {
    $this->assertSame('Free', ListLabel::label('free', ['free' => 'Free', 'paid' => 'Ticketed']));
    $this->assertSame('other', ListLabel::label('other', ['free' => 'Free']));
  }

  /**
   * Mlk: D7 event links without a scheme get https://.
   */
  public function testLinkUri(): void {
    $this->assertSame('https://church.yale.edu', LinkUri::uri('church.yale.edu'));
    $this->assertSame('https://x.yale.edu/a', LinkUri::uri('https://x.yale.edu/a'));
    $this->assertSame('/events', LinkUri::uri('/events'));
    $this->assertSame('mailto:a@yale.edu', LinkUri::uri('mailto:a@yale.edu'));
  }

  /**
   * Neuroscience: a field D7's display hides doesn't come over.
   */
  public function testFieldShown(): void {
    $this->assertFalse(FieldShown::shown(['display' => ['default' => ['type' => 'hidden']]]));
    $this->assertTrue(FieldShown::shown(['display' => ['default' => ['type' => 'text_default']]]));
    $this->assertTrue(FieldShown::shown([]));
  }

  /**
   * Trna.research: each year's citation page lists only its own resources.
   */
  public function testResourceViewFiltersToPageCategory(): void {
    $one = json_decode(HtmlToLayoutBuilder::resourceViewParams('42'), TRUE);
    $this->assertSame([42], $one['filters']['terms_include']);
    $all = json_decode(HtmlToLayoutBuilder::resourceViewParams(), TRUE);
    $this->assertNull($all['filters']['terms_include']);
    $parts = HtmlToLayoutBuilder::splitHtml('<p>[[spike:resources:42|]]</p>');
    $this->assertSame('42', $parts[0]['filter']);
  }

  /**
   * Trna.research: a profile is named the way D7's people page named it.
   */
  public function testPersonName(): void {
    // Empty name fields: the account name.
    $this->assertSame(['title' => 'Jeffery Tharp', 'first' => 'Jeffery', 'last' => 'Tharp'], PersonName::parts('Jeffery Tharp', '', ''));
    // The fields dropped the umlaut the account name kept.
    $this->assertSame(['title' => 'Dieter Söll', 'first' => 'Dieter', 'last' => 'Söll'], PersonName::parts('Dieter Söll', 'Dieter', 'Soll'));
    $this->assertSame(['title' => 'Mayra Acosta, Ph. D.', 'first' => 'Mayra', 'last' => 'Acosta'], PersonName::parts('Mayra Acosta, Ph. D.', '', ''));
    // A NetID account name: the fields.
    $this->assertSame(['title' => 'Ana Crnkovic', 'first' => 'Ana', 'last' => 'Crnkovic'], PersonName::parts('ac123', 'Ana', 'Crnkovic'));
    // Fields that say something else stay; the title is what D7 showed.
    $this->assertSame(['title' => 'Bob Smith', 'first' => 'Robert', 'last' => 'Smith'], PersonName::parts('Bob Smith', 'Robert', 'Smith'));
  }

  /**
   * Theopenlabs: an SVG can't be image media (the page failed to render).
   */
  public function testImageMediaType(): void {
    $this->assertFalse(HtmlToLayoutBuilder::imageMediaType('public://d7/images/SACNAS.svg'));
    $this->assertTrue(HtmlToLayoutBuilder::imageMediaType('public://d7/images/Rot2.BMP', 'image/bmp'));
    $this->assertTrue(HtmlToLayoutBuilder::imageMediaType('public://d7/group photo.JPG'));
    $this->assertTrue(HtmlToLayoutBuilder::imageMediaType('public://d7/a.webp'));
    $this->assertTrue(HtmlToLayoutBuilder::imageMediaType('public://d7/images/Unknown', 'image/jpeg'));
    $this->assertFalse(HtmlToLayoutBuilder::imageMediaType('public://d7/logo.png', 'image/svg+xml'));
  }

  /**
   * Iedl: a D7 list's rows keep their titles (podcast episodes, video clips).
   */
  public function testListRowTitles(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<div><div class="views-row"><img src="/a.jpg"><h3>Episode 10</h3><p>Childcare as Infrastructure, with guests and a long description that goes on well past a title length for sure.</p></div><div class="views-row odd"><img src="/b.jpg"><span>What is the origin of the Austin Cultural Trust?</span></div></div>');
    $rows = $doc->getElementsByTagName('div');
    $this->assertSame('Episode 10', D7Context::rowTitle($rows->item(1)));
    $this->assertSame('What is the origin of the Austin Cultural Trust?', D7Context::rowTitle($rows->item(2)));
    $parts = HtmlToLayoutBuilder::splitHtml('<div><img src="/a.jpg" alt="" data-spike-title="Episode 10"><img src="/b.jpg" alt=""><img src="/c.jpg" alt=""></div>');
    $this->assertSame('gallery', $parts[0]['type']);
    $this->assertSame('Episode 10', $parts[0]['images'][0]['title']);
  }

  /**
   * Millerlab: an <img> pointing at an editor's desktop never showed on D7.
   */
  public function testShownImages(): void {
    $html = '<p><img alt="" src="/sites/default/files/images/Group_07_26_final%203.jpeg" /><img alt="" src="/Users/cfv2/Desktop/Group Jan2020.jpg" /></p>';
    $imgs = D7Context::shownImages($html);
    $this->assertCount(1, $imgs);
    $this->assertSame('/sites/default/files/images/Group_07_26_final%203.jpeg', $imgs[0][1]);
    $this->assertCount(0, D7Context::shownImages('<img src="file:///C:/x.jpg"><img src="C:\\Docs\\a.png">'));
  }

  /**
   * Changlab: the slideshow node D7's homepage lands on is the only one kept.
   */
  public function testFrontOnly(): void {
    $this->assertTrue(FrontOnly::keep('page', '5', ''));
    $this->assertTrue(FrontOnly::keep('slideshow', '18', '18'));
    $this->assertFalse(FrontOnly::keep('slideshow', '19', '18'));
    $this->assertFalse(FrontOnly::keep('slideshow', '18', ''));
  }

  /**
   * Changlab: a 100+ block news archive splits across sections, in order.
   */
  public function testSizedChunks(): void {
    $components = array_map(static fn($i) => ['n' => $i, 'pad' => str_repeat('x', 900)], range(1, 120));
    $chunks = HtmlToLayoutBuilder::sizedChunks($components);
    $this->assertGreaterThan(1, count($chunks));
    $this->assertSame($components, array_merge(...$chunks));
    foreach ($chunks as $chunk) {
      $this->assertLessThanOrEqual(48000, strlen(serialize($chunk)) - 100 * count($chunk));
    }
    $this->assertCount(1, HtmlToLayoutBuilder::sizedChunks(array_slice($components, 0, 5)));
    $this->assertSame([[]], HtmlToLayoutBuilder::sizedChunks([]));
  }

  /**
   * Kgsa: the D7 "File Attachments" files come over as links under the body.
   */
  public function testAttachmentsHtml(): void {
    $html = D7Context::attachmentsHtml([
      'label' => 'File Attachments',
      'files' => [
      ['uri' => 'public://smilegate_recruitinfo_2016.pdf', 'description' => ''],
      ['uri' => 'public://docs/a b.pdf', 'description' => 'Flyer'],
      ],
    ]);
    $this->assertStringContainsString('<h2>File Attachments</h2>', $html);
    $this->assertStringContainsString('<a href="/sites/default/files/smilegate_recruitinfo_2016.pdf">smilegate_recruitinfo_2016.pdf</a>', $html);
    $this->assertStringContainsString('href="/sites/default/files/docs/a%20b.pdf">Flyer</a>', $html);
    $this->assertSame('', D7Context::attachmentsHtml([]));
  }

  /**
   * Board 2026-10-24: D7 authors split into names, in both D7 styles.
   */
  public function testAuthorNames(): void {
    $this->assertSame([['Catherine', 'Zou']], ResourceAuthors::names('Catherine Zou'));
    $this->assertSame([['Ana', 'Crnkovic'], ['Dieter', 'Söll'], ['Noah', 'Reynolds']], ResourceAuthors::names('Ana Crnkovic, Dieter Söll and Noah Reynolds'));
    $this->assertSame([['T.', 'Mukai'], ['O.', 'Vargas-Rodriguez'], ['D.', 'Söll']], ResourceAuthors::names('Mukai, T., Vargas-Rodriguez, O. and Söll, D.'));
    $this->assertSame([['Richard', 'Betzel']], ResourceAuthors::names('Richard Betzel, et al.'));
    $this->assertSame([], ResourceAuthors::names(''));
  }

  /**
   * Board 2026-10-24: a name matching a profile is affiliated, else not.
   */
  public function testAuthorAssign(): void {
    $profiles = [12 => ['Dieter', 'Soll'], 15 => ['Noah', 'Reynolds']];
    $out = ResourceAuthors::assign([['D.', 'Söll'], ['Catherine', 'Zou'], ['Noah', 'Reynolds']], $profiles);
    $this->assertSame([12, 15], $out['affiliated']);
    $this->assertSame([['first' => 'Catherine', 'second' => 'Zou']], $out['nonaffiliated']);
    // A different first initial is a different person.
    $this->assertSame([], ResourceAuthors::assign([['K.', 'Reynolds']], $profiles)['affiliated']);
  }

  /**
   * Board 2026-10-24: a D7 event speaker is a "Speaker:" line on top.
   */
  public function testSpeakerHtml(): void {
    $this->assertSame('<p><strong>Speaker:</strong> Richard Baraniuk, Rice</p>', D7Context::speakerHtml(['Richard Baraniuk, Rice']));
    $this->assertSame('<p><strong>Speakers:</strong> A; B &amp; C</p>', D7Context::speakerHtml(['A', 'B & C']));
    $this->assertSame('', D7Context::speakerHtml([]));
  }

  /**
   * Board 2026-10-24: millerlab's 1600x875 header photo is a photo, not a logo.
   */
  public function testImageShape(): void {
    $this->assertSame('banner', D7Context::imageShape(978, 300));
    $this->assertSame('photo', D7Context::imageShape(1600, 875));
    // As live D7 draws them: millerlab's photo whole, iedl's cropped to a strip.
    $this->assertSame('photo', D7Context::shownShape(978, 535));
    $this->assertSame('banner', D7Context::shownShape(1284, 450));
    $this->assertSame('photo', D7Context::shownShape(480, 172));
    $this->assertNull(D7Context::shownShape(363, 43));
    $this->assertNull(D7Context::imageShape(220, 60));
  }

  /**
   * Board 2026-10-24: Title IX's four homepage cards become Custom Cards.
   */
  public function testHomepageCards(): void {
    $card = static fn($h, $t, $href) => "<h2 class=\"pane-title\">$h</h2> <p>$t&nbsp;</p> <p class=\"more-link\"><a href=\"$href\">LINK</a></p>";
    $out = HtmlToLayoutBuilder::cardGroups([
      [10, $card('Access Support', 'Learn about options', '/assistance-and-support'), 'cards_mini_panel'],
      [10, $card('Make a Report', 'Explore options for reporting a concern', '/reporting-options'), 'cards_mini_panel'],
      [20, '<p>Intro text</p>', NULL],
    ]);
    $this->assertCount(2, $out);
    $parts = HtmlToLayoutBuilder::splitHtml($out[0][1]);
    $this->assertSame('cards', $parts[0]['type']);
    $this->assertCount(2, $parts[0]['cards']);
    $this->assertSame(['heading' => 'Make a Report', 'text' => 'Explore options for reporting a concern', 'href' => '/reporting-options', 'title' => 'Learn more', 'img' => NULL], $parts[0]['cards'][1]);
    // Blocks that aren't all cards stay as they were.
    $mixed = HtmlToLayoutBuilder::cardGroups([[1, '<p>Just text</p>', 'm'], [2, $card('A', 'b', '/c'), 'm']]);
    $this->assertSame('<p>Just text</p>', $mixed[0][1]);
  }

  /**
   * Day round 12 (greenchemistry): every value of a D7 authors field counts.
   */
  public function testAuthorLines(): void {
    $items = [[['value' => 'Tu, Q.'], ['value' => 'Parvez, A.']], [], [['value' => 'Fatima El-Tayeb']]];
    $this->assertSame(['Tu, Q.', 'Parvez, A.', 'Fatima El-Tayeb'], ResourceAuthors::lines($items));
    $this->assertSame(['Catherine Zou'], ResourceAuthors::lines('Catherine Zou'));
    $this->assertSame([], ResourceAuthors::lines(NULL));
    $this->assertCount(3, ResourceAuthors::assign(array_merge(...array_map([ResourceAuthors::class, 'names'], ResourceAuthors::lines($items))), [])['nonaffiliated']);
  }

  /**
   * Day round 13 (directedstudies): a D7 events list's date filter says which events.
   */
  public function testEventPeriod(): void {
    $fixed = ['date_filter' => ['id' => 'date_filter', 'operator' => '>=', 'value' => ['value' => '2017-01-01', 'type' => 'date']]];
    $this->assertSame('all', D7Context::periodFromFilters($fixed));
    $upcoming = ['date_filter' => ['id' => 'date_filter', 'operator' => '>=', 'value' => ['value' => 'now', 'type' => 'offset']]];
    $this->assertSame('future', D7Context::periodFromFilters($upcoming));
    $past = ['date_filter' => ['id' => 'date_filter', 'operator' => '<', 'value' => ['value' => 'now', 'type' => 'offset']]];
    $this->assertSame('past', D7Context::periodFromFilters($past));
    $this->assertSame('all', D7Context::periodFromFilters(['status' => ['id' => 'status', 'value' => 1]]));
    $params = json_decode(HtmlToLayoutBuilder::viewParams('event_list', '', '', 'all'), TRUE);
    $this->assertSame('all', $params['filters']['event_time_period']);
    $parts = HtmlToLayoutBuilder::splitHtml('<p>[[spike:event_list:@all|What is Happening]]</p>');
    $this->assertSame('@all', $parts[0]['filter']);
    $this->assertSame('What is Happening', $parts[0]['heading']);
  }

  /**
   * Day round 13 (ywcmatsci): a layout table inside a layout table keeps its content.
   */
  public function testNestedLayoutTable(): void {
    $html = '<table><tr><td><table><tr><td rowspan="2"><iframe src="https://www.google.com/maps/embed?pb=x"></iframe></td><td><p>Campus Map<img src="/sites/default/files/images/WestCampus_Map.png" alt=""></p></td></tr><tr><td><p>Floor Plan<img src="/sites/default/files/images/Plan.png" alt=""></p></td></tr></table><p>Directions</p></td><td><p>Contact</p></td></tr></table>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $types = [];
    array_walk_recursive($parts, function ($v, $k) use (&$types) {
      if ($k === 'type') {
        $types[] = $v;
      }
    });
    $this->assertContains('embed', $types);
    $this->assertSame(1, count(array_filter($types, static fn($t) => $t === 'columns')));
    $this->assertStringContainsString('WestCampus_Map.png', json_encode($parts));
    $this->assertStringContainsString('Plan.png', json_encode($parts));
  }

  /**
   * Day round 15 (urban): PHP code in a D7 block never shows as text.
   */
  public function testWithoutPhp(): void {
    $this->assertSame('<h2>Impact</h2><div></div>', D7Context::withoutPhp("<h2>Impact</h2><div><?php print render(\$newsblock['content']); ?></div>"));
    $this->assertSame('', D7Context::withoutPhp("<?php drupal_goto('placeholder');"));
    $this->assertSame('<p>Plain</p>', D7Context::withoutPhp('<p>Plain</p>'));
  }

  /**
   * Homepage board: a homepage news list is 3 items plus D7's own more link.
   */
  public function testHomepageListMore(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<div id="block-views-news-block"><ul><li><a href="/news/a">A story</a></li></ul><div class="more-link"><a href="/news">More news...</a></div></div>');
    $this->assertSame(['href' => '/news', 'text' => 'More news'], D7Context::moreLinkIn($doc->getElementById('block-views-news-block')));
    $parts = HtmlToLayoutBuilder::splitHtml('<p>[[spike:post_list:|News|3|/news|More news]]</p>');
    $this->assertSame(3, $parts[0]['limit']);
    $this->assertSame(['href' => '/news', 'text' => 'More news'], $parts[0]['more']);
    $this->assertSame('News', $parts[0]['heading']);
    $params = json_decode(HtmlToLayoutBuilder::viewParams('post_list', '', '', '', 3), TRUE);
    $this->assertSame(['limit', 3], [$params['display'], $params['limit']]);
    // Old-style markers still parse.
    $this->assertSame('Latest', HtmlToLayoutBuilder::splitHtml('<p>[[spike:post_list:Latest]]</p>')[0]['heading']);
  }

  /**
   * Homepage board 5: a 5+ link list is a Quick Links band; text isn't.
   */
  public function testLinkListLinks(): void {
    $ul = '<h2>Research</h2><ul>' . implode('', array_map(static fn($i) => "<li><a href=\"/r$i\">Field $i</a></li>", range(1, 5))) . '</ul>';
    $links = HtmlToLayoutBuilder::linkListLinks($ul);
    $this->assertCount(5, $links);
    $this->assertSame(['title' => 'Field 1', 'url' => '/r1'], $links[0]);
    // Separators are fine; words outside the links aren't.
    $this->assertCount(2, HtmlToLayoutBuilder::linkListLinks('<p><a href="/a">A</a> | <a href="/b">B</a></p>'));
    $this->assertSame([], HtmlToLayoutBuilder::linkListLinks('<p>See our <a href="/a">people</a> page.</p>'));
    $this->assertSame([], HtmlToLayoutBuilder::linkListLinks('<p><a href="/a"><img src="x.jpg" alt="A"></a></p>'));
  }

  /**
   * Homepage board 6: contact, address and hours blocks go to the footer.
   */
  public function testIsContactBlock(): void {
    $this->assertTrue(HtmlToLayoutBuilder::isContactBlock('Contact Us', '<p>Room 210</p>'));
    $this->assertTrue(HtmlToLayoutBuilder::isContactBlock('', '<p>270 Whitney Ave<br>New Haven, CT 06511<br>203-432-1234</p>'));
    $this->assertTrue(HtmlToLayoutBuilder::isContactBlock('', '<p>Phone: (203) 432-1234</p><p><a href="mailto:x@yale.edu">x@yale.edu</a></p>'));
    // One signal alone, a long block, or a map is not a contact block.
    $this->assertFalse(HtmlToLayoutBuilder::isContactBlock('', '<p>Call us at 203-432-1234 to learn about the program.</p>'));
    $this->assertFalse(HtmlToLayoutBuilder::isContactBlock('Contact', '<p>' . str_repeat('Long welcome text. ', 40) . '</p>'));
    $this->assertFalse(HtmlToLayoutBuilder::isContactBlock('Location', '<iframe src="https://maps.google.com"></iframe>'));
  }

  /**
   * Homepage board 7: social and newsletter links become Callout buttons.
   */
  public function testCalloutItems(): void {
    $social = HtmlToLayoutBuilder::calloutItems('Follow us', '<p><a href="https://twitter.com/yale"><img src="t.png" alt="Twitter"></a> <a href="https://www.instagram.com/yale">Instagram</a></p>');
    $this->assertSame([
      ['heading' => 'Follow us', 'text' => '', 'href' => 'https://twitter.com/yale', 'title' => 'Twitter'],
      ['heading' => 'Follow us', 'text' => '', 'href' => 'https://www.instagram.com/yale', 'title' => 'Instagram'],
    ], $social);
    $news = HtmlToLayoutBuilder::calloutItems('', '<h3>Newsletter</h3><p>News from the lab, twice a year.</p><p><a href="https://yale.us1.list-manage.com/subscribe?u=1">Sign up</a></p>');
    $this->assertSame([['heading' => 'Newsletter', 'text' => 'News from the lab, twice a year.', 'href' => 'https://yale.us1.list-manage.com/subscribe?u=1', 'title' => 'Sign up']], $news);
    // No D7 heading: a soft blocker, not an invented one.
    $this->assertSame([], HtmlToLayoutBuilder::calloutItems('', '<p><a href="https://facebook.com/x">Facebook</a></p>'));
    // Ordinary links, and signup forms, are not social blocks.
    $this->assertNull(HtmlToLayoutBuilder::calloutItems('Links', '<p><a href="/about">About</a></p>'));
    $this->assertNull(HtmlToLayoutBuilder::calloutItems('Newsletter', '<form action="https://list-manage.com"><input></form>'));
  }

  /**
   * Homepage board 4: back-to-back tiles group as cards; images are optional.
   */
  public function testHomepageTileCards(): void {
    $tile = static fn($alt, $href) => "<p><a href=\"$href\"><img src=\"/sites/default/files/$alt.jpg\" alt=\"$alt\"></a></p>";
    $out = HtmlToLayoutBuilder::cardGroups([[1, $tile('Research', '/research'), NULL], [2, $tile('Teaching', '/teaching'), NULL], [3, '<p>After</p>', NULL]], TRUE);
    $this->assertCount(2, $out);
    $cards = HtmlToLayoutBuilder::splitHtml($out[0][1])[0]['cards'];
    $this->assertSame('Research', $cards[0]['heading']);
    $this->assertSame(['src' => '/sites/default/files/Research.jpg', 'alt' => 'Research'], $cards[0]['img']);
    // Off the homepage nothing groups; a lone tile stays as it was.
    $this->assertCount(3, HtmlToLayoutBuilder::cardGroups([[1, $tile('A', '/a'), NULL], [2, $tile('B', '/b'), NULL], [3, '<p>x</p>', NULL]]));
    $this->assertCount(2, HtmlToLayoutBuilder::cardGroups([[1, $tile('A', '/a'), NULL], [3, '<p>x</p>', NULL]], TRUE));
    // An image with no alt and no words has no D7 heading: not a card.
    $doc = new \DOMDocument();
    @$doc->loadHTML('<div><a href="/x"><img src="x.jpg" alt=""></a></div>');
    $this->assertNull(HtmlToLayoutBuilder::cardPiece($doc->getElementsByTagName('div')->item(0)));
  }

  /**
   * Michael (2026-10-24): a signup run by a D7 module never becomes a Callout.
   */
  public function testNewsletterModuleSignup(): void {
    // Module pages (simplenews, mailchimp_signup) on the D7 site itself.
    $this->assertSame('/newsletter/subscriptions', HtmlToLayoutBuilder::moduleSignupPath('<p><a href="/newsletter/subscriptions">Subscribe</a></p>', 'lab.yale.edu'));
    $this->assertSame('/mailchimp/signup/news', HtmlToLayoutBuilder::moduleSignupPath('<a href="https://lab.yale.edu/mailchimp/signup/news">Sign up</a>', 'lab.yale.edu'));
    // An outside list is a plain link: fine.
    $this->assertSame('', HtmlToLayoutBuilder::moduleSignupPath('<a href="https://yale.us1.list-manage.com/subscribe?u=1">Sign up</a>', 'lab.yale.edu'));
    $this->assertNull(HtmlToLayoutBuilder::calloutItems('Newsletter', '<p><a href="/about/news-signup">Join</a></p>', 'lab.yale.edu'));
    $this->assertCount(1, HtmlToLayoutBuilder::calloutItems('Newsletter', '<p><a href="https://lists.yale.edu/x">Join</a></p>', 'lab.yale.edu'));
  }

  /**
   * Iedl: YouTube video thumbnails are videos, not social follow links.
   */
  public function testVideoLinksAreNotSocial(): void {
    $body = '<div><a href="https://www.youtube.com/embed/RNgShSSoghc?width=800"><img alt="YouTube video player" src="/t1.jpg"></a></div>'
      . '<div><a href="https://www.youtube.com/watch?v=mycENejxAOU"><img alt="YouTube video player" src="/t2.jpg"></a></div>';
    $this->assertNull(HtmlToLayoutBuilder::calloutItems('CitySCOPE uncut 2021', $body));
    $this->assertNull(HtmlToLayoutBuilder::calloutItems('Talks', '<a href="https://vimeo.com/123456">Talk</a>'));
    $this->assertCount(1, HtmlToLayoutBuilder::calloutItems('Watch', '<a href="https://www.youtube.com/@yalelab">Our channel</a>'));
  }

  /**
   * Day board (environment-review): D7 post fields become labeled lines.
   */
  public function testExtraFieldLines(): void {
    $this->assertSame('<p><strong>Image credit:</strong> NASA</p>', ExtraFields::line('Image credit', ['NASA']));
    // A hidden D7 label stays hidden: no label is invented.
    $this->assertSame('<p>By Jane Doe</p>', ExtraFields::line('', ['By Jane Doe']));
    $this->assertSame('<p><strong>Citation:</strong> A; B</p>', ExtraFields::line('Citation:', ['A', 'B']));
    // Day round 18 (reflections): no "By: By".
    $this->assertSame('<p>By Teresa Berger</p>', ExtraFields::line('By', ['By Teresa Berger']));
    $this->assertSame('Smith et al. <a href="https://doi.org/1">Original Paper</a> 2019', ExtraFields::inline('<p>Smith et al. <a href="https://doi.org/1">Original Paper</a></p><div>2019</div>'));
    $this->assertTrue(ExtraFields::isByline(['name' => 'field_authorslug', 'label' => 'Author']));
    $this->assertFalse(ExtraFields::isByline(['name' => 'field_image_credit', 'label' => 'Image credit']));
    // Day round 16 (environmentalfellows).
    $this->assertTrue(ExtraFields::isByline(['name' => 'field_contributing_fellow', 'label' => 'Contributing Fellow']));
    $this->assertFalse(ExtraFields::isByline(['name' => 'field_contributor_note', 'label' => 'Contributor Note']));
  }

  /**
   * Day round 16 (andovernewton): fieldblock news cards keep D7's full teaser.
   */
  public function testFieldblockLongCards(): void {
    $teaser = str_repeat('Andover Newton Seminary served as a sacred space. ', 9);
    $card = '<div><p><img src="/sites/default/files/a.jpg" alt="Chapel"></p><h3>Celebrating Covenant</h3><p>' . $teaser . '</p><p><a href="/node/1380">Celebrating Covenant</a></p></div>';
    $parts = HtmlToLayoutBuilder::splitHtml('<div data-spike-cards="long">' . $card . $card . '</div>');
    $this->assertSame('cards', $parts[0]['type']);
    $this->assertSame('Celebrating Covenant', $parts[0]['cards'][0]['heading']);
    $this->assertSame('/node/1380', $parts[0]['cards'][0]['href']);
    // Outside a fieldblock, a long text block is not a card.
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $card);
    $this->assertNull(HtmlToLayoutBuilder::cardPiece($doc->getElementsByTagName('div')->item(0)));
  }

  /**
   * Day round 16 (nursing, legacy.yalesites): accordion shortcodes.
   */
  public function testAccordionShortcodes(): void {
    // A bare [accordion] text node between divs (nursing's year in review).
    $parts = HtmlToLayoutBuilder::splitHtml("<div>Sincerely,</div>\r\n[accordion]\r\n<h2><strong>New Century</strong></h2>\r\n<div>Dean Emami arrives.</div>\r\n[/accordion]\r\n<div>After</div>");
    $types = array_column($parts, 'type');
    $this->assertContains('accordion', $types);
    $acc = $parts[array_search('accordion', $types, TRUE)];
    $this->assertSame('New Century', $acc['items'][0]['heading']);
    $this->assertStringNotContainsString('[accordion]', json_encode($parts));
    // No invented "More" item: blank space before the first heading is
    // dropped, real content stays above the accordion.
    $parts = HtmlToLayoutBuilder::splitHtml('<p>[accordion]</p><p>&nbsp;</p><h3>Q1</h3><p>A1</p><p>[/accordion]</p>');
    $this->assertSame(['Q1'], array_column($parts[0]['items'], 'heading'));
    $parts = HtmlToLayoutBuilder::splitHtml('<p>[accordion]</p><p>Intro line</p><h3>Q1</h3><p>A1</p><p>[/accordion]</p>');
    $this->assertSame('text', $parts[0]['type']);
    $this->assertStringContainsString('Intro line', $parts[0]['html']);
    $this->assertSame(['Q1'], array_column(end($parts)['items'], 'heading'));
  }

  /**
   * Day round 16: which D7 event link fields are the registration link.
   */
  public function testEventCtaFields(): void {
    $this->assertTrue(EventCta::isRegistration('field_link', 'Link'));
    $this->assertTrue(EventCta::isRegistration('field_registration_link_', 'Registration Link'));
    $this->assertTrue(EventCta::isRegistration('field_link_to_external_story', 'Register Here'));
    $this->assertFalse(EventCta::isRegistration('field_contact_name', 'Contact'));
    $this->assertFalse(EventCta::isRegistration('field_link_to_external_story', 'External Link'));
  }

  /**
   * Day round 18 (bell-lab): a D7 publications list block is a Resource View.
   */
  public function testPublicationsListIsResourceView(): void {
    $this->assertSame('resources', D7Context::listBlockFor('publications-block_2'));
    $this->assertTrue(D7Context::kindMatchesTypes('resources', ['publications']));
    $this->assertFalse(D7Context::kindMatchesTypes('resources', ['news']));
    $params = json_decode(HtmlToLayoutBuilder::resourceViewParams('', 5), TRUE);
    $this->assertSame(['limit', 5], [$params['display'], $params['limit']]);
    $this->assertSame('all', json_decode(HtmlToLayoutBuilder::resourceViewParams(), TRUE)['display']);
  }

  /**
   * Michael (showcase, rotc): a menu link D7 redirected off-site goes there.
   */
  public function testExternalRedirectTarget(): void {
    $this->assertTrue(ExternalRedirect::isExternal('http://afrotc.yalecollege.yale.edu'));
    $this->assertTrue(ExternalRedirect::isExternal('https://nrotc.yalecollege.yale.edu/'));
    // A D7 redirect to its own path stays an internal link.
    $this->assertFalse(ExternalRedirect::isExternal('user/2'));
    $this->assertFalse(ExternalRedirect::isExternal('node/15'));
  }

  /**
   * Hub feedback (2026-12-03, archaeology): promo rows become cards.
   */
  public function testPromoRowsBecomeCards(): void {
    $row = fn($h, $t, $href, $label) => '<div class="views-row"><div class="views-field"><h2 class="field-content"><a href="/x">' . $h . '</a></h2></div><div class="field-content">' . $t . '</div><div class="field-content button"><a href="' . $href . '">' . $label . '</a></div></div>';
    $html = '<div id="block-views-threepromos-block"><div class="view-content">'
      . $row('Doctoral Program', 'A Ph.D. track.', '/doctoral', 'Apply to the Doctoral Program')
      . $row('Master&#039;s Program', 'The M.A. program.', '/ma', 'Apply to the Master&#039;s Program') . '</div></div>';
    $cards = D7Context::liveBlockCards($html, 'block-views-threepromos-block');
    $this->assertStringStartsWith('<div data-spike-cards="1">', $cards);
    $this->assertStringContainsString('<h3>Doctoral Program</h3><p>A Ph.D. track.</p><p><a href="/doctoral">Apply to the Doctoral Program</a></p>', $cards);
    $this->assertStringContainsString("<h3>Master's Program</h3>", $cards);
    // The card text leaves out the button's words, even when they contain
    // the heading's.
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div id="c">' . $cards . '</div>');
    $card = HtmlToLayoutBuilder::cardPiece($doc->getElementById('c')->firstChild->firstChild);
    $this->assertSame('Doctoral Program', $card['heading']);
    $this->assertSame('A Ph.D. track.', $card['text']);
    // One row, or a row with an image, is not a card grid.
    $this->assertSame('', D7Context::liveBlockCards('<div id="b"><div class="views-row"><h2>A</h2><a href="/a">Go</a></div></div>', 'b'));
    $this->assertSame('', D7Context::liveBlockCards('<div id="b"><div class="views-row"><h2>A</h2><img src="a.jpg"><a href="/a">Go</a></div><div class="views-row"><h2>B</h2><a href="/b">Go</a></div></div>', 'b'));
  }

  /**
   * Michael (chat 2026-12-03): image beside text, spotlight or 50/50.
   */
  public function testImageBesideText(): void {
    $this->assertSame('right', D7Context::imageSideForClass('feature-profile-right '));
    $this->assertSame('left', D7Context::imageSideForClass('feature-profile'));
    $this->assertNull(D7Context::imageSideForClass('sharing'));
    $this->assertNull(D7Context::imageSideForClass('feature-profiles'));
    $b = '\\Drupal\\ys_migrate_spike\\Plugin\\migrate\\process\\spike\\HtmlToLayoutBuilder';
    $load = function (string $html): \DOMElement {
      $doc = new \DOMDocument();
      @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
      return $doc->getElementsByTagName('div')->item(0);
    };
    // With a link: a Content Spotlight, the link paragraph out of the text.
    $spot = $b::sidePieces($load('<div data-spike-side="right"><p><img alt="Students" src="/f/a.jpg"></p><h2>Our Faculty</h2><p>The council is composed of faculty.</p><p><a href="/people">Learn more about our faculty</a></p></div>'), '/tmp');
    $this->assertSame('spotlight', $spot[0]['type']);
    $this->assertSame('right', $spot[0]['position']);
    $this->assertSame('Our Faculty', $spot[0]['heading']);
    $this->assertSame('/f/a.jpg', $spot[0]['src']);
    $this->assertSame([['href' => '/people', 'title' => 'Learn more about our faculty']], $spot[0]['links']);
    $this->assertStringContainsString('The council is composed of faculty.', $spot[0]['html']);
    $this->assertStringNotContainsString('Learn more', $spot[0]['html']);
    // No link: a 50/50 section, image on its D7 side.
    $cols = $b::sidePieces($load('<div data-spike-side="left"><p><img alt="Shelves" src="/f/b.jpg"></p><h2>Our Resources</h2><p>Museums and libraries.</p></div>'), '/tmp');
    $this->assertSame('columns', $cols[0]['type']);
    $this->assertSame('image', $cols[0]['cells'][0][0]['type']);
    $this->assertStringContainsString('Museums and libraries.', json_encode($cols[0]['cells'][1]));
    // Two images, or no text: not this pattern.
    $this->assertNull($b::sidePieces($load('<div data-spike-side="left"><img src="/a.jpg"><img src="/b.jpg"><p>x</p></div>'), '/tmp'));
    $this->assertNull($b::sidePieces($load('<div data-spike-side="left"><img src="/a.jpg"></div>'), '/tmp'));
  }

  /**
   * Section rules board (Michael, 2026-12-03, allowed): platform lists.
   */
  public function testAllowedFromRestrictions(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $r = [
      'allowlisted_blocks' => [
        'layout_onecol' => ['all_regions' => ['YaleSites Layouts' => ['ys_taxonomy_display_block']]],
        'ys_layout_two_column' => [
          'content' => ['Inline blocks' => ['inline_block:text', 'inline_block:post_card']],
          'sidebar' => ['Inline blocks' => ['inline_block:text', 'inline_block:image']],
        ],
        'ys_layout_two_column_50_50' => ['all_regions' => ['Inline blocks' => ['inline_block:text', 'inline_block:image']]],
      ],
      'restricted_categories' => ['ys_layout_banner' => ['all_regions' => ['Inline blocks']]],
    ];
    // One column doesn't restrict inline blocks.
    $this->assertNull($b::allowedFromRestrictions($r, 'layout_onecol', 'content'));
    $this->assertSame(['text', 'image'], $b::allowedFromRestrictions($r, 'ys_layout_two_column', 'sidebar'));
    $this->assertSame(['text', 'image'], $b::allowedFromRestrictions($r, 'ys_layout_two_column_50_50', 'content_primary'));
    $this->assertSame([], $b::allowedFromRestrictions($r, 'ys_layout_banner', 'content'));
    $this->assertNull($b::allowedFromRestrictions($r, 'unknown_layout', 'content'));
  }

  /**
   * Section rules board (Michael, 2026-12-03, allowed and sidebars).
   */
  public function testEnforceAllowed(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $allowed = fn($layout, $region) => match ([$layout, $region]) {
      ['ys_layout_two_column', 'content'] => ['text', 'image', 'post_card'],
      ['ys_layout_two_column', 'sidebar'] => ['text', 'image'],
      ['ys_layout_two_column_50_50', 'content_primary'], ['ys_layout_two_column_50_50', 'content_secondary'] => ['text', 'image'],
      default => NULL,
    };
    $notes = [];
    $out = $b::enforceAllowed([
      ['layout' => 'ys_layout_two_column', 'regions' => ['content' => ['text', 'view'], 'sidebar' => ['image', 'callout', 'post_card']], 'settings' => ['divider' => TRUE]],
      ['layout' => 'ys_layout_two_column_50_50', 'regions' => ['content_primary' => ['text'], 'content_secondary' => ['custom_cards']], 'settings' => ['theme' => 'two']],
      ['layout' => 'layout_onecol', 'regions' => ['content' => ['view']]],
    ], $allowed, fn($x) => $x, function ($m) use (&$notes) {
      $notes[] = $m;
    });
    // The sidebar's post card joins the main column; its callout can't stay
    // there either, so it goes below with the View.
    $this->assertSame(['text', 'post_card'], $out[0]['regions']['content']);
    $this->assertSame(['image'], $out[0]['regions']['sidebar']);
    $this->assertSame(['divider' => TRUE], $out[0]['settings']);
    $this->assertSame(['layout' => 'layout_onecol', 'regions' => ['content' => ['view', 'callout']]], $out[1]);
    $this->assertSame(['text'], $out[2]['regions']['content_primary']);
    $this->assertSame([], $out[2]['regions']['content_secondary']);
    // The moved block keeps its section's color.
    $this->assertSame(['layout' => 'layout_onecol', 'regions' => ['content' => ['custom_cards']], 'settings' => ['theme' => 'two']], $out[3]);
    $this->assertSame(['view'], $out[4]['regions']['content']);
    $this->assertCount(5, $out);
    $this->assertCount(5, $notes);
  }

  /**
   * Section rules board (Michael, 2026-12-03, lists, sidebars, colors).
   */
  public function testSectionRuleHelpers(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $this->assertSame('post_card', $b::columnListBundle('post_list', 'card'));
    $this->assertSame('event_condensed', $b::columnListBundle('event_list', 'condensed'));
    $this->assertSame('profile_card', $b::columnListBundle('profiles', 'card'));
    $this->assertNull($b::columnListBundle('resources', 'card'));
    $this->assertNull($b::columnListBundle('post_list', ''));
    $this->assertSame('left', D7Context::sidebarSide('sidebar_first', ['sidebar_first' => 'left']));
    $this->assertSame('right', D7Context::sidebarSide('sidebar_second', ['sidebar_first' => 'left']));
    $this->assertSame('rgb(0, 53, 107)', D7Context::bandColor('block-block-7', ['block-block-7' => 'rgb(0, 53, 107)']));
    $this->assertNull(D7Context::bandColor('block-block-8', ['block-block-7' => 'rgb(0, 53, 107)']));
    // Nearest Section Theme option; white is no color.
    $opts = ['one' => '#00356b', 'two' => '#f9f9f9', 'three' => '#bd5319', 'four' => '#286dc0'];
    $this->assertSame('one', $b::nearestSectionTheme('rgb(10, 50, 110)', $opts));
    $this->assertSame('three', $b::nearestSectionTheme('#c0571d', $opts));
    $this->assertNull($b::nearestSectionTheme('rgb(255, 255, 255)', $opts));
    $this->assertNull($b::nearestSectionTheme('rgb(250, 250, 250)', $opts));
    // Two colored sections at most, never two in a row in the same color.
    $this->assertSame(['one', NULL, 'two', NULL, NULL], $b::limitSectionColors(['one', 'one', 'two', 'three', NULL]));
    $this->assertSame([NULL, 'one', NULL, 'one'], $b::limitSectionColors([NULL, 'one', NULL, 'one']));
  }

  /**
   * Section rules board (Michael, 2026-12-03, side-by-side): repeating boxes.
   */
  public function testRepeatingCards(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $doc = new \DOMDocument();
    $box = fn($h) => '<div><h3>' . $h . '</h3><p>A short line.</p><a href="/' . strtolower($h) . '">More</a></div>';
    @$doc->loadHTML('<?xml encoding="utf-8"?><body><div id="row">' . $box('Alpha') . $box('Beta') . $box('Gamma') . '</div><div id="two">' . $box('Alpha') . $box('Beta') . '</div><div id="mixed">' . $box('Alpha') . $box('Beta') . '<div><p>Just text, no heading or link.</p></div></div></body>');
    $kids = fn($id) => array_values(array_filter(iterator_to_array($doc->getElementById($id)->childNodes), fn($n) => $n instanceof \DOMElement));
    $cards = $b::repeatingCards($kids('row'));
    $this->assertSame('cards', $cards['type']);
    $this->assertSame(['Alpha', 'Beta', 'Gamma'], array_column($cards['cards'], 'heading'));
    // Two boxes, or one box unlike the rest: stays columns.
    $this->assertNull($b::repeatingCards($kids('two')));
    $this->assertNull($b::repeatingCards($kids('mixed')));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, list-blocks): per-type list blocks.
   */
  public function testListBlockType(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $p = fn($type, $mode) => json_decode($b::viewParams($type, '', $mode), TRUE);
    $this->assertSame('post_list_item', $b::listBlockType($p('post_list', '')));
    $this->assertSame('post_card', $b::listBlockType($p('post_list', 'card')));
    $this->assertSame('event_list_item', $b::listBlockType($p('event_list', '')));
    $this->assertSame('profile_card', $b::listBlockType($p('profiles', '')));
    $this->assertSame('page_card', $b::listBlockType($p('pages', 'card')));
    $this->assertSame('event_condensed', $b::listBlockType($p('event_list', ''), FALSE, 'condensed'));
    $r = json_decode($b::resourceViewParams(), TRUE);
    $this->assertSame('resource_condensed', $b::listBlockType($r, TRUE));
    $this->assertSame('resource_portrait_grid', $b::listBlockType(['view_mode' => 'portrait_grid'] + $r, TRUE));
    // Several types, or a display the per-type blocks don't have: no match.
    $this->assertNull($b::listBlockType(['view_mode' => 'card', 'filters' => ['types' => ['post', 'event']]]));
    $this->assertNull($b::listBlockType(['view_mode' => 'calendar', 'filters' => ['types' => ['event']]]));
    $this->assertNull($b::listBlockType(['view_mode' => 'portrait_grid', 'filters' => ['types' => ['post']]]));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, heading-order).
   */
  public function testHeadingOrder(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    // Gaps close, nesting is kept.
    $stack = [];
    [$html, $n] = $b::fixHeadings('<h2>A</h2><h4>B</h4><h5>C</h5><h4>D</h4><h2>E</h2>', $stack);
    $this->assertSame('<h2>A</h2><h3>B</h3><h4>C</h4><h3>D</h3><h2>E</h2>', $html);
    $this->assertSame(3, $n);
    // The page title is the H1: body headings start at H2.
    $stack = [];
    $this->assertSame('<h2 class="x">Top</h2><h3>Sub</h3>', $b::fixHeadings('<h1 class="x">Top</h1><h3>Sub</h3>', $stack)[0]);
    // The page's earlier blocks count.
    $stack = [];
    $b::fixHeadings('<h2>A</h2>', $stack);
    $this->assertSame('<h3>Later</h3>', $b::fixHeadings('<h4>Later</h4>', $stack)[0]);
    // A date or time is never a heading.
    $stack = [];
    $this->assertSame('<h2>Talk</h2><p><strong>7:00 PM - 9:00 PM</strong></p>', $b::fixHeadings('<h2>Talk</h2><h3>7:00 PM - 9:00 PM</h3>', $stack)[0]);
    foreach (['7:00 PM - 9:00 PM', 'March 3, 2026', 'Monday, March 3', '10am-12pm'] as $t) {
      $this->assertTrue($b::isDateTimeText($t), $t);
    }
    foreach (['Room 101', '2026 Fellows', 'Spring 2027', 'Overview'] as $t) {
      $this->assertFalse($b::isDateTimeText($t), $t);
    }
  }

  /**
   * Rule gaps (Michael, 2026-12-03, table-headers).
   */
  public function testTableHeaders(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    // A bold first row.
    [$html, $n] = $b::tableHeaders('<table><tbody><tr><td><strong>Name</strong></td><td><b>Role</b></td></tr><tr><td>Ann</td><td>Chair</td></tr></tbody></table>');
    $this->assertSame(1, $n);
    $this->assertStringContainsString('<thead><tr><th scope="col"><strong>Name</strong></th><th scope="col"><b>Role</b></th></tr></thead>', $html);
    $this->assertStringNotContainsString('<td><strong>Name', $html);
    // Short labels over data rows.
    [$html, $n] = $b::tableHeaders('<table><tr><td>Course</td><td>Credits</td></tr><tr><td>ARCH 101 Intro</td><td>1.0</td></tr></table>');
    $this->assertSame(1, $n);
    $this->assertStringContainsString('<th scope="col">Course</th>', $html);
    // A first row that reads as data, a single row, or a table with headers.
    foreach ([
      '<table><tr><td>ARCH 101</td><td>1.0</td></tr><tr><td>ARCH 102</td><td>0.5</td></tr></table>',
      '<table><tr><td>Only</td><td>Row</td></tr></table>',
      '<table><tr><th>Has</th><th>Head</th></tr><tr><td>a</td><td>1</td></tr></table>',
    ] as $table) {
      $this->assertSame([$table, 0], $b::tableHeaders($table));
    }
  }

  /**
   * Rule gaps (Michael, 2026-12-03, event-format).
   */
  public function testEventFormat(): void {
    $e = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\EventFormat';
    $this->assertSame(['formats' => ['online'], 'url' => NULL], $e::eventFormat('Zoom', ''));
    $this->assertSame(['formats' => ['online'], 'url' => 'https://yale.zoom.us/j/123'], $e::eventFormat('', '<p>Join at <a href="https://yale.zoom.us/j/123">link</a>.</p>'));
    $this->assertSame(['formats' => ['inperson', 'online'], 'url' => 'https://yale.zoom.us/j/9'], $e::eventFormat('Kline Tower, Room 107', '<p>Or join https://yale.zoom.us/j/9 online.</p>'));
    $this->assertSame(['formats' => ['inperson'], 'url' => NULL], $e::eventFormat('Sterling Library', '<p>A talk.</p>'));
    $this->assertSame(['formats' => ['online'], 'url' => NULL], $e::eventFormat('Microsoft Teams', ''));
    $this->assertSame(['formats' => ['inperson'], 'url' => NULL], $e::eventFormat('', ''));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, linked-documents-only).
   */
  public function testLinkedDocumentsOnly(): void {
    $d = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\DocumentUsed';
    $html = '<p><a href="/sites/default/files/docs/Annual%20Report.pdf">Report</a> <a href="https://archaeology.yale.edu/sites/default/files/syllabus.docx?x=1">S</a> <img src="public://img/a.jpg"></p>';
    $this->assertSame(['public://docs/Annual Report.pdf', 'public://syllabus.docx', 'public://img/a.jpg'], $d::linkedUris($html, 'sites/default/files'));
    $this->assertSame(['public://x.pdf'], $d::linkedUris('<a href="/sites/arch/files/x.pdf">x</a>', 'sites/arch/files'));
    $used = ['fids' => ['7'], 'uris' => ['public://docs/Annual Report.pdf']];
    // Linked by text, used by a field, an image, and an unused PDF.
    $this->assertTrue($d::keep('1', 'public://docs/Annual%20Report.pdf', 'application/pdf', $used));
    $this->assertTrue($d::keep('7', 'public://other.pdf', 'application/pdf', $used));
    $this->assertTrue($d::keep('9', 'public://photo.jpg', 'image/jpeg', $used));
    $this->assertFalse($d::keep('9', 'public://old.pdf', 'application/pdf', $used));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, vague-links): counted, never reworded.
   */
  public function testVagueLinks(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $html = '<p><a href="/a">Click here</a>, <a href="/b">here</a>, <a href="/c">Read more &raquo;</a>, <a href="/d">Learn more.</a>, '
      . '<a href="/e">Apply to the program</a>, <a href="https://x.yale.edu">https://x.yale.edu</a>, <a href="/f"><strong>Details</strong></a></p>';
    $this->assertSame(5, $b::vagueLinkCount($html));
    $this->assertSame(0, $b::vagueLinkCount('<p>No links here.</p>'));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, gif-still): first frame as a PNG.
   */
  public function testGifStill(): void {
    $g = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\GifStill';
    if (!function_exists('imagecreatefromgif')) {
      $this->markTestSkipped('GD without GIF support');
    }
    $dir = sys_get_temp_dir() . '/gifstill-' . getmypid();
    @mkdir($dir);
    $im = imagecreatetruecolor(4, 3);
    imagegif($im, "$dir/a.gif");
    imagedestroy($im);
    $this->assertTrue($g::toPng("$dir/a.gif", "$dir/a.png"));
    $this->assertSame('image/png', mime_content_type("$dir/a.png"));
    $this->assertSame([4, 3], array_slice(getimagesize("$dir/a.png"), 0, 2));
    $this->assertFalse($g::toPng("$dir/missing.gif", "$dir/b.png"));
    @unlink("$dir/a.gif");
    @unlink("$dir/a.png");
    @rmdir($dir);
  }

  /**
   * Rule gaps (Michael, 2026-12-03, office-hours).
   */
  public function testOfficeHours(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $week = fn($days, $s, $e) => array_map(fn($d) => ['day' => $d, 'starthours' => $s, 'endhours' => $e], $days);
    $this->assertSame($week([1, 2, 3, 4, 5], 900, 1700), $b::parseOfficeHours('Mon-Fri 9:00 am - 5:00 pm'));
    $this->assertSame($week([1, 2, 3, 4], 900, 1600), $b::parseOfficeHours('Monday through Thursday, 9 to 4'));
    $this->assertSame(array_merge($week([1, 2, 3, 4, 5], 900, 1700), $week([6], 1000, 1400)), $b::parseOfficeHours("Office hours: Mon\u{2013}Fri, 9am\u{2013}5pm\nSat 10am\u{2013}2pm"));
    $this->assertSame($week([1, 2, 3, 4, 5], 830, 1630), $b::parseOfficeHours('Weekdays 8:30 a.m. to 4:30 p.m.'));
    // Ambiguous: stays text.
    foreach (['Most weekdays 9-5', 'By appointment', 'Mon-Fri 9-5, closed holidays', 'Fri-Mon 9-5'] as $text) {
      $this->assertNull($b::parseOfficeHours($text), $text);
    }
    $this->assertSame(['text', 'office_hours', 'text'], array_column($b::splitHtml('<h2>Contact</h2><p>Hours: Mon-Fri 9am-5pm</p><p>Call us.</p>', '/tmp'), 'type'));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, list-search).
   */
  public function testListSearchOptions(): void {
    $b = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder';
    $out = $b::listSearchOptions([
      'filters' => [
        'type' => ['field' => 'type', 'exposed' => FALSE],
        'combine' => ['field' => 'combine', 'exposed' => TRUE, 'expose' => ['label' => 'Search']],
        'field_topic_tid' => ['field' => 'field_topic_tid', 'exposed' => TRUE, 'expose' => ['label' => 'Topic']],
        'field_date_value' => ['field' => 'field_date_value', 'exposed' => TRUE, 'expose' => ['label' => 'Date']],
      ],
      'sorts' => ['created' => ['exposed' => TRUE]],
    ]);
    $this->assertSame(['show_search_filter' => 'show_search_filter', 'show_category_filter' => 'show_category_filter'], $out['options']);
    $this->assertSame('Topic', $out['category_label']);
    $this->assertSame(['Date', 'sort order'], $out['unmatched']);
    $this->assertSame(['options' => [], 'unmatched' => [], 'category_label' => NULL], $b::listSearchOptions([]));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, terms): Tags or Category.
   */
  public function testTermTarget(): void {
    $e = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields';
    $this->assertSame('category', $e::termTarget(1, 40, 'options_select'));
    $this->assertSame('category', $e::termTarget(-1, 8, 'options_buttons'));
    $this->assertSame('tags', $e::termTarget(-1, 40, 'options_select'));
    $this->assertSame('tags', $e::termTarget(1, 5, 'taxonomy_autocomplete'));
    $this->assertSame('tags', $e::termTarget(1, 0, 'options_select'));
  }

  /**
   * Rule gaps (Michael, 2026-12-03, meta-teaser).
   */
  public function testMetaTeaser(): void {
    $t = '\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TeaserText';
    $long = 'The Council on Archaeological Studies brings together faculty and students from across Yale who study the human past through fieldwork, museum collections and laboratory science around the world.';
    // Within the limit: as written.
    $this->assertSame(['text' => 'A short description.', 'shortened' => FALSE, 'from_cache' => FALSE], $t::metaCandidate('<p>A short&nbsp;description.</p>', 5, []));
    // Over it: the runner's cached text for this node and text.
    $cache = ["12:" . sha1($long) => 'Yale faculty and students who study the human past.'];
    $this->assertSame(['text' => 'Yale faculty and students who study the human past.', 'shortened' => TRUE, 'from_cache' => TRUE], $t::metaCandidate($long, 12, $cache));
    // No cache entry (another node): a word-boundary cut, no ellipsis.
    $cut = $t::metaCandidate($long, 13, $cache);
    $this->assertFalse($cut['from_cache']);
    $this->assertLessThanOrEqual(150, mb_strlen($cut['text']));
    $this->assertStringStartsWith($cut['text'], $long);
    $this->assertStringEndsNotWith('…', $cut['text']);
    // D7 metatag data: hand-written values only, not token defaults.
    $blob = serialize(['title' => ['value' => 'Archaeology at Yale'], 'description' => ['value' => '[node:summary]']]);
    $this->assertSame(['title' => 'Archaeology at Yale'], D7Context::metatagValues($blob));
  }

}
