<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\Component\Serialization\Yaml;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\MigrateSkipRowException;
use Drupal\migrate\Plugin\migrate\process\Callback;
use Drupal\migrate\Plugin\migrate\process\Extract;
use Drupal\migrate\Plugin\migrate\process\Get;
use Drupal\migrate\Plugin\migrate\process\SkipOnEmpty;
use Drupal\migrate\Plugin\migrate\process\StaticMap;
use Drupal\migrate\Row;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from Michael's first hub feedback batch (2026-10-27).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class HubFeedbackTest extends UnitTestCase {

  /**
   * The text HTML of a one-part split, whitespace squeezed.
   */
  private static function text(string $html): string {
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    return preg_replace('/\s+/', ' ', implode('', array_map(static fn($p) => $p['html'] ?? '', $parts)));
  }

  /**
   * Privacy advisory council: numbered paragraphs pasted from Word.
   *
   * @covers ::splitHtml
   */
  public function testNumberedParagraphsBecomeANestedList(): void {
    $html = self::text('<p>Includes:</p><p><span>1)<span>&nbsp; </span></span><span>Approval of policies,</span></p>'
      . '<p><span>2)<span>&nbsp;</span></span><span>Advising on:</span></p><p><span>(a)<span>&nbsp;</span></span><span>procedures,</span></p>'
      . '<p><span>(b)<span>&nbsp;</span></span><span>strategies,</span></p><p><span>3)<span>&nbsp;</span></span><span>Responses.</span></p>');
    $this->assertStringContainsString('<ol><li>', $html);
    $this->assertStringContainsString('Advising on:</span><ol', $html);
    $this->assertStringNotContainsString('1)', $html);
    $this->assertStringNotContainsString('(a)', $html);
  }

  /**
   * One numbered paragraph alone stays a paragraph.
   *
   * @covers ::splitHtml
   */
  public function testOneNumberedParagraphStaysText(): void {
    $this->assertStringNotContainsString('<ol>', self::text('<p>1) Only one item here.</p><p>Body.</p>'));
  }

  /**
   * Child Lab study steps: (1) (2), a screenshot, then (3) (4) (5).
   *
   * Converting only the first run would mix a list with typed numbers.
   *
   * @covers ::splitHtml
   */
  public function testNumberingThatContinuesAfterABreakStaysTyped(): void {
    $html = self::text('<p>(1) Click here.</p><p>(2) You will see this:</p><p><strong>Picture</strong></p>'
      . '<p>(3) Enter the room.</p><p>(4) If not, install it.</p><p>(5) Email us.</p>');
    $this->assertStringNotContainsString('<ol>', $html);
    $this->assertStringContainsString('(1) Click', $html);
    $this->assertStringContainsString('(4) If not', $html);
    // A series that does not continue still becomes a list.
    $this->assertStringContainsString('<ol>', self::text('<p>(1) One.</p><p>(2) Two.</p><p>Done.</p><p>(1) Again.</p>'));
    // Nursing press page: author notes 1 to 3, then references 1 to 5. The
    // references restart at 1, so both are lists.
    $refs = self::text('<p>1. Dept A.</p><p>2. Dept B.</p><p>References</p><p>1. Ref one.</p><p>2. Ref two.</p>'
      . '<p>3. Ref three.</p><p>4. Ref four.</p>');
    $this->assertSame(2, substr_count($refs, '<ol>'));
    $this->assertStringNotContainsString('4. Ref', $refs);
    // A count-down list keeps the old handling.
    $this->assertStringContainsString('<ol>', self::text('<p>3. C.</p><p>2. B.</p><p>1. A.</p><p>Other</p><p>2. Thesis.</p>'));
  }

  /**
   * Andover Newton strategic plan: bold inside italics, led by a plain "I.".
   *
   * @covers ::splitHtml
   */
  public function testNumberedBoldItalicParagraphIsAHeading(): void {
    $html = self::text('<h4>Plan</h4><p><em><strong>I</strong>. <strong>ANS at YDS will further the objectives, which we share and wholeheartedly support. ANS at YDS will:</strong></em></p><ul><li>Raise support</li></ul>');
    $this->assertMatchesRegularExpression('#<h4>.*ANS at YDS will further#', $html);
  }

  /**
   * A paragraph with only some bold words stays a paragraph.
   *
   * @covers ::splitHtml
   */
  public function testPartlyBoldParagraphStaysText(): void {
    $this->assertStringContainsString('<p>Body with <strong>bold</strong> words.</p>', self::text('<p>Body with <strong>bold</strong> words.</p><p>More.</p>'));
  }

  /**
   * Environment Review former staff: a run of bold names isn't headings.
   *
   * @covers ::splitHtml
   */
  public function testRunOfBoldLinesStaysParagraphs(): void {
    $html = self::text('<h2>Class of 2025</h2><p><strong>Kaley Casenhiser, M.E.M</strong></p><p><b>Anjuri Kakkar, M.E.M.</b></p><p><strong>Enar Keferink</strong></p><h2>Class of 2024</h2>');
    $this->assertStringNotContainsString('<h3>', $html);
    $this->assertStringContainsString('Kaley Casenhiser', $html);
  }

  /**
   * Andover Newton job board: header cells typed with caps lock inverted.
   *
   * @covers ::splitHtml
   */
  public function testInvertedCapsTableHeadersAreTitleCased(): void {
    $html = self::text('<table><thead><tr><th>Job title</th><th>OrgANIZATION/cOMPANY nAME</th><th>dATE pOSTED</th></tr></thead>'
      . '<tbody><tr><td>a</td><td>b</td><td>c</td></tr><tr><td>a</td><td>b</td><td>c</td></tr></tbody></table>');
    $this->assertStringContainsString('Organization/Company Name', $html);
    $this->assertStringContainsString('Date Posted', $html);
    $this->assertStringContainsString('Job title', $html);
  }

  /**
   * Music contact: an old Google Maps iframe gets the embed form.
   *
   * @covers ::modernMapEmbed
   */
  public function testOldGoogleMapsIframeIsModernized(): void {
    $out = HtmlToLayoutBuilder::modernMapEmbed('<iframe src="https://maps.google.com/maps?q=469+college+street+new+haven&amp;z=14&amp;output=embed"></iframe>');
    $this->assertStringContainsString('src="https://www.google.com/maps/embed?pb=!1m2!2m1!1s469%20college%20street%20new%20haven"', $out);
  }

  /**
   * A Google Maps link that isn't an embed is left alone.
   *
   * @covers ::modernMapEmbed
   */
  public function testGoogleMapsWithoutEmbedOutputIsUnchanged(): void {
    $in = '<iframe src="https://maps.google.com/maps?q=yale"></iframe>';
    $this->assertSame($in, HtmlToLayoutBuilder::modernMapEmbed($in));
  }

  /**
   * Title IX coordinators: '&' between affiliation terms means all of them.
   *
   * @covers ::viewParams
   */
  public function testAndFilterUsesTheAllOperator(): void {
    $params = json_decode(HtmlToLayoutBuilder::viewParams('profiles', '3&6', 'list_item'), TRUE);
    $this->assertSame([3, 6], $params['filters']['terms_include']);
    $this->assertSame(',', $params['operator']);
    $this->assertSame('+', json_decode(HtmlToLayoutBuilder::viewParams('profiles', '3,6'), TRUE)['operator']);
  }

  /**
   * Banners take the size closest to D7's shown height (ruling 2026-12-15).
   *
   * @covers ::bannerSize
   */
  public function testBannerMatchesTheClosestHeight(): void {
    // A thin D7 strip (978x200, or 1956x400 scaled to 978x200) is Mini.
    $this->assertSame('mini', HtmlToLayoutBuilder::bannerSize(978, 200));
    $this->assertSame('mini', HtmlToLayoutBuilder::bannerSize(1956, 400));
    $this->assertSame('mini', HtmlToLayoutBuilder::bannerSize(2400, 600));
    // A typical header photo (978x300 up to about 978x620) is Short.
    // Banner-never-shorter (loop 2026-12-21): Post Lab's 978x325 and MBB's
    // 1440x444 (shown 978x301) were Mini under "closest" and looked squished.
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(978, 325));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(1440, 444));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(978, 300));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(978, 340));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(978, 535));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(2000, 1000));
    // Only a banner D7 showed about 625px tall or more is Tall.
    $this->assertSame('tall', HtmlToLayoutBuilder::bannerSize(978, 700));
    $this->assertSame('tall', HtmlToLayoutBuilder::bannerSize(1600, 1200));
    // Unknown size stays Short.
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(0, 0));
  }

  /**
   * A D7 sidebar box is one shared block when the sidebar can take it.
   *
   * Shared sidebar boxes (Michael, chat, 2026-12-15).
   *
   * @covers ::sidebarBoxShareable
   */
  public function testSidebarBoxIsSharedWhenTheSidebarTakesIt(): void {
    // A contact box (heading and text), or a box of links.
    $this->assertTrue(HtmlToLayoutBuilder::sidebarBoxShareable(['text'], 0));
    $this->assertTrue(HtmlToLayoutBuilder::sidebarBoxShareable(['link_grid'], 0));
    $this->assertTrue(HtmlToLayoutBuilder::sidebarBoxShareable(['text', 'image', 'button_link'], 0));
    // A condensed news list isn't a reusable type in the sidebar.
    $this->assertFalse(HtmlToLayoutBuilder::sidebarBoxShareable(['text', 'post_condensed'], 0));
    // A part moved under the main content stays per page.
    $this->assertFalse(HtmlToLayoutBuilder::sidebarBoxShareable(['text'], 1));
    // Nothing built.
    $this->assertFalse(HtmlToLayoutBuilder::sidebarBoxShareable([], 0));
  }

  /**
   * The owner-log line for a shared sidebar box names it, unless it has none.
   *
   * Wording (Michael, chat, 2026-12-22).
   *
   * @covers ::sharedSidebarBoxNote
   */
  public function testSharedSidebarBoxNoteWording(): void {
    $this->assertSame('Sidebar box "Contact Us" is one shared block: edit it once and it changes on every page that shows it.', HtmlToLayoutBuilder::sharedSidebarBoxNote(' Contact Us '));
    $this->assertSame('Sidebar box "2024" is one shared block: edit it once and it changes on every page that shows it.', HtmlToLayoutBuilder::sharedSidebarBoxNote('2024'));
    // Nursing's boxes titled "." (or blank) leave the name and quotes out.
    $nameless = 'Sidebar box is one shared block: edit it once and it changes on every page that shows it.';
    foreach (['', '.', '  .   ', '..', ' - '] as $label) {
      $this->assertSame($nameless, HtmlToLayoutBuilder::sharedSidebarBoxNote($label), var_export($label, TRUE));
    }
  }

  /**
   * Hub scan: links to D7 node numbers point at the migrated page.
   *
   * @covers ::remapNodeLinks
   */
  public function testNodeLinksPointAtTheMigratedPage(): void {
    $map = static fn(int $nid) => [1280 => '/people-impact/spirit-hill-award/rev-f-sue-fitzgerald-59', 1035 => '/node/600'][$nid] ?? NULL;
    $html = '<a href="/node/1280">Sue</a> <a href=\'/node/1035/\'>Commencement</a> <a href="/node/1035#program">Program</a>'
      . ' <a href="/node/1272">Gone</a> <a href="/node/1280/edit">Edit</a> <a href="https://divinity.yale.edu/node/1280">Other site</a>';
    $out = HtmlToLayoutBuilder::remapNodeLinks($html, $map);
    $this->assertStringContainsString('href="/people-impact/spirit-hill-award/rev-f-sue-fitzgerald-59"', $out);
    $this->assertStringContainsString("href='/node/600'", $out);
    $this->assertStringContainsString('href="/node/600#program"', $out);
    $this->assertStringContainsString('href="/node/1272"', $out);
    $this->assertStringContainsString('href="/node/1280/edit"', $out);
    $this->assertStringContainsString('href="https://divinity.yale.edu/node/1280"', $out);
  }

  /**
   * Hub feedback (2026-10-28): links to unmigrated D7 nodes don't stay /node/N.
   *
   * With a D7 alias the link goes there (an honest 404 until the type
   * migrates); with none the text stays and the link goes.
   *
   * @covers ::remapNodeLinks
   */
  public function testUnmigratedNodeLinksUseTheD7AliasOrLoseTheLink(): void {
    $map = static fn(int $nid) => [131 => '/opportunities/summer-internship', 99 => FALSE][$nid] ?? NULL;
    $html = '<p>See <a class="x" href="/node/131?ref=1" target="_blank">the <em>internship</em></a> and <a href="/node/99">old page</a>.</p>';
    $out = HtmlToLayoutBuilder::remapNodeLinks($html, $map);
    $this->assertSame('<p>See <a class="x" href="/opportunities/summer-internship?ref=1" target="_blank">the <em>internship</em></a> and old page.</p>', $out);
  }

  /**
   * Yale-Smithsonian homepage: the Slick Feature Carousel is a slideshow.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::slideshowFor
   */
  public function testFeatureCarouselIsAHomepageSlideshow(): void {
    $show = D7Context::slideshowFor('feature_carousel-block_3');
    $this->assertSame('feature_carousel', $show['type']);
    $this->assertSame(['field_carousel_image'], $show['image']);
  }

  /**
   * Hebrew /courses and History PhD overview: <sub><sup> used as small text.
   *
   * @covers ::splitHtml
   */
  public function testProseSubSupIsUnwrapped(): void {
    $html = self::text('<h2>Offerings</h2><p><sub><sup><em>Note: the following text was originally published on the <a href="https://jewishstudies.yale.edu/x">Jewish Studies page</a>.</em></sup></sub></p>'
      . '<p><sup><span>Jump to:</span> <a href="https://hshm.yale.edu/y">The graduate requirements</a></sup></p>'
      . '<p>E = mc<sup>2</sup>, H<sub>2</sub>O, the 1<sup>st</sup> year<sup>[1]</sup>.</p>');
    $this->assertStringContainsString('<p><em>Note: the following text was originally published on the <a href="https://jewishstudies.yale.edu/x">Jewish Studies page</a>.</em></p>', $html);
    $this->assertStringContainsString('<p><span>Jump to:</span> <a href="https://hshm.yale.edu/y">The graduate requirements</a></p>', $html);
    $this->assertStringContainsString('mc<sup>2</sup>, H<sub>2</sub>O, the 1<sup>st</sup> year<sup>[1]</sup>.', $html);
  }

  /**
   * EEB: a menu link to a D7 node that didn't migrate is a heading, not a link.
   *
   * "Undergraduate Program" (D7 node/20, an academics_page) became
   * entity:node/20, the migrated profile that got number 20.
   */
  public function testMenuLinkToUnmigratedNodeIsNoLink(): void {
    $yml = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_menu.yml'));
    $sources = $yml['process']['link/uri']['source'];
    $this->assertLessThan(array_search('@_other_uri', $sources), array_search('@_unmigrated_node', $sources));
    $this->assertGreaterThan(array_search('@_node_uri_checked', $sources), array_search('@_unmigrated_node', $sources));
    $run = function (string $link_path) use ($yml): ?string {
      $row = new Row(['link_path' => $link_path, 'constants' => $yml['source']['constants']], []);
      $row->setDestinationProperty('_parts', explode('/', $link_path));
      $plugins = ['static_map' => StaticMap::class, 'skip_on_empty' => SkipOnEmpty::class, 'get' => Get::class, 'extract' => Extract::class, 'callback' => Callback::class];
      $value = NULL;
      foreach ($yml['process']['_unmigrated_node'] as $step) {
        $plugin = new $plugins[$step['plugin']]($step, $step['plugin'], []);
        if (isset($step['source'])) {
          $value = $row->get($step['source']);
        }
        $value = $plugin->transform($value, $this->createMock(MigrateExecutableInterface::class), $row, '_unmigrated_node');
        if ($plugin->isPipelineStopped()) {
          return NULL;
        }
      }
      return $value;
    };
    $this->assertSame('route:<nolink>', $run('node/20'));
    $this->assertNull($run('node'));
    $this->assertNull($run('user/5'));
    $this->assertNull($run('courses/undergraduate'));
  }

  /**
   * YIBS contact-us: a redirect to a D7 node that never migrated is skipped.
   *
   * D7 node/70 did not migrate; locally node/70 is a person profile.
   */
  public function testRedirectToUnmigratedNodeIsSkipped(): void {
    $yml = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/config/optional/migrate_plus.migration.spike_redirects.yml'));
    $keys = array_keys($yml['process']);
    $this->assertGreaterThan(array_search('_new_nid', $keys), array_search('_node_unmapped', $keys));
    $this->assertLessThan(array_search('redirect_redirect/uri', $keys), array_search('_node_unmapped', $keys));
    $run = function (string $redirect, ?string $new_nid) use ($yml): string {
      $row = new Row(['redirect' => $redirect], []);
      $row->setDestinationProperty('_parts', explode('/', $redirect));
      $row->setDestinationProperty('_new_nid', $new_nid);
      $plugins = ['static_map' => StaticMap::class, 'skip_on_empty' => SkipOnEmpty::class, 'get' => Get::class, 'extract' => Extract::class, 'callback' => Callback::class];
      $value = NULL;
      foreach ($yml['process']['_node_unmapped'] as $step) {
        $plugin = new $plugins[$step['plugin']]($step, $step['plugin'], []);
        if (isset($step['source'])) {
          $value = $row->get($step['source']);
        }
        try {
          $value = $plugin->transform($value, $this->createMock(MigrateExecutableInterface::class), $row, '_node_unmapped');
        }
        catch (MigrateSkipRowException $e) {
          return 'skip: ' . $e->getMessage();
        }
        if ($plugin->isPipelineStopped()) {
          return 'keep';
        }
      }
      return 'keep: ' . $value;
    };
    $this->assertSame('skip: Redirect target has no migrated destination', $run('node/70', NULL));
    $this->assertSame('keep: 412', $run('node/70', '412'));
    $this->assertSame('keep', $run('node', NULL));
    $this->assertSame('keep', $run('contact', NULL));
    $this->assertSame('keep', $run('user/5', NULL));
  }

  /**
   * YIBS Hutchinson fellows: a mentor under three clusters is one profile.
   *
   * @covers ::mergePeople
   */
  public function testSamePersonTwiceIsOneEntry(): void {
    $out = HtmlToLayoutBuilder::mergePeople([
      ['name' => 'Liza Comita', 'title' => 'Professor of Tropical Forest Ecology', 'photo' => NULL, 'bio' => ''],
      ['name' => 'Vanessa Ezenwa', 'title' => 'Professor', 'photo' => 'a.jpg', 'bio' => '<p>Disease.</p>'],
      ['name' => 'Liza  Comita', 'title' => 'Other', 'photo' => 'comita.jpg', 'bio' => '<p>Forests.</p>'],
      ['name' => 'liza comita', 'title' => NULL, 'photo' => NULL, 'bio' => ''],
    ]);
    $this->assertSame(['Liza Comita', 'Vanessa Ezenwa'], array_column($out, 'name'));
    $this->assertSame('Professor of Tropical Forest Ecology', $out[0]['title']);
    $this->assertSame('comita.jpg', $out[0]['photo']);
    $this->assertSame('<p>Forests.</p>', $out[0]['bio']);
  }

  /**
   * YIBS leadership: an advisory board member with no bio links out.
   *
   * @covers ::personFields
   */
  public function testLinkedNameWithoutBioIsTheExternalSource(): void {
    $board = HtmlToLayoutBuilder::personFields(['name' => 'Ralph C. Schmidt', 'title' => 'CEO; The Candlewood Timber Group; New York, NY', 'email' => NULL, 'phone' => NULL, 'bio' => '', 'link' => 'http://www.iforest.com/schmidt.htm']);
    $this->assertSame(['uri' => 'http://www.iforest.com/schmidt.htm'], $board['field_external_source']);
    $this->assertSame('Ralph C.', $board['field_first_name']);
    $this->assertSame('Schmidt', $board['field_last_name']);
    $bio = HtmlToLayoutBuilder::personFields(['name' => 'Eric Sargis', 'title' => 'Director', 'bio' => '<p>I study primates.</p>', 'link' => 'https://meml.yale.edu/']);
    $this->assertNull($bio['field_external_source']);
    $this->assertNull(HtmlToLayoutBuilder::personFields(['name' => 'Kim Larson', 'link' => NULL])['field_external_source']);
    $this->assertSame(255, mb_strlen(HtmlToLayoutBuilder::personFields(['name' => 'A B', 'title' => str_repeat('x', 400)])['field_position']));
  }

  /**
   * History funding opportunities: an all-caps bold label heading.
   *
   * @covers ::splitHtml
   * @covers ::splitNotes
   */
  public function testAllCapsLabelHeadingGoesToSentenceCase(): void {
    // Sample-30 fix (Dec 6): bold-only labels stay bold text, never a heading.
    $html = self::text('<p><strong>OUTSIDE FELLOWSHIPS OR GRANTS:</strong></p><p>Students may apply.</p>');
    $this->assertStringContainsString('<p><strong>OUTSIDE FELLOWSHIPS OR GRANTS:</strong></p>', $html);
    $this->assertStringNotContainsString('<h2>', $html);
  }

  /**
   * All caps that isn't a bold label, or a mixed-case label, stays as typed.
   *
   * @covers ::splitHtml
   */
  public function testAllCapsTextThatIsNotALabelHeadingStays(): void {
    $html = self::text('<p>OUTSIDE FELLOWSHIPS OR GRANTS ARE LISTED BELOW.</p><p><strong>Funding Sources:</strong></p><p>Body.</p><p><strong>FAQ</strong></p><p>Body.</p>');
    $this->assertStringContainsString('<p>OUTSIDE FELLOWSHIPS OR GRANTS ARE LISTED BELOW.</p>', $html);
    $this->assertStringContainsString('Funding Sources', $html);
    $this->assertStringContainsString('FAQ', $html);
    $this->assertSame([], HtmlToLayoutBuilder::splitNotes());
  }

  /**
   * Yale-Smithsonian Advisory Committee: one name per line is a list.
   *
   * @covers ::splitHtml
   * @covers ::isNameLine
   */
  public function testLinePerNameParagraphBecomesAList(): void {
    $html = self::text("<p>Jane Doe, Professor of History<br />\n<a href=\"https://x.yale.edu\">J. Robert van der Berg</a><br>Mary O'Neil-Smith, <em>Smithsonian</em><br>John Q. Public Jr.<br>Ana de la Cruz</p>");
    $this->assertStringContainsString('<ul><li>Jane Doe, Professor of History</li><li><a href="https://x.yale.edu">J. Robert van der Berg</a></li><li>Mary O\'Neil-Smith, <em>Smithsonian</em></li>', $html);
    $this->assertStringNotContainsString('<br', $html);
    $this->assertSame(['Line-per-name paragraph turned into a bulleted list (5 names)'], HtmlToLayoutBuilder::splitNotes());
  }

  /**
   * A lead-in line ending in a colon stays a paragraph above the list.
   *
   * @covers ::splitHtml
   */
  public function testLeadInLineStaysAParagraphAboveTheNameList(): void {
    $html = self::text('<p>Committee members:<br>Jane Doe<br>John Smith, Chair<br>Ana de la Cruz<br>Lee Wong</p>');
    $this->assertStringContainsString('<p>Committee members:</p><ul><li>Jane Doe</li>', $html);
    $this->assertSame(['Line-per-name paragraph turned into a bulleted list (4 names)'], HtmlToLayoutBuilder::splitNotes());
    // The lead-in doesn't count toward the 4 lines.
    $this->assertStringNotContainsString('<ul>', self::text('<p>Committee members:<br>Jane Doe<br>John Smith<br>Lee Wong</p>'));
  }

  /**
   * A 3-line address and a 4-line block of sentences stay paragraphs.
   *
   * @covers ::splitHtml
   * @covers ::isNameLine
   */
  public function testAddressesAndSentenceLinesStayParagraphs(): void {
    $address = self::text('<p>Hall of Graduate Studies<br>320 York Street<br>New Haven, CT 06511</p>');
    $this->assertStringNotContainsString('<ul>', $address);
    $sentences = self::text('<p>The deadline is March 1.<br>Applications are reviewed in April.<br>Awards are announced in May.<br>Funds arrive in the fall.</p>');
    $this->assertStringNotContainsString('<ul>', $sentences);
    $long = self::text('<p>Department of History<br>Yale University<br>320 York Street<br>New Haven, CT 06520</p>');
    $this->assertStringNotContainsString('<ul>', $long);
    $this->assertSame([], HtmlToLayoutBuilder::splitNotes());
    $this->assertFalse(HtmlToLayoutBuilder::isNameLine('Jane Doe, see https://example.com'));
    $this->assertFalse(HtmlToLayoutBuilder::isNameLine('Jane Doe works here. She teaches'));
  }

}
