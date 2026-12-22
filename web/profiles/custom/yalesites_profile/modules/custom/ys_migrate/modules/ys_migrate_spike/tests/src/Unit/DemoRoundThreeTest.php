<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PostOwnDate;

/**
 * Converter rules from Michael's third demo polish round (2026-12-08).
 *
 * @group ys_migrate_spike
 */
class DemoRoundThreeTest extends UnitTestCase {

  /**
   * The text HTML of splitHtml(), parts joined, whitespace collapsed.
   */
  private static function text(string $html): string {
    $out = '';
    $walk = static function (array $parts) use (&$walk, &$out): void {
      foreach ($parts as $p) {
        if (in_array($p['type'], ['text', 'emphasized'], TRUE)) {
          $out .= ($p['type'] === 'emphasized' ? '[EM]' : '') . $p['html'];
        }
        elseif ($p['type'] === 'columns') {
          foreach ($p['cells'] as $cell) {
            $walk($cell);
          }
        }
        else {
          $out .= '[' . $p['type'] . ']';
        }
      }
    };
    $walk(HtmlToLayoutBuilder::splitHtml($html));
    return preg_replace('/\s+/', ' ', $out);
  }

  /**
   * Finding 1: a fellow's own year is the post's publish date.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PostOwnDate::dateField
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PostOwnDate::normalize
   */
  public function testPostOwnDate(): void {
    $this->assertSame('field_year_date', PostOwnDate::dateField(['body' => 'text_with_summary', 'field_year_date' => 'datetime', 'field_image' => 'image']));
    // Two dates: unclear which one, so none.
    $this->assertNull(PostOwnDate::dateField(['field_start' => 'datetime', 'field_year_date' => 'date']));
    // The post's usual date fields and expiry dates don't count.
    $this->assertNull(PostOwnDate::dateField(['field_date' => 'datetime']));
    $this->assertSame('field_year', PostOwnDate::dateField(['field_year' => 'datestamp', 'field_expiration_date' => 'datetime']));
    $this->assertSame('2026-01-01 00:00:00', PostOwnDate::normalize('2026-01-01T00:00:00'));
    $this->assertSame('2026-01-01 00:00:00', PostOwnDate::normalize('2026-01-01'));
    $this->assertSame('1970-01-02 00:00:00', PostOwnDate::normalize('86400'));
    $this->assertNull(PostOwnDate::normalize(''));
  }

  /**
   * Finding 1: a long post list page is a Post View with year and search.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::postListPageParams
   */
  public function testPostListPageParams(): void {
    $p = json_decode(HtmlToLayoutBuilder::postListPageParams('12', 0, 305), TRUE);
    $this->assertSame('field_publish_date:DESC', $p['sort_by']);
    $this->assertSame('list_item', $p['view_mode']);
    $this->assertSame('pager', $p['display']);
    $this->assertSame(['show_year_filter' => 'show_year_filter', 'show_search_filter' => 'show_search_filter'], $p['exposed_filter_options']);
    $this->assertSame([12], $p['filters']['terms_include']);
    // The current fellow: one item, no filters.
    $one = json_decode(HtmlToLayoutBuilder::postListPageParams('12', 1, 1), TRUE);
    $this->assertSame('limit', $one['display']);
    $this->assertSame(1, $one['limit']);
    $this->assertEmpty($one['exposed_filter_options']);
  }

  /**
   * Finding 2: what Editoria11y would flag becomes a heading.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testFakeHeadings(): void {
    $long = str_repeat('Students take courses across departments and rotate through labs. ', 5);
    // A bold-only line with content after it.
    $this->assertStringContainsString('<h2>Research Rotations</h2>', self::text('<p><strong>Research Rotations</strong></p><p>Students do three rotations.</p>'));
    // Bold line, a line break, then a long paragraph: split.
    $t = self::text("<p><strong>Your First Year</strong><br>$long</p>");
    $this->assertStringContainsString('<h2>Your First Year</h2>', $t);
    $this->assertStringContainsString('<p>Students take courses', $t);
    // A bold lead-in to a short paragraph stays.
    $this->assertStringContainsString('<strong>Rotation 1: </strong>', self::text('<p><strong>Rotation 1: </strong>Sep 14 - Oct 30</p><p>More.</p>'));
    $this->assertStringContainsString('<strong>Christine Dien</strong> (2023 - )', self::text('<p><strong>Christine Dien</strong> (2023 - ) | ORCID</p><p>x</p>'));
    // Full dates and greetings stay bold.
    $this->assertStringContainsString('<strong>March 3, 2026</strong>', self::text('<p><strong>March 3, 2026</strong></p><p>The talk.</p>'));
    $this->assertStringContainsString('<strong>Dear Colleagues</strong>', self::text('<p><strong>Dear Colleagues</strong></p><p>Welcome back.</p>'));
    // Three bold lines in a row are names, not headings.
    $names = self::text('<p><strong>Ann Lee</strong></p><p><strong>Bo Chen</strong></p><p><strong>Cy Diaz</strong></p><p>Our staff.</p>');
    $this->assertStringNotContainsString('<h2>', $names);
    $this->assertStringContainsString('<strong>Bo Chen</strong>', $names);
    // Nothing after it: not a heading.
    $this->assertStringNotContainsString('<h2>', self::text('<p>Intro.</p><p><strong>Last line</strong></p>'));
    // Large type, no sentence punctuation, not after a heading.
    $this->assertStringContainsString('<h2>Program Highlights</h2>', self::text('<p><span style="font-size:24px">Program Highlights</span></p><p>Body.</p>'));
    // Under a real heading the level steps down; a bold link stays a link.
    $this->assertStringContainsString('<h3>Fall</h3>', self::text('<h2>Your First Year</h2><p><strong>Fall</strong></p><p>Courses.</p>'));
    $this->assertStringNotContainsString('<h2>', self::text('<p><strong><a href="/x">Apply</a></strong></p><p>Body.</p>'));
  }

  /**
   * Finding 12: numbered bold lines; finding 11: a repeated run of titles.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fakeHeadingLine
   */
  public function testNumberedAndRepeatedTitles(): void {
    $t = self::text('<p><strong>1.&nbsp;<strong>Elective Coursework and Individual Concentration</strong></strong></p><p>Each student.</p>'
      . '<p><strong>2. Environmental Humanities Workshop: &ldquo;Topics in the Environmental Humanities&rdquo;</strong></p><p>The workshop.</p>');
    $this->assertMatchesRegularExpression('#<h2>1\.\s*Elective Coursework and Individual Concentration</h2>#u', $t);
    $this->assertStringContainsString('<h2>2. Environmental Humanities Workshop: “Topics in the Environmental Humanities”</h2>', $t);
    $course = static fn(string $title) => "<div>AFST 3300</div><div><strong>$title</strong></div><div>Veronica Waweru</div><div>W 1:30-3:25pm</div>";
    $t = self::text($course('Socio-ecology of water in Eastern Africa') . $course('Dancing Till the World Ends: Performance and Political Crisis') . $course('Black Planetary Studies'));
    // The title with a colon is promoted with the rest of its run.
    $this->assertSame(3, substr_count($t, '<h2>'));
    $this->assertStringContainsString('<h2>Dancing Till the World Ends: Performance and Political Crisis</h2>', $t);
    // A lone colon title on its own is still left alone.
    $this->assertStringNotContainsString('<h2>', self::text('<p><strong>Note: read this</strong></p><p>x</p>'));
  }

  /**
   * Finding 4: h5 headings stay headings, in the case D7 showed.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fixHeadings
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::headingCase
   */
  public function testHeadingLevelsAndCase(): void {
    $stack = [];
    [$out] = HtmlToLayoutBuilder::fixHeadings('<h4>Two Academic Tracks</h4><h5><strong>bioinformatics track</strong></h5><p>x</p>', $stack);
    $this->assertStringContainsString('<h2>Two Academic Tracks</h2>', $out);
    $this->assertStringContainsString('<h3><strong>Bioinformatics Track</strong></h3>', $out);
    $stack = [];
    [$out] = HtmlToLayoutBuilder::fixHeadings('<h3>March 3, 2026</h3>', $stack);
    $this->assertSame('<p><strong>March 3, 2026</strong></p>', $out);
    $this->assertSame('The Art of Water and the City', HtmlToLayoutBuilder::titleCase('the art of water and the city'));
    $this->assertSame('Mixed Case stays', HtmlToLayoutBuilder::headingCase('Mixed Case stays'));
    $this->assertSame('Shown Capitalized', HtmlToLayoutBuilder::headingCase('Shown capitalized', ' style="text-transform: capitalize"'));
  }

  /**
   * Finding 8: lead lines are emphasized text; decisions win.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::applyStyledLines
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isSentence
   */
  public function testEmphasizedLines(): void {
    $t = self::text('<p class="intro"><span style="font-size:28px;">Yale students have access to some of the finest collegiate resources in the world.</span></p><p>Body.</p>');
    $this->assertStringStartsWith('[EM]<p>', $t);
    $this->assertStringNotContainsString('font-size', $t);
    $t = self::text('<h3>Yale offers its students many options when it comes to funding their research. Some are below.</h3><h2>SAA Funding</h2><p>x</p>');
    $this->assertStringStartsWith('[EM]<p>Yale offers', $t);
    $this->assertStringContainsString('<h2>SAA Funding</h2>', $t);
    // An FAQ question at the top stays a heading.
    $this->assertStringNotContainsString('[EM]', self::text('<h5>Can I complete the program part-time or online in the evenings?</h5><p>No.</p>'));
    // A styled sentence is never made a heading.
    $this->assertStringNotContainsString('<h2>', self::text('<p><span style="font-size:24px">Yale had 2,126 active sponsored awards in research funding in FY15.</span></p><p>x</p>'));
    $html = '<h3>Yale Anthropology Statement on Racism</h3><p><strong>Short label</strong></p><p>x</p>';
    $out = HtmlToLayoutBuilder::applyStyledLines($html, [['match' => 'yale anthropology statement', 'as' => 'heading'], ['match' => 'Short label', 'as' => 'text']]);
    $this->assertStringContainsString('<h2>Yale Anthropology Statement on Racism</h2>', $out);
    $this->assertStringContainsString('<p>Short label</p>', $out);
    $out = HtmlToLayoutBuilder::applyStyledLines('<p>Lead line here.</p>', [['match' => 'Lead line', 'as' => 'emphasized']]);
    $this->assertStringContainsString('data-spike-emphasis', $out);
    $this->assertSame('[EM]<p>Lead line here.</p>', self::text($out));
  }

  /**
   * Loop cycle 17: a view defined in code keeps the count the page showed.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::applyD7Shape
   */
  public function testCodeViewKeepsPageCount(): void {
    $shape = D7Context::shapeFromOptions([], ['layout' => 'stack', 'image' => TRUE, 'rows' => 3]);
    $this->assertSame('unknown', $shape['pager']);
    $p = HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['post']], 'display' => 'limit', 'limit' => 3], $shape);
    $this->assertSame(['limit', 3], [$p['display'], $p['limit']]);
    $p = HtmlToLayoutBuilder::applyD7Shape(['filters' => ['types' => ['post']], 'display' => 'pager', 'limit' => 10], $shape);
    $this->assertSame('all', $p['display']);
  }

  /**
   * Loop cycle 16: a run of sentence headings at the top are all lead lines.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::isLayoutTable
   */
  public function testTopSentenceRunAndOneColumnTables(): void {
    $t = self::text('<h3><strong>To visit the Google Scholar page for this lab, click <a href="https://x.org">here.</a></strong></h3><h3><strong>To download a complete Publication List, click <a href="/a.pdf">here.</a></strong></h3><h2>2022</h2><p>x</p>');
    $this->assertSame(2, substr_count($t, '[EM]'));
    $this->assertStringContainsString('<h2>2022</h2>', $t);
    // A sentence heading after a real heading stays a heading.
    $t = self::text('<h2>Funding</h2><h3>Yale offers its students many options when it comes to funding.</h3><p>x</p>');
    $this->assertStringNotContainsString('[EM]', $t);
    $doc = new \DOMDocument();
    $doc->loadHTML('<h2>2022</h2><table><tr><td>Paper one</td></tr><tr><td>Paper two</td></tr></table><h2>2021</h2><table><tr><td>Paper 3</td></tr><tr><td>Paper 4</td></tr><tr><td>Paper 5</td></tr></table>');
    $this->assertFalse(HtmlToLayoutBuilder::isLayoutTable($doc->getElementsByTagName('table')->item(0)));
    // On its own (caas: a title row over a bio row) it stays layout.
    $doc->loadHTML('<table><tr><td>Title: A talk</td></tr><tr><td>The speaker is ...</td></tr></table>');
    $this->assertTrue(HtmlToLayoutBuilder::isLayoutTable($doc->getElementsByTagName('table')->item(0)));
    $doc->loadHTML('<table><tr><td>Left</td><td>Right</td></tr></table>');
    $this->assertTrue(HtmlToLayoutBuilder::isLayoutTable($doc->getElementsByTagName('table')->item(0)));
    $doc->loadHTML('<table><tr><td colspan="2">Top</td></tr><tr><td>A</td><td>B</td></tr></table>');
    $this->assertTrue(HtmlToLayoutBuilder::isLayoutTable($doc->getElementsByTagName('table')->item(0)));
  }

  /**
   * Finding 5: a D7 button is a Button Link; a real form isn't.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::buttonPiece
   */
  public function testButtons(): void {
    $doc = new \DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><div><form action="https://gsas.yale.edu/admission" target="_blank"><input type="submit" value="Apply through GSAS"></form>'
      . '<form action="https://x.yale.edu/search" method="get"><input type="hidden" name="q" value="cbb"><button>Search CBB</button></form>'
      . '<form action="http://mailman.yale.edu/subscribe" method="POST"><input type="email" name="email"><input type="submit" value="Sign Me Up!"></form>'
      . '<p><a class="btn btn-primary" href="/apply">Apply now</a></p><p><a class="button" href="/x">Read</a> more text</p></div>');
    $els = iterator_to_array($doc->getElementsByTagName('div')->item(0)->childNodes);
    $this->assertSame(['type' => 'button', 'href' => 'https://gsas.yale.edu/admission', 'title' => 'Apply through GSAS'], HtmlToLayoutBuilder::buttonPiece($els[0]));
    $this->assertSame('https://x.yale.edu/search?q=cbb', HtmlToLayoutBuilder::buttonPiece($els[1])['href']);
    $this->assertNull(HtmlToLayoutBuilder::buttonPiece($els[2]));
    $this->assertSame(['type' => 'button', 'href' => '/apply', 'title' => 'Apply now'], HtmlToLayoutBuilder::buttonPiece($els[3]));
    $this->assertNull(HtmlToLayoutBuilder::buttonPiece($els[4]));
    $this->assertStringContainsString('[button]', self::text('<p>Apply by Dec 1.</p><form action="https://gsas.yale.edu/admission"><input type="submit" value="Apply through GSAS"></form>'));
  }

  /**
   * Findings 6 and 10: the View block set the way D7 showed the list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::shapeFromOptions
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::applyD7Shape
   */
  public function testD7Shape(): void {
    $base = json_decode(HtmlToLayoutBuilder::viewParams('profiles', '3'), TRUE);
    // Steering Committee: a table with pictures, an exposed category, 20 a page.
    $shape = D7Context::shapeFromOptions([
      'style_plugin' => 'table',
      'fields' => ['picture' => ['type' => 'image'], 'name' => []],
      'pager' => ['type' => 'full', 'options' => ['items_per_page' => '20']],
      'filters' => ['field_type_people_category_value' => ['field' => 'field_type_people_category_value', 'table' => 'field_data_field_type_people_category', 'exposed' => TRUE, 'expose' => ['label' => 'Search by Category']]],
      'sorts' => ['field_lastname_value' => ['field' => 'field_lastname_value', 'order' => 'ASC']],
    ]);
    $p = HtmlToLayoutBuilder::applyD7Shape($base, $shape);
    $this->assertSame('list_item', $p['view_mode']);
    $this->assertSame('pager', $p['display']);
    $this->assertSame(20, $p['limit']);
    $this->assertSame(['show_search_filter' => 'show_search_filter', 'show_category_filter' => 'show_category_filter'], $p['exposed_filter_options']);
    $this->assertSame('Category', $p['category_filter_label']);
    $this->assertSame('field_last_name:ASC', $p['sort_by']);
    // Archaeology Items of Interest: a plain list the live page draws as a grid.
    $news = json_decode(HtmlToLayoutBuilder::viewParams('post_list'), TRUE);
    $p = HtmlToLayoutBuilder::applyD7Shape($news, D7Context::shapeFromOptions(['style_plugin' => 'default', 'pager' => ['type' => 'some', 'options' => ['items_per_page' => '3']]], ['layout' => 'grid', 'image' => TRUE]));
    $this->assertSame('card', $p['view_mode']);
    $this->assertSame('limit', $p['display']);
    $this->assertSame(3, $p['limit']);
    // A titles-only list is Condensed; a fixed block type keeps its display.
    $p = HtmlToLayoutBuilder::applyD7Shape($news, D7Context::shapeFromOptions(['style_plugin' => 'list', 'fields' => ['title' => []]]));
    $this->assertSame('condensed', $p['view_mode']);
    $p = HtmlToLayoutBuilder::applyD7Shape($news, D7Context::shapeFromOptions(['style_plugin' => 'grid']), TRUE);
    $this->assertSame('list_item', $p['view_mode']);
    // A sort the View block doesn't offer for the type is left as it was.
    $p = HtmlToLayoutBuilder::applyD7Shape($news, D7Context::shapeFromOptions(['sorts' => [['field' => 'title', 'order' => 'ASC']]]));
    $this->assertSame('field_publish_date:DESC', $p['sort_by']);
  }

  /**
   * Findings 6 and 10: list markers carry their D7 view.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::markerWithDelta
   */
  public function testMarkerWithDelta(): void {
    $m = HtmlToLayoutBuilder::markerWithDelta('<p>[[spike:post_list:12:card|News|3||]]</p>', 'news-block');
    $this->assertSame('<p>[[spike:post_list:12:card!news-block|News|3||]]</p>', $m);
    $this->assertSame('<p>[[spike:event_list:@future!calendar_list-block_2|Upcoming Events]]</p>', HtmlToLayoutBuilder::markerWithDelta('<p>[[spike:event_list:@future|Upcoming Events]]</p>', 'calendar_list-block_2'));
    $parts = HtmlToLayoutBuilder::splitHtml($m);
    $this->assertSame('list', $parts[0]['type']);
    $this->assertSame('12:card', $parts[0]['filter']);
    $this->assertSame('news-block', $parts[0]['delta']);
  }

  /**
   * Finding 3: jump-link targets the text format keeps, links to match.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::safeAnchorId
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::withSafeFragment
   */
  public function testAnchors(): void {
    $this->assertSame('anchor-2025', HtmlToLayoutBuilder::safeAnchorId('2025'));
    $this->assertSame('albers', HtmlToLayoutBuilder::safeAnchorId('albers'));
    $this->assertSame('anchor-Fall-2026', HtmlToLayoutBuilder::safeAnchorId('Fall 2026'));
    $this->assertSame('#anchor-2025', HtmlToLayoutBuilder::withSafeFragment('#2025'));
    $this->assertSame('/students-alumni#anchor-2025', HtmlToLayoutBuilder::withSafeFragment('/students-alumni#2025'));
    $this->assertSame('https://cbb.yale.edu/x#anchor-2025', HtmlToLayoutBuilder::withSafeFragment('https://cbb.yale.edu/x#2025', 'cbb.yale.edu'));
    // Another site's fragment is theirs.
    $this->assertSame('https://other.yale.edu/x#2025', HtmlToLayoutBuilder::withSafeFragment('https://other.yale.edu/x#2025', 'cbb.yale.edu'));
    $t = self::text('<p>Jump to: <a href="#2025">2025</a>, <a href="#2024">2024</a></p><h3><a name="2025">2025</a></h3><p>Tos Chan</p><p><a name="2024"></a></p><h3>2024</h3><p>x</p><p>See <a name="albers">Albers</a>.</p>');
    $this->assertStringContainsString('<a href="#anchor-2025">2025</a>', $t);
    $this->assertStringContainsString('<h3 id="anchor-2025">2025</h3>', $t);
    $this->assertStringContainsString('<h3 id="anchor-2024">2024</h3>', $t);
    $this->assertStringContainsString('<a id="albers">Albers</a>', $t);
    $this->assertStringNotContainsString('name=', $t);
  }

  /**
   * Findings 12 and 13: links to this site's pages that didn't migrate stay.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::ownDomainLinksRelative
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::unlinkPaths
   */
  public function testLinksKept(): void {
    $html = '<p>To apply, <a href="https://environmentalhumanities.yale.edu/graduate-certificate-checklist">click here</a>.</p>'
      . '<h3><a href="http://www.environmentalhumanities.yale.edu/yale-center-british-art?x=1#top">Yale Center for British Art</a></h3><p><a href="https://other.yale.edu/x">x</a></p>';
    $out = HtmlToLayoutBuilder::ownDomainLinksRelative($html, 'environmentalhumanities.yale.edu', $n);
    $this->assertSame(2, $n);
    $this->assertStringContainsString('<a href="/graduate-certificate-checklist">click here</a>', $out);
    $this->assertStringContainsString('href="/yale-center-british-art?x=1#top"', $out);
    $this->assertStringContainsString('https://other.yale.edu/x', $out);
    // Michael's ruling (Dec 8): a webform link points at the live D7 form
    // (it still works) and is flagged; other old-site links are site links.
    $hits = [];
    [$kept, $k] = HtmlToLayoutBuilder::unlinkPaths($html, ['graduate-certificate-checklist'], 'environmentalhumanities.yale.edu', 'environmentalhumanities.yale.edu', $hits);
    $this->assertSame(1, $k);
    $this->assertStringContainsString('<a href="https://environmentalhumanities.yale.edu/graduate-certificate-checklist">click here</a>', $kept);
    $this->assertSame(['https://environmentalhumanities.yale.edu/graduate-certificate-checklist' => 1], $hits);
    $after = HtmlToLayoutBuilder::ownDomainLinksRelative($kept, 'environmentalhumanities.yale.edu', $n2, ['graduate-certificate-checklist']);
    $this->assertStringContainsString('href="https://environmentalhumanities.yale.edu/graduate-certificate-checklist"', $after);
    $this->assertStringContainsString('href="/yale-center-british-art?x=1#top"', $after);
    $this->assertSame(1, $n2);
    // With no host (keep TRUE) the link stays on the site's own address.
    [$rel] = HtmlToLayoutBuilder::unlinkPaths($html, ['graduate-certificate-checklist'], 'environmentalhumanities.yale.edu', TRUE);
    $this->assertStringContainsString('<a href="/graduate-certificate-checklist">click here</a>', $rel);
  }

  /**
   * Faculty homepage: a pane's title over one linked image is a card.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::paneTile
   */
  public function testPaneTile(): void {
    $html = D7Context::paneTile('<h2><a href="/data"><img alt="" src="/sites/default/files/images/demographics_001-400x300-border.jpg" style="height:300px; width:400px" /></a></h2>', 'Faculty Data');
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame('cards', $parts[0]['type']);
    $this->assertSame('Faculty Data', $parts[0]['cards'][0]['heading']);
    $this->assertSame('/data', $parts[0]['cards'][0]['href']);
    $this->assertSame('/sites/default/files/images/demographics_001-400x300-border.jpg', $parts[0]['cards'][0]['img']['src']);
    // Text beside the image, no title, or no link: not a tile.
    $this->assertNull(D7Context::paneTile('<p><a href="/data"><img src="/a.jpg"></a> See the data.</p>', 'Faculty Data'));
    $this->assertNull(D7Context::paneTile('<p><a href="/data"><img src="/a.jpg"></a></p>', ''));
    $this->assertNull(D7Context::paneTile('<p><img src="/a.jpg"></p>', 'Faculty Data'));
  }

  /**
   * Round 4 (Archaeology /people): a page-only block's title and place.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::shownBlockTitle
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::blockAboveMain
   */
  public function testPathBlockTitleAndPlace(): void {
    // D7 shows no title when the block title is empty or <none>; the admin
    // description ("Faculty intro") is never shown.
    $this->assertSame('', D7Context::shownBlockTitle(''));
    $this->assertSame('', D7Context::shownBlockTitle('<none>'));
    $this->assertSame('Other Calendars', D7Context::shownBlockTitle(' Other Calendars '));
    // Content region above the main block (weight -65 < -64): above the list.
    $this->assertTrue(D7Context::blockAboveMain('content', -65, -64));
    $this->assertFalse(D7Context::blockAboveMain('content', -10, -64));
    $this->assertTrue(D7Context::blockAboveMain('preface_first', 5, -64));
    $this->assertFalse(D7Context::blockAboveMain('sidebar_second', 1, -64));
    $this->assertFalse(D7Context::blockAboveMain('postscript_first', -99, -64));
    $this->assertFalse(D7Context::blockAboveMain('content', -65, NULL));
  }

}
