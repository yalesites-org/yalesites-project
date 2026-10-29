<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for the bugs found on the batch-2 review hub (2026-10-29).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class BatchTwoHubFixesTest extends UnitTestCase {

  /**
   * The text HTML of a split, whitespace squeezed.
   */
  private static function text(string $html, string $title = ''): string {
    $parts = HtmlToLayoutBuilder::splitHtml($html, 'd7', $title);
    return preg_replace('/\s+/', ' ', implode('', array_map(static fn($p) => $p['html'] ?? '', $parts)));
  }

  /**
   * Yale-Smithsonian /about-us: the Advisory Committee, long titles and all.
   *
   * The D7 body as stored (yalesite1023, node body), with its nbsp, a role in
   * parentheses after some names and a zero-width space after one.
   *
   * @covers ::splitHtml
   * @covers ::isNameLine
   */
  public function testAdvisoryCommitteeWithLongTitlesBecomesAList(): void {
    $html = "<p>Members of the 2018-2019 Advisory Committee include:</p>\r\n"
      . "<p class=\"rteindent1\"><strong>Edward Cooke</strong><span>, Charles F Montgomery Professor of the History of Art and Director, Center of Study in American Decorative Arts and Material Culture</span><br />\r\n"
      . "<strong>Martina&nbsp;Droth</strong>, Deputy Director of Research, Exhibitions and Publications, Yale Center for British Art<br />\r\n"
      . "<strong>Eduardo Fernandez-Duque</strong>, Professor of Anthropology, and School of Forestry and Environmental Sciences<br />\r\n"
      . "<strong>Tamar Gendler</strong> (Faculty co-chair)<span>, Dean of the Faculty of Arts and Sciences and Vincent J. Scully Professor of Philosophy</span><br />\r\n"
      . "<strong>Susan Gibbons</strong>&nbsp;(Chair)<span>, Stephen F. Gates &#39;68 University Librarian and Deputy Provost, Collections &amp; Scholarly Communication</span><br />\r\n"
      . "<strong>Peter Leonard</strong><span>, Director</span>, <span>Digital Humanities Lab</span><br />\r\n"
      . "<strong>Heather Nolin</strong><span><span>, Deputy Director for Exhibitions, Programming, and Education, <span>Yale University Art Gallery</span></span></span><br />\r\n"
      . "<strong>Stephen Pitti</strong><span>, Professor of History &amp; American Studies and Director, Center for the Study of Race, Indigeneity, and Transnational Migration</span><br />\r\n"
      . "<strong>Sally Promey</strong>\u{200B}, Professor of American Studies and Religious Studies, FAS, Professor of Religion and Visual Culture, ISM, and Director, Center for the Study of Material and Visual Cultures of Religion<br />\r\n"
      . "<strong>David Skelly</strong>, (Faculty co-chair), Frank R. Oastler Professor of Ecology; Director of the Peabody Museum of Natural History<br />\r\n"
      . "<strong>Joseph Zinter</strong><span>, Research Scientist &amp; Lecturer, School of Engineering and Applied Science and Assistant Director, Center for Engineering Innovation and Design</span></p>\r\n";
    $out = self::text($html);
    $this->assertSame(11, substr_count($out, '<li>'));
    $this->assertStringNotContainsString('<br', $out);
    $this->assertStringContainsString('<li><strong>Tamar Gendler</strong> (Faculty co-chair)<span>, Dean of the Faculty', $out);
    $this->assertStringContainsString('<p>Members of the 2018-2019 Advisory Committee include:</p>', $out);
    $this->assertContains('Line-per-name paragraph turned into a bulleted list (11 names)', HtmlToLayoutBuilder::splitNotes());
    $this->assertTrue(HtmlToLayoutBuilder::isNameLine('Susan Gibbons (Chair), Stephen F. Gates University Librarian'));
    $this->assertTrue(HtmlToLayoutBuilder::isNameLine("Sally Promey\u{200B}, Professor of American Studies"));
  }

  /**
   * Long lines that aren't "Name, title" still stay a paragraph.
   *
   * @covers ::splitHtml
   */
  public function testLongProseLinesStayAParagraph(): void {
    $long = str_repeat('Professor of American Studies and Religious Studies and more ', 6);
    $html = "<p>Jane Doe, $long<br>John Smith, Chair<br>Ana de la Cruz<br>Lee Wong</p>";
    $this->assertStringNotContainsString('<ul>', self::text($html));
    // A name part over 80 characters isn't a name.
    $html = '<p>' . str_repeat('Very Long Organization Name Here ', 3) . 'Inc, Partner<br>John Smith<br>Ana de la Cruz<br>Lee Wong</p>';
    $this->assertStringNotContainsString('<ul>', self::text($html));
  }

  /**
   * Jewish studies: the lecture series is named in the page title.
   *
   * The D7 event body as stored (yalesite311, node 288), cut down.
   *
   * @covers ::splitHtml
   * @covers ::properWords
   */
  public function testAllCapsHeadingKeepsProperNounsFromThePage(): void {
    $html = "<div class=\"rtecenter\"><strong>PAULA HYMAN MEMORIAL LECTURE SERIES</strong></div>\r\n"
      . "<div class=\"rtecenter\">&nbsp;</div>\r\n"
      . "<div class=\"rtecenter\"><strong>Monday, October 14, 4:00PM</strong></div>\r\n"
      . "<div class=\"rtecenter\">The lecture is held at the MacMillan Center.</div>\r\n";
    $title = 'Paula Hyman Memorial Lecture: Deborah Dash Moore, "How a Kosher Meat Boycott brought Jewish Women\'s History into the Mainstream"';
    $this->assertStringContainsString('<h2>Paula Hyman Memorial Lecture series</h2>', self::text($html, $title));
    $this->assertContains("Heading changed from all caps to sentence case: 'PAULA HYMAN MEMORIAL LECTURE SERIES' -> 'Paula Hyman Memorial Lecture series'", HtmlToLayoutBuilder::splitNotes());
    // The body alone is enough when it names her mid-sentence.
    $body = '<p><strong>PAULA HYMAN MEMORIAL LECTURE SERIES</strong></p><p>The series honors the late Paula Hyman, a historian.</p>';
    $this->assertStringContainsString('<h2>Paula Hyman memorial lecture series</h2>', self::text($body));
    // With no mention anywhere, plain sentence case as before.
    $none = '<p><strong>PAULA HYMAN MEMORIAL LECTURE SERIES</strong></p><p>Talks every fall.</p>';
    $this->assertStringContainsString('<h2>Paula hyman memorial lecture series</h2>', self::text($none));
  }

  /**
   * Telly Awards (yalesite311) and Franke Lectures (yalesite486).
   *
   * @covers ::splitHtml
   * @covers ::properWords
   */
  public function testProperNounsInTheBodyTextStayCapitalized(): void {
    $telly = '<p><strong>ABOUT THE TELLY AWARDS</strong></p><p>The Telly Awards is the premier award honoring video and television across all screens. Established in 1979, The Telly Awards receives over 12,000 entries.</p>';
    $this->assertStringContainsString('<h2>About the Telly Awards</h2>', self::text($telly));
    $franke = '<p><strong>FRANKE LECTURES IN THE HUMANITIES</strong></p><p>Monday, February 9. The Whitney Humanities Center hosts the Franke Lectures in the Humanities each spring.</p>';
    $this->assertStringContainsString('<h2>Franke Lectures in the Humanities</h2>', self::text($franke));
    // A capital at the start of a sentence, or a heading's own words, don't count.
    $doc = new \DOMDocument();
    $doc->loadHTML('<div id="r"><h2>Graduate Admissions</h2><p>Lectures are free. Ask the Dean, Franke said.</p></div>');
    $words = HtmlToLayoutBuilder::properWords($doc->getElementById('r'));
    $this->assertSame(['dean' => 'Dean', 'franke' => 'Franke'], $words);
  }

  /**
   * YIBS: the footer's Facebook and Twitter icons aren't partner logos.
   *
   * The D7 "Social Media Links" block as stored (yalesite458, block 6).
   *
   * @covers ::footerLogos
   * @covers ::isSocialLink
   */
  public function testSocialIconsAreNotFooterLogos(): void {
    $html = "<p class=\"rtecenter\"><a href=\"https://www.facebook.com/yalebiosphere/\" rel=\"nofollow\" target=\"_blank\"><img alt=\"\" src=\"/sites/default/files/images/facebook.png\" style=\"width:50px; height:50px\" /></a>&nbsp;&nbsp;&nbsp; <a href=\"https://twitter.com/YaleBiosphere\" rel=\"nofollow\"><img alt=\"\" src=\"/sites/default/files/images/twitter.png\" style=\"width:50px; height:50px\" /></a></p>\r\n";
    $found = HtmlToLayoutBuilder::footerLogos($html, 'yibs.yale.edu');
    $this->assertSame([], $found['logos']);
    $this->assertSame($html, $found['html']);
    // An icon named for the network, linking anywhere, stays too.
    $icon = '<p><a href="https://example.org/follow"><img src="/files/instagram-icon.png" width="40" height="40" alt=""></a></p>';
    $this->assertSame([], HtmlToLayoutBuilder::footerLogos($icon, 'x.yale.edu')['logos']);
    $this->assertTrue(HtmlToLayoutBuilder::isSocialLink('https://x.com/yale'));
    $this->assertTrue(HtmlToLayoutBuilder::isSocialLink('http://m.facebook.com/yale'));
    $this->assertFalse(HtmlToLayoutBuilder::isSocialLink('https://www.si.edu'));
    // A real partner logo with no alt still goes, alt left empty.
    $partner = HtmlToLayoutBuilder::footerLogos('<p><a href="https://www.si.edu"><img src="/files/si.png" width="90" height="90" alt=""></a></p>', 'x.yale.edu');
    $this->assertSame([['src' => '/files/si.png', 'alt' => '', 'url' => 'https://www.si.edu']], $partner['logos']);
  }

  /**
   * The site settings step never uses a file name as a footer logo's alt.
   *
   * site_settings.php runs as a drush script, so this reads its source.
   */
  public function testFooterLogoAltIsNeverTheFileName(): void {
    $src = file_get_contents(dirname(__DIR__, 3) . '/scripts/site_settings.php');
    $this->assertMatchesRegularExpression("/'field_media_image' => \\['target_id' => \\\$file->id\\(\\), 'alt' => \\(string\\) \\\$logo\\['alt'\\]\\]/", $src);
    $this->assertDoesNotMatchRegularExpression("/'alt' => [^\\n]*basename\\(/", $src);
  }

}
