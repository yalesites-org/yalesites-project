<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TemplateStatus;

/**
 * Calls Michael ruled on the loop-overnight-2026-12-22 board.
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class LoopBoardDec22Test extends UnitTestCase {

  /**
   * The text HTML of a split, whitespace squeezed.
   */
  private static function text(string $html): string {
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    return preg_replace('/\s+/', ' ', implode('', array_map(static fn($p) => $p['html'] ?? '', $parts)));
  }

  /**
   * Call-split-heading-lines: caas's name in bold over two lines.
   *
   * @covers ::splitHtml
   */
  public function testSplitBoldHeadingJoins(): void {
    $html = self::text('<div><strong>The Connecticut Academy</strong></div><div><strong><span>of Arts and Sciences</span></strong></div><div>P.O. Box 203865</div><div>New Haven, CT</div>');
    $this->assertStringContainsString('The Connecticut Academy of Arts and Sciences', $html);
    $this->assertSame(1, preg_match_all('#<h\d#', $html));
    // Two bold lines that each read as a heading stay apart.
    $two = self::text('<p><strong>Graduate Students</strong></p><p><strong>Postdoctoral Fellows</strong></p><p>Text here.</p>');
    $this->assertStringNotContainsString('Graduate Students Postdoctoral', $two);
    // Three bold lines are a list of names, never joined.
    $names = self::text('<p><strong>Ann Lee of</strong></p><p><strong>bob Ray</strong></p><p><strong>Cy Doe</strong></p><p>Text.</p>');
    $this->assertStringNotContainsString('Ann Lee of bob Ray', $names);
  }

  /**
   * Call-link-only-headings: Caccone Lab's download headings.
   *
   * @covers ::splitHtml
   */
  public function testFileLinkHeadingIsBoldText(): void {
    $html = self::text('<p>Intro text here.</p><h4><strong><a href="/sites/default/files/files/CV.pdf">Download a complete CV</a></strong></h4>'
      . '<h4><a href="/files/pubs.pdf"><strong>Download a complete publication list</strong></a></h4><p>More.</p>');
    $this->assertDoesNotMatchRegularExpression('#<h\d#', $html);
    $this->assertStringContainsString('<strong><a href="/sites/default/files/d7/files/CV.pdf">Download a complete CV</a></strong>', $html);
    // A heading with words beside the link, or a link to a page, stays.
    $this->assertMatchesRegularExpression('#<h\d>Forms: <a#', self::text('<h3>Forms: <a href="/f.pdf">form</a></h3><p>Text.</p>'));
    $this->assertMatchesRegularExpression('#<h\d><a href="/about">#', self::text('<h3><a href="/about">About us</a></h3><p>Text.</p>'));
    // A file link heading over its own write-up heads a section and stays.
    $this->assertMatchesRegularExpression('#<h\d><a href="/c.pdf"#', self::text('<h4><a href="/c.pdf">Sexual Consent</a></h4><p>Consent can only be accurately gauged through direct communication about it.</p>'));
  }

  /**
   * Call-box-upload-pages: a page that is only a Box upload form.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TemplateStatus::boxUploadOnly
   */
  public function testBoxUploadOnlyPage(): void {
    $script = '<script src="https://yalesecure.app.box.com/upload-widget/embed.js?folderID=83955632630&amp;height=420&amp;title=Submit%20File(s)%20to%20Laptop%201&amp;width=385" type="text/javascript"></script>';
    $this->assertSame('Submit File(s) to Laptop 1', TemplateStatus::boxUploadOnly($script));
    $this->assertSame('Submit File(s) to Laptop 1', TemplateStatus::boxUploadOnly("<p>&nbsp;</p>\n$script"));
    // A page with its own words keeps its status.
    $this->assertSame('', TemplateStatus::boxUploadOnly("<p>Upload your audio here.</p>$script"));
    $this->assertSame('', TemplateStatus::boxUploadOnly('<p>No form.</p>'));
  }

  /**
   * Call-small-headshots: 45px faculty photos count in a people list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::modeForLayout
   * @covers ::applyD7Shape
   */
  public function testSmallHeadshotsCountForPeople(): void {
    $live = ['layout' => 'stack', 'image' => FALSE, 'headshot' => TRUE];
    $this->assertSame('list_item', D7Context::modeForLayout($live, TRUE));
    $this->assertSame('condensed', D7Context::modeForLayout($live));
    $shape = D7Context::shapeFromOptions([], $live);
    $people = HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['profile']]], $shape);
    $this->assertSame('list_item', $people['view_mode']);
    $this->assertArrayHasKey('show_thumbnail', $people['field_options']);
    $posts = HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['post']]], $shape);
    $this->assertSame('condensed', $posts['view_mode']);
  }

  /**
   * Call-small-image-beside-sidebar: walpole's pointing hand.
   *
   * @covers ::decorativeBesideSidebar
   */
  public function testSmallDecorativeImageBesideSidebar(): void {
    $hand = ['type' => 'wrapped', 'small' => TRUE, 'width' => 100, 'alt' => '', 'src' => '/files/hand.png', 'html' => '<p>Fellowships</p>'];
    $this->assertTrue(HtmlToLayoutBuilder::decorativeBesideSidebar($hand));
    $this->assertTrue(HtmlToLayoutBuilder::decorativeBesideSidebar(['type' => 'image'] + $hand));
    $this->assertFalse(HtmlToLayoutBuilder::decorativeBesideSidebar(['alt' => 'A hand'] + $hand));
    $this->assertFalse(HtmlToLayoutBuilder::decorativeBesideSidebar(['small' => FALSE] + $hand));
    // Walpole's hand is linked; a linked icon still counts.
    $this->assertTrue(HtmlToLayoutBuilder::decorativeBesideSidebar(['link' => '/x'] + $hand));
    // A small photo floated beside a bio is content (caas headshots).
    $this->assertFalse(HtmlToLayoutBuilder::decorativeBesideSidebar(['floated' => TRUE] + $hand));
    $this->assertFalse(HtmlToLayoutBuilder::decorativeBesideSidebar(['type' => 'image', 'float' => 'left'] + $hand));
    // A 150px headshot with no alt text is content, not decoration (caas).
    $this->assertFalse(HtmlToLayoutBuilder::decorativeBesideSidebar(['width' => 150] + $hand));
    $this->assertFalse(HtmlToLayoutBuilder::decorativeBesideSidebar(['width' => 0] + $hand));
  }

  /**
   * The code-defined people view takes its page displays' measured look.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::pageLayoutFallback
   */
  public function testCodeViewPageTakesMeasuredLook(): void {
    $look = ['layout' => 'stack', 'image' => FALSE, 'headshot' => TRUE];
    $layouts = ['people-page_1' => $look + ['rows' => 4], 'people-page_5' => $look + ['rows' => 2], 'calendar-page_1' => ['layout' => 'grid']];
    $this->assertSame($look, D7Context::pageLayoutFallback($layouts, 'people', 'page'));
    $this->assertSame([], D7Context::pageLayoutFallback($layouts, 'people', 'block_1'));
    $this->assertSame($look, D7Context::pageLayoutFallback($layouts, 'people', 'page_5'));
    $layouts['people-page_5']['layout'] = 'grid';
    $this->assertSame([], D7Context::pageLayoutFallback($layouts, 'people', 'page'));
  }

  /**
   * D7 rows with a summary and no photo are the List display without photos.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::applyD7Shape
   */
  public function testSummaryRowsKeepTheList(): void {
    $news = ['filters' => ['types' => ['post']], 'field_options' => ['show_thumbnail' => 'show_thumbnail']];
    $shape = D7Context::shapeFromOptions(['style_plugin' => 'default'], ['layout' => 'stack', 'image' => FALSE, 'summary' => TRUE]);
    $p = HtmlToLayoutBuilder::applyD7Shape($news, $shape);
    $this->assertSame('list_item', $p['view_mode']);
    $this->assertArrayNotHasKey('show_thumbnail', $p['field_options']);
    $bare = D7Context::shapeFromOptions(['style_plugin' => 'default'], ['layout' => 'stack', 'image' => FALSE, 'summary' => FALSE]);
    $this->assertSame('condensed', HtmlToLayoutBuilder::applyD7Shape($news, $bare)['view_mode']);
    $body = D7Context::shapeFromOptions(['style_plugin' => 'default', 'fields' => ['title' => [], 'body' => []]]);
    $this->assertTrue($body['summary']);
  }

  /**
   * An off-menu resource list keeps D7's keyword search box.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::offMenuListBlock
   */
  public function testOffMenuResourceListKeepsSearch(): void {
    $opts = ['filters' => ['keys' => ['field' => 'keys', 'exposed' => TRUE], 'type' => ['field' => 'type']]];
    $blk = D7Context::offMenuListBlock('resources', 'Fellows\' Bookshelf', ['options' => $opts, 'per_page' => 10]);
    $p = json_decode($blk['params'], TRUE);
    $this->assertSame('show_search_filter', $p['exposed_filter_options']['show_search_filter'] ?? NULL);
    $blk = D7Context::offMenuListBlock('resources', 'Papers', ['options' => [], 'per_page' => 10]);
    $this->assertArrayNotHasKey('show_search_filter', (array) (json_decode($blk['params'], TRUE)['exposed_filter_options'] ?? []));
  }

  /**
   * A short, settled list D7 showed with real text becomes Text.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::staticItemsText
   */
  public function testStaticItemsAreText(): void {
    $long = str_repeat('Research and training in clinical science. ', 8);
    $row = static fn(string $t, string $body): string => '<div class="views-row"><h2><a href="/r">' . $t . '</a></h2><p>' . $body . '</p><p>Read more</p></div>';
    $live = '<div class="view">' . $row('Clinical', $long) . $row('Cognitive', $long) . '</div>';
    $items = [['title' => 'Clinical', 'href' => '/c', 'created' => 1300000000], ['title' => 'Cognitive', 'href' => '/g', 'created' => 1300000000]];
    $out = HtmlToLayoutBuilder::staticItemsText($live, $items, 1800000000);
    $this->assertCount(2, $out);
    $this->assertStringContainsString('<h2>Clinical</h2>', $out[0]);
    $this->assertStringContainsString('<a href="/c">Read more about Clinical</a>', $out[0]);
    $this->assertStringNotContainsString('<p>Read more</p>', $out[0]);
    // A recent item, or a short teaser, keeps the View.
    $items[1]['created'] = 1790000000;
    $this->assertNull(HtmlToLayoutBuilder::staticItemsText($live, $items, 1800000000));
    $items[1]['created'] = 1300000000;
    $this->assertNull(HtmlToLayoutBuilder::staticItemsText('<div class="view">' . $row('Clinical', 'Short.') . $row('Cognitive', $long) . '</div>', $items, 1800000000));
  }

  /**
   * A light gray theme box is a color on the homepage only.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::nearestSectionTheme
   */
  public function testLightGrayBoxOnHomepage(): void {
    $palette = ['one' => '#00356b', 'two' => '#f9f9f9', 'three' => '#dddddd'];
    $this->assertNull(HtmlToLayoutBuilder::nearestSectionTheme('rgb(240, 240, 240)', $palette));
    $this->assertSame('two', HtmlToLayoutBuilder::nearestSectionTheme('rgb(240, 240, 240)', $palette, TRUE));
    $this->assertNull(HtmlToLayoutBuilder::nearestSectionTheme('rgb(255, 255, 255)', $palette, TRUE));
  }

  /**
   * Three homepage boxes: two columns, unless a box holds a list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::homepageColumns
   */
  public function testHomepageColumnsSkipLists(): void {
    $b = (new \ReflectionClass(HtmlToLayoutBuilder::class))->newInstanceWithoutConstructor();
    $regions = [1 => 'postscript_first', 2 => 'postscript_second', 3 => 'postscript_third'];
    $keyed = [[1, 0, '<p>Events</p>'], [2, 0, '<p>Contact</p>'], [3, 0, '<p>Apply</p>']];
    $this->assertStringContainsString('<div class="row"><div><p>Events</p></div><div><p>Contact</p></div></div><p>Apply</p>', $b->homepageColumns($keyed, $regions));
    $keyed[1][2] = '<h2>News</h2><p>[[spike:news:all:list_item|News]]</p><p><a href="/news">More news</a></p>';
    $this->assertStringNotContainsString('class="row"', $b->homepageColumns($keyed, $regions));
  }

  /**
   * A card keeps its whole text when its title starts the text too.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::cardPiece
   */
  public function testCardTextKeepsTitleWords(): void {
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div><p><img src="/a.jpg" alt=""></p><h3>Master of Science in Nursing</h3><p>The Master of Science in Nursing (MSN) curriculum is for RN entrants.</p><p><a href="/msn">Master of Science in Nursing</a></p></div>');
    $card = HtmlToLayoutBuilder::cardPiece($doc->getElementsByTagName('div')->item(0), 800);
    $this->assertSame('Master of Science in Nursing', $card['heading']);
    $this->assertSame('The Master of Science in Nursing (MSN) curriculum is for RN entrants.', $card['text']);
    // A link around the whole box keeps the text.
    @$doc->loadHTML('<?xml encoding="utf-8"?><div><a href="/x"><h3>Doctoral Program</h3><img src="/b.jpg" alt=""><p>Apply to the Doctoral Program today.</p></a></div>');
    $card = HtmlToLayoutBuilder::cardPiece($doc->getElementsByTagName('div')->item(0), 800);
    $this->assertSame('Apply to the Doctoral Program today.', $card['text']);
  }

  /**
   * A heading right above cards is the Custom Cards title.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::headingIntoCards
   */
  public function testHeadingIntoCards(): void {
    $parts = HtmlToLayoutBuilder::headingIntoCards([
      ['type' => 'text', 'html' => '<h2>Academic Programs</h2>'],
      ['type' => 'cards', 'cards' => []],
      ['type' => 'text', 'html' => '<h2>Other</h2><p>Text.</p>'],
      ['type' => 'cards', 'cards' => []],
    ]);
    $this->assertCount(3, $parts);
    $this->assertSame('Academic Programs', $parts[0]['heading']);
    $this->assertArrayNotHasKey('heading', $parts[2]);
  }

  /**
   * Duplicate titles match with case and punctuation ignored.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::titleKey
   */
  public function testTitleKeyIgnoresCaseAndPunctuation(): void {
    $this->assertSame(HtmlToLayoutBuilder::titleKey('BIOLOGICAL-CONTROL OF EUTROPHICATION IN LAKES'), HtmlToLayoutBuilder::titleKey('Biological control of eutrophication in lakes'));
    $this->assertSame(HtmlToLayoutBuilder::titleKey('Studying invasion: have we missed the boat?'), HtmlToLayoutBuilder::titleKey('Studying invasion have we missed the boat'));
    $this->assertSame(HtmlToLayoutBuilder::titleKey('intra-cohort cannibalism'), HtmlToLayoutBuilder::titleKey('Intracohort cannibalism'));
    $this->assertNotSame(HtmlToLayoutBuilder::titleKey('Food Chains in Freshwaters'), HtmlToLayoutBuilder::titleKey('Food chains in freshwater'));
  }

  /**
   * The converter fixes the a11y errors it can.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::a11yFix
   */
  public function testA11yFix(): void {
    [$out, $fixed] = HtmlToLayoutBuilder::a11yFix('<h2> </h2><h2>Fall 2021</h2><p><a href="/node/463">&nbsp;</a> text <a href="http://x"><span>.</span></a> <a href="/y">Read</a></p><table><tbody><tr><td>Aug 9</td><td>Registration opens</td></tr><tr><td>Aug 16</td><td>Classes begin</td></tr></tbody></table>');
    $this->assertStringNotContainsString('<h2> </h2>', $out);
    $this->assertStringContainsString('<h2>Fall 2021</h2>', $out);
    $this->assertStringNotContainsString('/node/463', $out);
    $this->assertStringNotContainsString('http://x', $out);
    $this->assertStringContainsString('<span>.</span>', $out);
    $this->assertStringContainsString('<a href="/y">Read</a>', $out);
    $this->assertStringContainsString('<th>Aug 9</th>', $out);
    $this->assertSame(['empty heading' => 1, 'link with no words' => 2, 'table with no header cells' => 1], $fixed);
    // A table with long first cells is left for the owner.
    [, $none] = HtmlToLayoutBuilder::a11yFix('<table><tr><td>' . str_repeat('word ', 20) . '</td><td>x</td></tr><tr><td>y</td><td>z</td></tr></table>');
    $this->assertSame([], $none);
  }


  /**
   * Jump-link targets survive: Word footnotes and empty-heading ids.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::a11yFix
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testJumpTargetsKept(): void {
    [$out] = HtmlToLayoutBuilder::a11yFix('<p><a id="anchor-x"></a>Text</p><h3 id="top"> </h3>');
    $this->assertStringContainsString('<a id="anchor-x"></a>', $out);
    $this->assertStringContainsString('<a id="top"></a>', $out);
    $this->assertStringNotContainsString('<h3', $out);
    $html = json_encode(HtmlToLayoutBuilder::splitHtml('<p>Claim<a href="#_ftn1" name="_ftnref1"><sup>[1]</sup></a></p><p><a href="#_ftnref1" name="_ftn1"><sup>[1]</sup></a> Source.</p>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('id=\\"anchor-_ftnref1\\"', $html);
    $this->assertStringContainsString('id=\\"anchor-_ftn1\\"', $html);
    $this->assertStringContainsString('href=\\"#anchor-_ftn1\\"', $html);
  }

  /**
   * A block with an extra </div> no longer swallows the blocks after it.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::dropStrayClosers
   */
  public function testDropStrayClosers(): void {
    $this->assertSame('<div><p>A</p></div><p>B</p>', HtmlToLayoutBuilder::dropStrayClosers('<div><p>A</p></div></div><p>B</p>'));
    $this->assertSame('<p>A</p>', HtmlToLayoutBuilder::dropStrayClosers('<p>A</p></div>'));
    $same = '<div><div>x</div></div>';
    $this->assertSame($same, HtmlToLayoutBuilder::dropStrayClosers($same));
    $html = json_encode(HtmlToLayoutBuilder::splitHtml('<p>One</p></div></div><h2>Two</h2><p>Three</p>'));
    $this->assertStringContainsString('Three', $html);
  }

  /**
   * The template's starter news stories are recognized by title.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isStarterStory
   */
  public function testStarterStories(): void {
    $this->assertTrue(HtmlToLayoutBuilder::isStarterStory('Tree of life of birds almost complete'));
    $this->assertTrue(HtmlToLayoutBuilder::isStarterStory("'Everything is Dada' in Yale Art Gallery's new exhibit"));
    $this->assertFalse(HtmlToLayoutBuilder::isStarterStory('Tree of life of fish almost complete'));
  }

  /**
   * An envelope icon in an email link becomes the link's words.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::mailIconText
   */
  public function testMailIconText(): void {
    $json = json_encode(HtmlToLayoutBuilder::splitHtml('<div><strong>Steve Chang</strong> <a href="mailto:s@yale.edu"><img alt="Email Steve Chang" src="/sites/default/files/images/mail.png" style="width:20px; height:20px" /></a></div>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('Email Steve Chang</a>', $json);
    $this->assertStringNotContainsString('"image"', $json);
    $json = json_encode(HtmlToLayoutBuilder::splitHtml('<p><a href="mailto:s@yale.edu"><img alt="" src="/m.png" width="16" height="16"></a></p>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('>Email</a>', $json);
    // A real photo linked to email stays an image.
    $json = json_encode(HtmlToLayoutBuilder::splitHtml('<p><a href="mailto:s@yale.edu"><img alt="Steve" src="/s.jpg" width="150" height="150"></a></p>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringNotContainsString('>Email</a>', $json);
  }

  /**
   * An address under a logo stays text with its lines.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testAddressUnderLogoNotCaption(): void {
    $json = json_encode(HtmlToLayoutBuilder::splitHtml('<p><img alt="" src="/l.png" style="width:115px; height:115px" /><br /><strong>100 College Street</strong><br />Department of Psychology<br />New Haven, CT 06520</p>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringNotContainsString('"caption":"100 College', $json);
    $this->assertStringContainsString('Department of Psychology<br', $json);
    // A one-line caption is still a caption.
    $json = json_encode(HtmlToLayoutBuilder::splitHtml('<p><img alt="" src="/l.png" width="300" height="200"><br>Students at the lab, 2024</p>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('"caption":"Students at the lab, 2024"', $json);
  }

  /**
   * An Embed gets an accessible title: D7's own, else the source name.
   */
  public function testEmbedTitle(): void {
    $this->assertSame('Becton Center map', HtmlToLayoutBuilder::embedTitle('<iframe src="https://www.google.com/maps/embed?pb=1" title=" Becton  Center map "></iframe>', 'Google Maps'));
    $this->assertSame('Google Maps', HtmlToLayoutBuilder::embedTitle('<iframe src="https://www.google.com/maps/embed?pb=1" title=""></iframe>', 'Google Maps'));
    $this->assertSame('Embedded content', HtmlToLayoutBuilder::embedTitle('https://example.com/x', ''));
  }

  /**
   * An unclosed heading ends at its first block child; its photo is kept.
   */
  public function testUnclosedHeading(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<h1><img alt="" src="/f/probe.jpg" width="300" height="269">The Facility<h5><a href="/d">The Department</a></h5><div>Body text here.</div>');
    $json = json_encode($parts, JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('"type":"image"', $json);
    $this->assertStringContainsString('/f/probe.jpg', $json);
    $this->assertStringContainsString('Body text here.', $json);
    $this->assertStringContainsString('<h2>The Facility</h2>', $json);
  }

  /**
   * Prose typed as a heading becomes a paragraph; real headings stay.
   */
  public function testProseHeadings(): void {
    $json = json_encode(HtmlToLayoutBuilder::splitHtml('<h2>OIS 2026</h2><h5>Dear Class of 2030,</h5><h5>We are so excited to welcome you to Yale and New Haven!</h5><h5>Organizers:</h5><h5>What is a long question about the program?</h5><p>Text.</p>'), JSON_UNESCAPED_SLASHES);
    $this->assertStringContainsString('<p>Dear Class of 2030,</p>', $json);
    $this->assertStringContainsString('<p>We are so excited to welcome you to Yale and New Haven!</p>', $json);
    $this->assertStringContainsString('<h2>OIS 2026</h2>', $json);
    $this->assertStringNotContainsString('<p>Organizers:</p>', $json);
    $this->assertStringNotContainsString('<p>What is a long', $json);
  }

  /**
   * A heading above a one-list Link Grid becomes its list heading.
   */
  public function testHeadLinkGrids(): void {
    $li = '';
    foreach (range(1, 7) as $i) {
      $li .= '<li><a href="http://x' . $i . '.org/">Org ' . $i . '</a></li>';
    }
    $parts = HtmlToLayoutBuilder::splitHtml('<h5>Other Christian Organizations at Yale</h5><ul>' . $li . '</ul>');
    $this->assertCount(1, $parts);
    $this->assertSame('Other Christian Organizations at Yale', $parts[0]['heading']);
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Intro text.</p><h3>Links</h3><ul>' . $li . '</ul>');
    $this->assertSame('<p>Intro text.</p>', $parts[0]['html']);
    $this->assertSame('Links', $parts[1]['heading']);
  }

  /**
   * A body's opening heading, for a sidebar box with no block title.
   */
  public function testLeadHeading(): void {
    $this->assertSame('Other Christian Organizations at Yale', HtmlToLayoutBuilder::leadHeading("<h5>Other Christian Organizations at Yale</h5>\n<ul><li><a href=\"/a\">A</a></li></ul>"));
    $this->assertSame('', HtmlToLayoutBuilder::leadHeading('<ul><li><a href="/a">A</a></li></ul><h5>Late</h5>'));
  }

}
