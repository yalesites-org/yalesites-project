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
    // No end on D7: a one-hour end, logged (Michael, 2026-10-24 evening).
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
   * iedl: YouTube video thumbnails are videos, not social follow links.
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

}
