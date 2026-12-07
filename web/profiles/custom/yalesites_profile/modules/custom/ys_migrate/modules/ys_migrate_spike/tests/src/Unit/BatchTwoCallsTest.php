<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from Michael's batch-2 calls board (2026-10-29).
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class BatchTwoCallsTest extends UnitTestCase {

  /**
   * Hebrew's 17 news posts, D7 order: the 6 newest and 2 old ones have images.
   */
  private static function hebrewNews(): array {
    $images = [1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 0];
    $items = [];
    foreach ($images as $i => $image) {
      // Shuffled on purpose: the helper sorts.
      $items[($i * 7) % 17] = ['sticky' => FALSE, 'sort' => sprintf('2025-%02d-01|%012d', 17 - $i, 1000 - $i), 'image' => (bool) $image];
    }
    ksort($items);
    return array_values($items);
  }

  /**
   * Hebrew /news: 8 of 17 have images, but D7's first page was full of them.
   *
   * @covers ::firstPageImageShare
   */
  public function testFirstPageWithImagesKeepsThem(): void {
    $this->assertGreaterThanOrEqual(0.5, HtmlToLayoutBuilder::firstPageImageShare(self::hebrewNews(), 10));
    $this->assertEqualsWithDelta(6 / 7, HtmlToLayoutBuilder::firstPageImageShare(self::hebrewNews(), 7), 0.001);
  }

  /**
   * A list whose newest items have no image still turns them off.
   *
   * @covers ::firstPageImageShare
   */
  public function testFirstPageWithoutImagesTurnsThemOff(): void {
    $items = array_map(static fn($i) => ['sticky' => FALSE, 'sort' => sprintf('2025-01-%02d', $i), 'image' => $i <= 8], range(1, 20));
    // 8 of 20 overall, none of the 10 newest.
    $this->assertSame(0.0, HtmlToLayoutBuilder::firstPageImageShare($items, 10));
    // Upcoming events read soonest first: the 8 earliest have images.
    $this->assertSame(0.8, HtmlToLayoutBuilder::firstPageImageShare($items, 10, FALSE));
  }

  /**
   * Sticky items lead D7's first page, whatever their date.
   *
   * @covers ::firstPageImageShare
   */
  public function testStickyItemsLeadTheFirstPage(): void {
    $items = [
      ['sticky' => FALSE, 'sort' => '2025-03-01', 'image' => TRUE],
      ['sticky' => TRUE, 'sort' => '2019-01-01', 'image' => FALSE],
      ['sticky' => TRUE, 'sort' => '2018-01-01', 'image' => FALSE],
    ];
    $this->assertSame(0.0, HtmlToLayoutBuilder::firstPageImageShare($items, 2));
    $this->assertSame(1.0, HtmlToLayoutBuilder::firstPageImageShare([], 10));
  }

  /**
   * Yale-Smithsonian's homepage block: Yale's logo and the Smithsonian's.
   *
   * @covers ::footerLogos
   */
  public function testHomepagePartnerLogoGoesToTheFooter(): void {
    $html = '<hr /> <p><a href="http://www.yale.edu"><img alt="yale logo" src="/sites/default/files/images/yaleuniv-blue.png" style="width:150px; height:60px; float:left" width="150" height="60" /></a> '
      . '<a href="http://www.si.edu"><img alt="smithsonian logo" src="/sites/default/files/images/SI%20logo_75.png" style="width:75px; height:75px; float:right" width="75" height="75" /></a></p>';
    $found = HtmlToLayoutBuilder::footerLogos($html, 'yale-smithsonian.yale.edu');
    $this->assertSame([['src' => '/sites/default/files/images/SI%20logo_75.png', 'alt' => 'smithsonian logo', 'url' => 'http://www.si.edu']], $found['logos']);
    $this->assertSame(1, $found['yale']);
    $this->assertSame('', $found['html']);
    // An unnamed small image linking to an outside org counts too; the rest of
    // the body stays.
    $found = HtmlToLayoutBuilder::footerLogos('<p>Welcome.</p><p><a href="https://www.si.edu"><img src="/files/si.png" width="90" height="90" alt="Smithsonian"></a></p>', 'x.yale.edu');
    $this->assertCount(1, $found['logos']);
    $this->assertStringContainsString('Welcome.', $found['html']);
    $this->assertStringNotContainsString('si.png', $found['html']);
  }

  /**
   * A logo beside text, a photo, or a small image linking inside stays put.
   *
   * @covers ::footerLogos
   */
  public function testImagesThatAreNotLoneLogosStay(): void {
    $cases = [
      '<p><img src="/files/partner-logo.png" alt="Partner logo"> Our partner since 2010.</p>',
      '<p><a href="https://www.si.edu"><img src="/files/field-trip.jpg" width="800" height="500" alt="Students at the museum"></a></p>',
      '<p><a href="/about"><img src="/files/icon.png" width="60" height="60" alt="About"></a></p>',
      '<p>No images here.</p>',
    ];
    foreach ($cases as $html) {
      $found = HtmlToLayoutBuilder::footerLogos($html, 'x.yale.edu');
      $this->assertSame([], $found['logos'], $html);
      $this->assertSame(0, $found['yale'], $html);
      $this->assertSame($html, $found['html']);
    }
  }

  /**
   * A long footer: contact details stay as text, link lists become columns.
   *
   * @covers ::footerSplit
   */
  public function testLongFooterSplitsIntoContactAndLinkColumns(): void {
    $html = '<p><strong>Mail:</strong><br>Department of Ecology &amp; Evolutionary Biology<br>P. O. Box 208106<br>New Haven, CT 06520-8106</p>'
      . '<p><strong>Phone:</strong> (203) 432-6138</p><p><strong>Email:</strong> <a href="mailto:eeb@yale.edu">eeb@yale.edu</a></p>'
      . '<h3>Resources</h3><ul><li><a href="/handbook">Handbook</a></li><li><a href="https://registrar.yale.edu">Registrar</a></li><li><a href="/forms">Forms</a></li></ul>'
      . '<p><strong>Quick links:</strong><br><a href="/people">People</a><br><a href="/news">News</a></p>';
    $split = HtmlToLayoutBuilder::footerSplit($html);
    $this->assertSame([
      [
        'heading' => 'Resources',
        'links' => [
        ['link_url' => '/handbook', 'link_title' => 'Handbook'],
        ['link_url' => 'https://registrar.yale.edu', 'link_title' => 'Registrar'],
        ['link_url' => '/forms', 'link_title' => 'Forms'],
        ],
      ],
      [
        'heading' => 'Quick links',
        'links' => [
        ['link_url' => '/people', 'link_title' => 'People'],
        ['link_url' => '/news', 'link_title' => 'News'],
        ],
      ],
    ], $split['columns']);
    $this->assertStringContainsString('New Haven, CT 06520-8106', $split['text']);
    $this->assertStringContainsString('mailto:eeb@yale.edu', $split['text']);
    $this->assertStringNotContainsString('Resources', $split['text']);
    $this->assertStringNotContainsString('/people', $split['text']);
    // Only the free columns are filled; the next list stays in the text.
    $one = HtmlToLayoutBuilder::footerSplit($html, 1);
    $this->assertCount(1, $one['columns']);
    $this->assertStringContainsString('/people', $one['text']);
  }

  /**
   * Contact-only footers, email lists and lists too long for a column stay.
   *
   * @covers ::footerSplit
   */
  public function testFooterTextWithoutColumnListsStays(): void {
    $cases = [
      // EEB's footer text as it migrates today: contact details only.
      '<p>Mail: P.O. Box 208106 New Haven, CT 06520-8106 | (203) 432-3837<br />Location: OML, 165 Prospect St.</p><h2>Contact Us</h2><p><strong>Phone:</strong> (203) 432-6138</p><p><strong>Email:</strong> <a href="mailto:eebbusiness@yale.edu">eebbusiness@yale.edu</a></p>',
      '<h3>Staff</h3><ul><li><a href="mailto:a@yale.edu">a@yale.edu</a></li><li><a href="mailto:b@yale.edu">b@yale.edu</a></li></ul>',
      '<ul>' . str_repeat('<li><a href="/x">X</a></li>', 5) . '</ul>',
      '<p>Read <a href="/a">our story</a> and <a href="/b">our plan</a> for the year ahead.</p>',
    ];
    foreach ($cases as $html) {
      $this->assertSame(['text' => $html, 'columns' => []], HtmlToLayoutBuilder::footerSplit($html), $html);
    }
    $this->assertSame([], HtmlToLayoutBuilder::footerSplit('<ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li></ul>', 0)['columns']);
  }

  /**
   * Hebrew and Yale-Smithsonian /calendar: upcoming, then a short past list.
   *
   * @covers ::calendarViewParams
   */
  public function testCalendarLandingPageIsUpcomingThenPastEvents(): void {
    [$upcoming, $past] = array_map(static fn($p) => json_decode($p, TRUE), HtmlToLayoutBuilder::calendarViewParams());
    $this->assertSame(['event'], $upcoming['filters']['types']);
    $this->assertSame('future', $upcoming['filters']['event_time_period']);
    $this->assertSame('field_event_date:ASC', $upcoming['sort_by']);
    $this->assertSame('pager', $upcoming['display']);
    $this->assertSame(['event'], $past['filters']['types']);
    $this->assertSame('past', $past['filters']['event_time_period']);
    $this->assertSame('field_event_date:DESC', $past['sort_by']);
    $this->assertSame('pager', $past['display']);
    $this->assertSame(5, $past['limit']);
    $this->assertSame(3, json_decode(HtmlToLayoutBuilder::calendarViewParams(3)[1], TRUE)['limit']);
  }

  /**
   * Other event lists keep their own period, sort and display.
   *
   * @covers ::viewParams
   */
  public function testOtherEventListsAreNotCalendarPages(): void {
    $homepage = json_decode(HtmlToLayoutBuilder::viewParams('event_list', '', '', 'future', 3), TRUE);
    $this->assertSame('limit', $homepage['display']);
    $this->assertSame(3, $homepage['limit']);
    // Upcoming lists sort soonest first, so the limit shows the next 3.
    $this->assertSame('field_event_date:ASC', $homepage['sort_by']);
    $all = json_decode(HtmlToLayoutBuilder::viewParams('event_list', '', '', 'all'), TRUE);
    $this->assertSame('field_event_date:DESC', $all['sort_by']);
    $this->assertSame('all', $all['filters']['event_time_period']);
    $this->assertSame(10, $all['limit']);
  }

  /**
   * A page that is an intro and a list of titled PDFs becomes Resources.
   *
   * @covers ::documentListPlan
   */
  public function testDocumentListPageBecomesResources(): void {
    $html = '<p>Forms for current students.</p><ul>'
      . '<li><a href="/sites/default/files/files/Petition%20Form.pdf">Petition form</a></li>'
      . '<li><a href="/sites/default/files/files/leave.docx">Leave of absence request</a> (Word)</li>'
      . '<li><a href="/sites/default/files/files/budget.xlsx">Travel budget template</a></li>'
      . '<li><a href="/sites/default/files/files/orientation.pptx">Orientation slides</a></li>'
      . '<li><a href="https://registrar.yale.edu/forms">Registrar forms</a></li>'
      . '</ul><p>Questions? <a href="mailto:dgs@yale.edu">Email the DGS</a>.</p>';
    $plan = HtmlToLayoutBuilder::documentListPlan($html);
    $this->assertSame('documents', $plan['kind']);
    $titles = [
      'Petition form',
      'Leave of absence request',
      'Travel budget template',
      'Orientation slides',
      'Registrar forms',
    ];
    $this->assertSame($titles, array_column($plan['entries'], 'title'));
    $this->assertSame('/sites/default/files/files/Petition%20Form.pdf', $plan['entries'][0]['href']);
    $this->assertSame('https://registrar.yale.edu/forms', $plan['entries'][4]['href']);
    $this->assertStringContainsString('(Word)', $plan['entries'][1]['html']);
    $this->assertSame([], $plan['misses']);
    // The intro and the closing line stay; the list is the marker.
    $this->assertSame('<p>Forms for current students.</p><p>[[spike:documents]]</p><p>Questions? <a href="mailto:dgs@yale.edu">Email the DGS</a>.</p>', $plan['html']);
  }

  /**
   * Paragraph lines work too; a line that isn't one link stays as text.
   *
   * @covers ::documentListPlan
   */
  public function testDocumentParagraphLinesBecomeResources(): void {
    $html = '<div><h2>Sample syllabi</h2>'
      . '<p>Josh Scharff, <a href="/sites/default/files/files/riddle.pdf">Who am I?</a></p><p>&nbsp;</p>'
      . '<p>Marcelle Friedman, <a href="/sites/default/files/files/both-sides.pdf">Both Sides Now</a></p>'
      . '<p><a href="/sites/default/files/files/israyalie.pdf">The IsraYalie newspaper</a>, year-end project</p>'
      . '<p>David Kahan, <a href="/sites/default/files/files/journal.pdf">Final Journal</a></p>'
      . '<p>Nancy, Poem: <a href="/sites/default/files/files/typed.pdf">typed</a>, <a href="/sites/default/files/files/hand.pdf">handwritten</a></p>'
      . '</div>';
    $plan = HtmlToLayoutBuilder::documentListPlan($html);
    $this->assertSame(['Who am I?', 'Both Sides Now', 'The IsraYalie newspaper', 'Final Journal'], array_column($plan['entries'], 'title'));
    $this->assertSame(['Nancy, Poem: typed, handwritten'], $plan['misses']);
    $this->assertStringStartsWith('<div><h2>Sample syllabi</h2><p>[[spike:documents]]</p><p>Nancy, Poem:', $plan['html']);
    $this->assertStringNotContainsString('riddle.pdf', $plan['html']);
  }

  /**
   * Pages that are not mainly one list of documents stay as they are.
   *
   * @covers ::documentListPlan
   */
  public function testPagesThatAreNotDocumentListsStay(): void {
    $pdf = static fn(int $i): string => '<li><a href="/sites/default/files/files/doc' . $i . '.pdf">Document ' . $i . '</a></li>';
    $cases = [
      // Hebrew /samples-student-work as D7 has it: course headings, videos
      // and two-link lines between short runs of documents.
      '<div><h3>HEBR 1100</h3><p>Josh Scharff, <a href="/sites/default/files/files/a.pdf">Who am I?</a></p>'
      . '<p>Laura Wagner:</p><div><video controls><source src="https://hebrew.yale.edu/sites/default/files/videos/a.mp4"></video></div><hr />'
      . '<h3>HEBR 1300</h3><p>Johanna Press, <a href="/sites/default/files/files/b.pdf">A Touch Away</a> and <a href="/sites/default/files/files/c.pdf">Fauda</a></p>'
      . '<p>Becca and Judah, <a href="/sites/default/files/files/Return%20Story.jpg">Return Story</a></p>'
      . '<p>Gabi, Jocelyn and Dalia, <a href="/sites/default/files/files/ARDC.jpg">African Refugee Development Center</a></p><hr />'
      . '<h3>HEBR 1400</h3><p>Anonymous, <a href="/sites/default/files/files/YOU.pdf">YOU</a></p>'
      . '<p>Bill Drexel, <a href="/sites/default/files/files/g.pdf">Grammar Practice</a></p>'
      . '<p>David Kahan, <a href="/sites/default/files/files/j.pdf">Final Journal</a></p></div>',
      // A list of web links (a links page, not documents).
      '<ul><li><a href="https://yale.edu">Yale</a></li><li><a href="https://library.yale.edu">Library</a></li><li><a href="https://registrar.yale.edu">Registrar</a></li><li><a href="https://its.yale.edu">ITS</a></li></ul>',
      // Too few documents.
      '<p>Our handbook:</p><ul>' . $pdf(1) . $pdf(2) . $pdf(3) . '</ul>',
      // Two document lists under headings: one View can't keep the groups.
      '<h2>Fall</h2><ul>' . $pdf(1) . $pdf(2) . $pdf(3) . $pdf(4) . '</ul><h2>Spring</h2><ul>' . $pdf(5) . $pdf(6) . $pdf(7) . $pdf(8) . '</ul>',
      // Documents are under 70% of the page's links.
      '<ul>' . $pdf(1) . $pdf(2) . $pdf(3) . $pdf(4) . '</ul><p>See <a href="/a">a</a>, <a href="/b">b</a>, <a href="/c">c</a> and <a href="/d">d</a>.</p>',
      // Items that are prose with a link, not titled documents.
      '<ul>' . str_repeat('<li>In 2019 the committee met four times and agreed on a long list of changes to the program, which are summarized in <a href="/sites/default/files/files/m.pdf">the minutes</a> for the year.</li>', 4) . '</ul>',
    ];
    foreach ($cases as $html) {
      $this->assertNull(HtmlToLayoutBuilder::documentListPlan($html), $html);
    }
  }

  /**
   * YIBS /hutchinson-fellows as D7 has it: a mentor under several clusters.
   */
  private static function hutchinsonBody(): string {
    $person = static fn(string $name, string $title): string => '<table><tr><td><img alt="" src="/sites/default/files/images/x.png"></td><td><p><strong>' . $name . '</strong></p><p><em>' . $title . '</em></p></td></tr></table>';
    return '<p>The Hutchinson Environmental Program supports postdoctoral fellows.</p><h2>2025 - 2027 Research Clusters</h2><dl class="ckeditor-accordion">'
      . '<dt>Cluster VII - Infectious diseases</dt><dd><p>Health and climate.</p><h3><strong>Affiliated Faculty</strong></h3>'
      . $person('Vanessa Ezenwa', 'Professor') . $person('Eli Fenichel', 'Professor') . '</dd>'
      . '<dt>Cluster VIII - Marine coastal ecosystems</dt><dd><p>Oceans.</p>' . $person('Martha Mu<span>&ntilde;</span>oz', 'Assistant Professor') . '</dd></dl>'
      . '<h2>2024 - 2026 Research Clusters</h2><dl class="ckeditor-accordion">'
      . '<dt>Cluster II - Trophic Ecology of African Savannas&nbsp;</dt><dd><p>Savannas.</p>' . $person('Vanessa&nbsp;Ezenwa', 'Professor') . $person('Carla Staver', 'Associate Director') . '</dd></dl>'
      . '<h2>Meet our current Hutchinson Postdoctoral Associates</h2>';
  }

  /**
   * Hutchinson fellows: each cluster's people, a person in several clusters.
   *
   * @covers ::accordionClusters
   */
  public function testAccordionClustersListTheirPeople(): void {
    $entries = HtmlToLayoutBuilder::mergePeople([
      ['name' => 'Vanessa Ezenwa'], ['name' => 'Eli Fenichel'], ['name' => 'Martha Muñoz'],
      ['name' => 'Vanessa Ezenwa'], ['name' => 'Carla Staver'],
    ]);
    $clusters = HtmlToLayoutBuilder::accordionClusters(self::hutchinsonBody(), $entries);
    $this->assertSame([
      'Cluster VII - Infectious diseases' => [0, 1],
      'Cluster VIII - Marine coastal ecosystems' => [2],
      'Cluster II - Trophic Ecology of African Savannas' => [0, 3],
    ], $clusters);
  }

  /**
   * Not an accordion people page: no clusters, so one directory as before.
   *
   * @covers ::accordionClusters
   */
  public function testNoClustersWithoutAnAccordionOfPeople(): void {
    $entries = [['name' => 'Vanessa Ezenwa'], ['name' => 'Carla Staver']];
    // No accordion at all.
    $this->assertSame([], HtmlToLayoutBuilder::accordionClusters('<p><strong>Vanessa Ezenwa</strong></p><p><strong>Carla Staver</strong></p>', $entries));
    // One cluster only.
    $this->assertSame([], HtmlToLayoutBuilder::accordionClusters('<dl><dt>Cluster I</dt><dd><p>Vanessa Ezenwa</p><p>Carla Staver</p></dd></dl>', $entries));
    // Someone on the list is in no cluster.
    $this->assertSame([], HtmlToLayoutBuilder::accordionClusters('<dl><dt>Cluster I</dt><dd><p>Vanessa Ezenwa</p></dd><dt>Cluster II</dt><dd><p>Vanessa Ezenwa</p></dd></dl><p>Carla Staver</p>', $entries));
    // A name inside a longer name is not that person.
    $this->assertSame([], HtmlToLayoutBuilder::accordionClusters('<dl><dt>A</dt><dd><p>Carla Staverson</p><p>Vanessa Ezenwa</p></dd><dt>B</dt><dd><p>Vanessa Ezenwa</p></dd></dl>', $entries));
  }

  /**
   * Each cluster's View goes at the end of its own section.
   *
   * @covers ::withClusterMarkers
   */
  public function testClusterViewsSitUnderTheirHeadings(): void {
    // The page text as the list plan leaves it: accordion titles as h3s.
    $html = '<h2>2025 - 2027 Research Clusters</h2><h3>Cluster VII - Infectious diseases</h3><p>Health and climate.</p>'
      . '<h3>Cluster VIII - Marine coastal ecosystems</h3><p>Oceans.</p><h3><strong>Affiliated&nbsp;Faculty</strong></h3>'
      . '<h2>2024 - 2026 Research Clusters</h2><h3>Cluster II - Trophic Ecology of African Savannas&nbsp;</h3><p>Savannas.</p>';
    $out = HtmlToLayoutBuilder::withClusterMarkers($html, [
      'Cluster VII - Infectious diseases' => '[A]',
      'Cluster VIII - Marine coastal ecosystems' => '[B]',
      'Cluster II - Trophic Ecology of African Savannas' => '[C]',
    ]);
    $this->assertSame('<h2>2025 - 2027 Research Clusters</h2><h3>Cluster VII - Infectious diseases</h3><p>Health and climate.</p>[A]'
      . '<h3>Cluster VIII - Marine coastal ecosystems</h3><p>Oceans.</p><h3><strong>Affiliated&nbsp;Faculty</strong></h3>[B]'
      . '<h2>2024 - 2026 Research Clusters</h2><h3>Cluster II - Trophic Ecology of African Savannas&nbsp;</h3><p>Savannas.</p>[C]', $out);
    // After the last panel, the heading that followed the D7 accordion ends it.
    $this->assertSame(['2024 - 2026 Research Clusters', 'Meet our current Hutchinson Postdoctoral Associates'], HtmlToLayoutBuilder::accordionEnds(self::hutchinsonBody() . '<p>x</p>'));
    $tail = '<h3>Cluster II</h3><p>Savannas.</p><h3><a href="/fellows"><strong>Meet our current Hutchinson Postdoctoral&nbsp;Associates</strong></a></h3>';
    $this->assertSame('<h3>Cluster II</h3><p>Savannas.</p>[C]' . substr($tail, 35), HtmlToLayoutBuilder::withClusterMarkers($tail, ['Cluster II' => '[C]'], ['Meet our current Hutchinson Postdoctoral Associates']));
    // A cluster whose heading isn't on the page: no per-cluster Views.
    $this->assertNull(HtmlToLayoutBuilder::withClusterMarkers($html, ['Cluster VII - Infectious diseases' => '[A]', 'Cluster IX - Missing' => '[X]']));
  }

  /**
   * History /welcome-dus as D7 has it (letter text shortened).
   */
  private static function welcomeDus(string $name = '<h2><span>Anne Eller</span></h2>', string $photo = '<p><img alt="" src="/sites/default/files/images/Screenshot%202026-07-24%20100349.png" /></p>'): string {
    $letter = '<div><span>I hope you&rsquo;re excited for the semester. There couldn&#39;t be a better time to ask big questions about the past. This fall, we have new professors bringing their brilliance to the department and new courses to offer. Our brilliant majors are also beginning new projects, and a new journal welcomes submissions from all Yale undergraduates. Finally, are you on track with your planned progress for courses? Please let me know if you have any questions.</span></div>';
    return $name . "\n" . $photo . "\n" . '<div><em>Office Hours: </em>Tuesday, 11:15am-1:00pm | HQ 244</div>'
      . '<div>&nbsp;</div><div><span>Greetings History Majors,</span></div><div>&nbsp;</div>' . $letter
      . '<div>&nbsp;</div><div><span>AE</span></div><p style="margin:0in"><img alt="" src="/sites/default/files/images/Screenshot%202026-08-11%20104257.png" /></p>';
  }

  /**
   * A one-person letter: the name and photo become the reference card spot.
   *
   * @covers ::letterPerson
   */
  public function testLetterPersonIsFound(): void {
    $person = HtmlToLayoutBuilder::letterPerson(self::welcomeDus());
    $this->assertSame('Anne Eller', $person['name']);
    $this->assertNull($person['email']);
    $this->assertStringStartsWith('<p>[[spike:person]]</p>', $person['html']);
    $this->assertStringNotContainsString('Anne Eller', $person['html']);
    $this->assertStringNotContainsString('100349.png', $person['html']);
    // The letter, its office hours line and its closing image stay.
    $this->assertStringContainsString('Greetings History Majors', $person['html']);
    $this->assertStringContainsString('Office Hours', $person['html']);
    $this->assertStringContainsString('104257.png', $person['html']);
    // Photo first, then a bold name line with an email.
    $bold = HtmlToLayoutBuilder::letterPerson(self::welcomeDus('<p><strong><a href="mailto:anne.eller@yale.edu">Anne Eller</a></strong></p>', '<p><img src="/a.png" alt=""></p>'));
    $this->assertSame('anne.eller@yale.edu', $bold['email']);
    $two = HtmlToLayoutBuilder::letterPerson('<p><img src="/a.png" alt=""></p>' . "\n" . '<h3>Anne Eller</h3>' . self::welcomeDus('', ''));
    $this->assertSame('Anne Eller', $two['name']);
    $this->assertStringStartsWith('<p>[[spike:person]]</p>', $two['html']);
  }

  /**
   * Pages that aren't a one-person letter stay as they are.
   *
   * @covers ::letterPerson
   */
  public function testNotALetterPersonStays(): void {
    $cases = [
      // No photo by the name.
      self::welcomeDus('<h2>Anne Eller</h2>', '<p>Director of Undergraduate Studies</p>'),
      // Two people with photos (a staff page, not a letter).
      self::welcomeDus('<h2>Anne Eller</h2>', '<p><img src="/a.png" alt=""></p><h2>Dana Lee</h2><p><img src="/b.png" alt=""></p>'),
      // A heading that isn't a name.
      self::welcomeDus('<h2>Welcome from the Director of Undergraduate Studies, 2026</h2>'),
      // A name line that is a sentence, not a bold or heading name.
      self::welcomeDus('<p>Anne Eller</p>'),
      // A name and photo with no letter around them.
      '<h2>Anne Eller</h2><p><img src="/a.png" alt=""></p><p>Office hours on Tuesdays.</p>',
    ];
    foreach ($cases as $html) {
      $this->assertNull(HtmlToLayoutBuilder::letterPerson($html), $html);
    }
  }

  /**
   * Yale College Science's homepage block as D7 has it (shortened).
   */
  private static function scienceHomepage(): string {
    return '<h2>News and course offerings</h2><h4><strong>2026-2027 APPLICATION DATES &amp; EVENTS</strong></h4>' . "\n"
      . '<p><strong><a href="https://science.yalecollege.yale.edu/stars-i">STARS I AY Program</a></strong><span> Application to open June 5, 2026.&nbsp; Application deadline: Friday, July 10, 2026, 5:00pm</span></p>' . "\n"
      . '<p><strong><a href="https://science.yalecollege.yale.edu/tetelman">Tetelman Fellowship</a>&nbsp;</strong>Application&nbsp;<span>Deadline:</span><strong><span>&nbsp; Thursday, February 11, 2027, 11:00pm</span></strong></p>' . "\n"
      . '<p><strong>INFORMATION SESSIONS&nbsp;</strong><span>*</span><span>Zoom link for all:</span> <strong><a href="https://yale.zoom.us/j/95631619283">https://yale.zoom.us/j/95631619283</a></strong></p>' . "\n"
      . '<p><strong>STEM Summer Fellowships Information Session, </strong><span>Friday, October 2, 2026, 4:00-5:00pm</span><span>&nbsp;</span></p>' . "\n"
      . '<p><strong>STEM Summer Fellowships Information Session:&nbsp; How to Find a Research Lab</strong>,<strong> </strong>Tuesday, October 13, 2026, 8:00-9:00pm</p>' . "\n"
      . '<p><strong>STEM Fellowships Information Session:&nbsp; How to Write a Research Proposal</strong><span>, Monday, December 7, 2026, 11:00-1:00pm in <a href="/hq">HQ 276</a>, bring a draft</span></p>' . "\n"
      . '<p><span>Beginning <strong>Wednesday, October 7, 2026</strong>, <strong>&ldquo;Talk STEM&rdquo;</strong> will be held the <strong>first Wednesday of each month</strong> from <strong>12:00-1:00pm</strong>.</span></p>' . "\n"
      . '<p>&nbsp;</p>';
  }

  /**
   * Science homepage: the dated information sessions become events.
   *
   * @covers ::homepageEventPlan
   */
  public function testHomepageInformationSessionsBecomeEvents(): void {
    $plan = HtmlToLayoutBuilder::homepageEventPlan(self::scienceHomepage());
    $this->assertSame([
      'STEM Summer Fellowships Information Session',
      'STEM Summer Fellowships Information Session: How to Find a Research Lab',
      'STEM Fellowships Information Session: How to Write a Research Proposal',
    ], array_column($plan['entries'], 'title'));
    $zone = new \DateTimeZone('America/New_York');
    $at = static fn(string $t): int => (new \DateTime($t, $zone))->getTimestamp();
    $this->assertSame([$at('2026-10-02 16:00'), $at('2026-10-02 17:00')], [$plan['entries'][0]['start'], $plan['entries'][0]['end']]);
    $this->assertSame([$at('2026-10-13 20:00'), $at('2026-10-13 21:00')], [$plan['entries'][1]['start'], $plan['entries'][1]['end']]);
    // 11:00-1:00pm starts in the morning.
    $this->assertSame([$at('2026-12-07 11:00'), $at('2026-12-07 13:00')], [$plan['entries'][2]['start'], $plan['entries'][2]['end']]);
    $this->assertSame(['', '', '/hq'], array_column($plan['entries'], 'href'));
    $this->assertSame(['', '', 'in HQ 276, bring a draft'], array_column($plan['entries'], 'description'));
    // Deadlines, the Zoom lead-in and the monthly talk stay as text; the
    // sessions are one marker where the first one was.
    $this->assertStringContainsString('Tetelman Fellowship', $plan['html']);
    $this->assertStringContainsString('Zoom link for all', $plan['html']);
    $this->assertStringContainsString('Talk STEM', $plan['html']);
    $this->assertStringNotContainsString('How to Find a Research Lab', $plan['html']);
    $this->assertSame(1, substr_count($plan['html'], '<p>[[spike:events]]</p>'));
    $this->assertLessThan(strpos($plan['html'], 'Talk STEM'), strpos($plan['html'], '[[spike:events]]'));
    $this->assertGreaterThan(strpos($plan['html'], 'Zoom link'), strpos($plan['html'], '[[spike:events]]'));
    $this->assertSame(self::scienceHomepage(), $plan['original']);
  }

  /**
   * Dated lines that aren't a run of events stay as they are.
   *
   * @covers ::homepageEventPlan
   */
  public function testHomepageLinesThatAreNotEventsStay(): void {
    $session = static fn(string $title, string $date): string => '<p><strong>' . $title . '</strong>, ' . $date . '</p>';
    $cases = [
      // Deadlines, one date and time each.
      '<p><strong><a href="/a">Tetelman Fellowship</a></strong> Application Deadline: Thursday, February 11, 2027, 11:00pm</p>'
      . '<p><strong><a href="/b">Dean\'s Fellowship</a></strong> Application Deadline: Thursday, February 18, 2027, 11:00pm</p>'
      . '<p><strong><a href="/c">First-Year Fellowship</a></strong> Application Deadline: Wednesday, March 3, 2027, 11:00pm</p>',
      // Only two sessions.
      $session('Info session', 'Friday, October 2, 2026, 4:00-5:00pm') . $session('Q&amp;A', 'Thursday, November 5, 2026, 7:00-8:00pm'),
      // No time span: a news line with a date.
      $session('Grant awarded', 'October 2, 2026') . $session('Lab opens', 'October 9, 2026') . $session('Award', 'October 12, 2026'),
      // The date isn't after a title (prose).
      str_repeat('<p>On Friday, October 2, 2026, 4:00-5:00pm we met in <strong>HQ</strong>.</p>', 3),
      // Two dates in one line.
      str_repeat($session('Info session', 'Friday, October 2, 2026, 4:00-5:00pm or Friday, October 9, 2026, 4:00-5:00pm'), 3),
      // Two runs: which one is the events list is a person's call.
      str_repeat($session('Info session', 'Friday, October 2, 2026, 4:00-5:00pm'), 3) . '<h3>Spring</h3>' . str_repeat($session('Info session', 'Friday, March 2, 2027, 4:00-5:00pm'), 3),
    ];
    foreach ($cases as $html) {
      $this->assertNull(HtmlToLayoutBuilder::homepageEventPlan($html), $html);
    }
  }

}
