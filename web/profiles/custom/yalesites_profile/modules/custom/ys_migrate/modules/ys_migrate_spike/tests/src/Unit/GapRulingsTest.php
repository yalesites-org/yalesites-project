<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from Michael's gap board (2026-10-30).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class GapRulingsTest extends UnitTestCase {

  /**
   * Jetzlab's homepage news block: blank block title, view titled "Lab News".
   *
   * @covers ::listHeading
   */
  public function testHomepageListKeepsTheD7Heading(): void {
    $this->assertSame('Lab News', HtmlToLayoutBuilder::listHeading('', 'Lab News'));
    // The block's own title wins over the view's.
    $this->assertSame('Upcoming Seminars', HtmlToLayoutBuilder::listHeading('Upcoming Seminars', 'Calendar'));
    // Hidden on D7 stays hidden; no title anywhere means no heading.
    $this->assertSame('<none>', HtmlToLayoutBuilder::listHeading('<none>', 'Lab News'));
    $this->assertSame('', HtmlToLayoutBuilder::listHeading('', ''));
  }

  /**
   * A views display overrides the default title, or inherits it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::displayTitle
   */
  public function testViewDisplayTitle(): void {
    $this->assertSame('Lab News', D7Context::displayTitle(['title' => 'Lab News'], []));
    $this->assertSame('News & Notes', D7Context::displayTitle(['title' => 'Lab News'], ['title' => 'News &amp; Notes']));
    $this->assertSame('', D7Context::displayTitle(['title' => 'Lab News'], ['title' => '']));
    $this->assertSame('', D7Context::displayTitle([], []));
  }

  /**
   * Fore's Mailchimp embed, ypps' Constant Contact form, archaeology's Mailman.
   *
   * @covers ::newsletterService
   * @covers ::splitHtml
   */
  public function testPastedSignupFormLeavesAPlaceholder(): void {
    $fore = '<h2>Monthly Email Newsletter Sign Up</h2><div id="mc_embed_signup"><form action="//yale.us15.list-manage.com/subscribe/post?u=5da4&amp;id=2c4a" method="post" id="mc-embedded-subscribe-form" name="mc-embedded-subscribe-form" class="validate"><label>Email Address</label><input type="email" name="EMAIL"><input type="submit" value="Subscribe"></form></div><p>Thanks for reading.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($fore);
    $types = array_column($parts, 'type');
    $this->assertContains('newsletter_form', $types);
    $form = $parts[array_search('newsletter_form', $types, TRUE)];
    $this->assertSame('Mailchimp', $form['service']);
    // The heading and the text after it still come over.
    $this->assertStringContainsString('Monthly Email Newsletter Sign Up', $parts[0]['html']);
    $this->assertStringContainsString('Thanks for reading.', end($parts)['html']);
    $this->assertStringContainsString('posts to yale.us15.list-manage.com', HtmlToLayoutBuilder::newsletterReport('Mailchimp', $form['action']));

    $service = static function (string $html): ?string {
      $doc = new \DOMDocument();
      @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
      return HtmlToLayoutBuilder::newsletterService($doc->getElementsByTagName('form')->item(0));
    };
    $this->assertSame('Constant Contact', $service('<form action="/subscribe" method="post" id="constant-contact-signup-form"></form>'));
    $this->assertSame('Mailman', $service('<form action="http://mailman.yale.edu/mailman/subscribe/Brownbag-list" method="POST"></form>'));
    $this->assertSame('signup', $service('<form action="/Subscribe/Home/SubscribeChangeGroupForm" id="UnsubscribeEmail-form" method="post"></form>'));
    // Search forms and webforms aren't signup forms.
    $this->assertNull($service('<form class="search-form" action="/subscribe" id="search-block-form"></form>'));
    $this->assertNull($service('<form action="/send-us-your-feedback" id="webform-client-form-58" class="webform-client-form"></form>'));
  }

  /**
   * Homepage slides with their own text: Action Banner or Grand Hero.
   *
   * @covers ::slideBlock
   */
  public function testSlideWithTextPicksItsBanner(): void {
    // Carbon: a news headline, a sentence and a link D7 drew as "Read more".
    $carbon = HtmlToLayoutBuilder::slideBlock(['title' => 'Presidential Carbon Charge Task Force to consider carbon pricing for Yale', 'caption' => 'On August 27, 2014, President Salovey created a university task force to evaluate carbon pricing as a potential sustainability strategy.', 'link' => 'reports/announcements/formation-task-force', 'link_text' => '']);
    $this->assertSame('grand_hero', $carbon['type']);
    $this->assertSame('Read more', $carbon['link_text']);
    $this->assertStringStartsWith('Presidential', $carbon['heading']);
    // Global Justice: placeholder title, a linked caption, a bare domain.
    $gj = HtmlToLayoutBuilder::slideBlock(['title' => 'Image 1', 'caption' => 'FemPov: In search of a just and gender-sensitive measure of poverty.', 'link' => 'www.academicsstand.org', 'link_text' => NULL]);
    $this->assertSame('grand_hero', $gj['type']);
    $this->assertSame('FemPov: In search of a just and gender-sensitive measure of poverty.', $gj['heading']);
    $this->assertSame('', $gj['text']);
    $this->assertSame('http://www.academicsstand.org', $gj['link']);
    // Egyptology: a mission statement, no link.
    $eg = HtmlToLayoutBuilder::slideBlock(['title' => 'Feature Image', 'caption' => 'Dedicated to the study and exploration of the civilizations, languages, and history of the Nile Valley and its desert hinterlands from prehistory to late antiquity.', 'link' => NULL]);
    $this->assertSame('grand_hero', $eg['type']);
    $this->assertSame('', $eg['link']);
    // A short heading with an action link: the call to action leads.
    $apply = HtmlToLayoutBuilder::slideBlock(['title' => 'Summer Fellowships', 'caption' => 'Applications for 2027 are open until March 1.', 'link' => '/fellowships/apply', 'link_text' => 'Apply now']);
    $this->assertSame('cta_banner', $apply['type']);
    $this->assertSame('Apply now', $apply['link_text']);
    // The same link under a long statement: the image leads.
    $long = HtmlToLayoutBuilder::slideBlock(['title' => 'Summer Fellowships', 'caption' => str_repeat('We fund student research across the sciences and humanities. ', 4), 'link' => '/apply', 'link_text' => 'Learn more']);
    $this->assertSame('grand_hero', $long['type']);
    // No text fields, or a wide text strip: still an Image Banner.
    $this->assertSame('image_banner', HtmlToLayoutBuilder::slideBlock(['title' => 'Slide 3', 'caption' => '', 'link' => ''])['type']);
    $this->assertSame('image_banner', HtmlToLayoutBuilder::slideBlock(['title' => 'Welcome', 'caption' => 'Short words', 'link' => '/x', 'link_text' => 'Join us'], 2000, 300)['type']);
    // No heading and a paragraph too long for one: the caption stays.
    $this->assertSame('image_banner', HtmlToLayoutBuilder::slideBlock(['title' => 'Image 2', 'caption' => str_repeat('A long paragraph of slide text. ', 10), 'link' => ''])['type']);
  }

  /**
   * Quick Tabs: text tabs make a Tabs block, any list or embed stacks.
   *
   * @covers ::quicktabsPlan
   * @covers ::splitHtml
   */
  public function testQuickTabsSplitByContent(): void {
    // familyweekend: Friday, Saturday, Sunday are three event list displays.
    $days = array_map(static fn($d, $i) => ['label' => $d, 'source' => 'view', 'view' => 'event_schedule-block' . ($i ? "_$i" : ''), 'detail' => 'view'], ['Friday', 'Saturday', 'Sunday'], [0, 1, 2]);
    $this->assertSame(['route' => 'lists', 'embeds' => FALSE], HtmlToLayoutBuilder::quicktabsPlan($days));
    // faculty: notes in one tab, a Power BI dashboard in the others.
    $faculty = [
      ['label' => 'All Faculty', 'source' => 'html', 'html' => '<iframe src="https://app.powerbi.com/view?r=x"></iframe>'],
      ['label' => 'Notes and Definitions', 'source' => 'html', 'html' => '<p>Ladder faculty are...</p>'],
    ];
    $this->assertSame(['route' => 'lists', 'embeds' => TRUE], HtmlToLayoutBuilder::quicktabsPlan($faculty));
    // Text in every tab: a Tabs block.
    $text = [
      ['label' => 'Overview', 'source' => 'html', 'html' => '<p>What we do.</p>'],
      ['label' => 'History', 'source' => 'html', 'html' => '<h3>Founding</h3><p>Since 1990.</p>'],
    ];
    $this->assertSame(['route' => 'tabs', 'embeds' => FALSE], HtmlToLayoutBuilder::quicktabsPlan($text));

    $parts = HtmlToLayoutBuilder::splitHtml('<p>Intro.</p><div data-spike-tabs="1"><div data-spike-tab="Overview"><p>What we do.</p></div><div data-spike-tab="History &amp; people"><h3>Founding</h3><p>Since 1990.</p></div></div>');
    $tabs = array_values(array_filter($parts, static fn($p) => $p['type'] === 'tabs'));
    $this->assertCount(1, $tabs);
    $this->assertSame(['Overview', 'History & people'], array_column($tabs[0]['items'], 'heading'));
    $this->assertStringContainsString('Since 1990.', $tabs[0]['items'][1]['html']);
    $this->assertStringContainsString('Intro.', $parts[0]['html']);
  }

  /**
   * Michael (chat 2026-10-31, familyweekend): "Yes, split them." Day tabs
   * that are the same YaleSites list still stack, one per tab, each under
   * its own tab label.
   *
   * @covers ::quicktabsStack
   */
  public function testSameListTabsStackUnderTheirOwnLabels(): void {
    $tabs = [
      ['label' => 'Friday', 'source' => 'view'],
      ['label' => 'Saturday', 'source' => 'view'],
      ['label' => 'Sunday', 'source' => 'view'],
      ['label' => 'Notes', 'source' => 'html', 'html' => '<p>Times are ET.</p>'],
    ];
    $marker = '<p>[[spike:event_list:@all|{{tab-heading}}]]</p>';
    $html = HtmlToLayoutBuilder::quicktabsStack($tabs, [0 => $marker, 1 => $marker, 2 => $marker]);
    $this->assertSame('<p>[[spike:event_list:@all|Friday]]</p><p>[[spike:event_list:@all|Saturday]]</p><p>[[spike:event_list:@all|Sunday]]</p><h2>Notes</h2><p>Times are ET.</p>', $html);
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $lists = array_values(array_filter($parts, static fn($p) => $p['type'] === 'list'));
    $this->assertSame(['Friday', 'Saturday', 'Sunday'], array_column($lists, 'heading'));
    // A tab with no list to match is skipped; a "|" in a label can't break the marker.
    $this->assertSame('<p>[[spike:event_list:@all|A B]]</p>', HtmlToLayoutBuilder::quicktabsStack([['label' => 'A|B', 'source' => 'view'], ['label' => 'Gone', 'source' => 'view']], [0 => $marker]));
  }

  /**
   * Michael (chat 2026-10-31): "Keep split, flag it." Tabs whose lists are
   * the same are named for the owner, who sets each list's dates by hand.
   *
   * @covers ::sameListTabs
   * @covers ::sameListReport
   */
  public function testSameListTabsAreFlagged(): void {
    $tabs = [
      ['label' => 'Friday', 'source' => 'view'],
      ['label' => 'Saturday', 'source' => 'view'],
      ['label' => 'Sunday', 'source' => 'view'],
      ['label' => 'Faculty', 'source' => 'view'],
    ];
    $event = '<p>[[spike:event_list:@all|{{tab-heading}}]]</p>';
    $groups = HtmlToLayoutBuilder::sameListTabs($tabs, [0 => $event, 1 => $event, 2 => $event, 3 => '<p>[[spike:profiles:1:card|{{tab-heading}}]]</p>']);
    $this->assertSame([['kind' => 'event_list', 'labels' => ['Friday', 'Saturday', 'Sunday']]], $groups);
    $this->assertSame('Quick Tabs lists show the same events (quicktabs-same-list): "Friday", "Saturday", "Sunday". D7 showed different items in each tab; set each list\'s dates or filters by hand',
      HtmlToLayoutBuilder::sameListReport($groups[0]['kind'], $groups[0]['labels']));
    // cie: Faculty, Students and Staff filter on different terms, so no flag.
    $this->assertSame([], HtmlToLayoutBuilder::sameListTabs($tabs, [0 => '<p>[[spike:profiles:1:card|{{tab-heading}}]]</p>', 1 => '<p>[[spike:profiles:3:list_item|{{tab-heading}}]]</p>']));
  }

}
