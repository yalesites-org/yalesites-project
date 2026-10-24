<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Location;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\FieldShown;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\LinkUri;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ListLabel;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\MenuParentVisible;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PersonName;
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

}
