<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\BlockGaps;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * The 7 block gap rules Michael ruled on (block gaps board, 2026-12-19).
 *
 * Yalesites-org/d7-migration#12. One fixture per rule, plus one for the
 * main false positive of each.
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\BlockGaps
 */
class BlockGapRulesTest extends UnitTestCase {

  /**
   * Types of the parts splitHtml() makes.
   */
  private static function types(string $html, string $title = ''): array {
    return array_column(HtmlToLayoutBuilder::splitHtml($html, 'd7', $title), 'type');
  }

  /**
   * Block-gap-divider: typed dashes, a border line and a line image.
   *
   * @covers ::drawnLines
   * @covers ::dashLine
   * @covers ::borderLine
   * @covers ::lineImage
   */
  public function testTypedLinesBecomeDividers(): void {
    // cie.research: a row of dashes between sections.
    $this->assertSame(['text', 'divider', 'text'], self::types('<p>Part one.</p><p>----------------------------</p><p>Part two.</p>'));
    $this->assertSame(['text', 'divider', 'text'], self::types('<p>One.</p><p>_ _ _ _ _ _ _ _</p><p>Two.</p>'));
    // An empty box with a line on one edge.
    $this->assertSame(['text', 'divider', 'text'], self::types('<p>One.</p><div style="border-bottom: 1px solid #ccc;">&nbsp;</div><p>Two.</p>'));
    // The rbc cataloging manual: the line ends a paragraph after a break.
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Record the date; cf. LCRI 1.4F5<br />  __________________________</p><p>Separate records</p>');
    $this->assertSame(['text', 'divider', 'text'], array_column($parts, 'type'));
    $this->assertSame('<p>Record the date; cf. LCRI 1.4F5</p>', $parts[0]['html']);
    $this->assertSame(['text', 'divider', 'text'], self::types('<p>Above<br>-----------<br>Below</p>'));
    // A line image.
    $this->assertSame(['text', 'divider', 'text'], self::types('<p>One.</p><p><img src="/sites/default/files/images/line-gray.png" width="600" height="2"></p><p>Two.</p>'));
  }

  /**
   * Dashes inside a sentence, a bordered box with text and a photo stay.
   *
   * @covers ::drawnLines
   */
  public function testDashesInTextAndBoxesStay(): void {
    $this->assertSame(['text'], self::types('<p>Signature: ____________________</p><p>Pages 10--15 -- see below.</p>'));
    $this->assertSame(['text'], self::types('<div style="border-bottom:1px solid #ccc"><p>A boxed note with words.</p></div>'));
    $this->assertSame(['text'], self::types('<p>---</p><p>Three dashes is not a line.</p>'));
    // A fill-in blank inside a sentence stays.
    $this->assertSame(['text'], self::types('<p>Name: <span>__________</span> Date: ______</p>'));
    // A photo whose name has "line" in it, drawn photo sized.
    $this->assertNotContains('divider', self::types('<p><img src="/files/timeline-2019.jpg" width="600" height="400"></p>'));
    $this->assertNotContains('divider', self::types('<p><img src="/files/hr-staff.jpg" width="300" height="200"></p>'));
  }

  /**
   * Block-gap-accordion: a question run on an FAQ page is an Accordion.
   *
   * @covers ::faqPage
   * @covers ::apply
   */
  public function testFaqPageQuestionsBecomeAnAccordion(): void {
    $qa = '<h3>When is the deadline?</h3><p>February 3.</p><h3>Is it in person?</h3><p>No.</p><h3>How do I apply?</h3><p>Online.</p>';
    $this->assertSame(['accordion'], self::types($qa, 'FERPA FAQ'));
    $this->assertSame(['accordion'], self::types($qa, 'Frequently Asked Questions'));
    // A page titled for its subject whose own heading names it an FAQ.
    $this->assertSame(['text', 'accordion'], self::types('<h2>Frequently Asked Questions</h2>' . $qa, 'Admissions'));
    $this->assertTrue(BlockGaps::faqPage('FAQs', ''));
    $this->assertTrue(BlockGaps::faqPage('Admissions', '<h2>Common Questions</h2>'));
  }

  /**
   * The same questions on a page that isn't an FAQ stay headings and text.
   *
   * @covers ::faqPage
   * @covers ::apply
   */
  public function testQuestionRunOffAnFaqPageStaysText(): void {
    $qa = '<h3>When is the deadline?</h3><p>February 3.</p><h3>Is it in person?</h3><p>No.</p><h3>How do I apply?</h3><p>Online.</p>';
    $this->assertSame(['text'], self::types($qa, 'Five questions for the new dean'));
    $this->assertSame(['text'], self::types($qa));
    // A long heading that mentions FAQs in passing doesn't make an FAQ page.
    $this->assertFalse(BlockGaps::faqPage('News', '<h2>Why we rewrote the FAQ for our graduate students and their families this year</h2>'));
  }

  /**
   * Block-gap-spotlight-portrait: a floated tall photo with text that fits.
   *
   * @covers ::portraitSpotlights
   * @covers ::portraitTextFits
   */
  public function testTallPhotoWithShortTextBecomesSpotlightPortrait(): void {
    // The encounterschinese "Student Books" page: a book cover and its blurb.
    $html = '<h3>Student Books</h3><p><img src="/files/book.jpg" style="float:left" width="223" height="397">'
      . 'Conveniently serving as both textbook and workbook, the student books offer clear explanations, '
      . 'plenty of practice and a full set of review exercises for each episode of the program.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['portrait_spotlight'], array_column($parts, 'type'));
    $this->assertSame('Student Books', $parts[0]['heading']);
    $this->assertSame('left', $parts[0]['position']);
    $this->assertStringStartsWith('<p>Conveniently serving', $parts[0]['html']);
    // The Wrapped Image it was, for a photo that turns out not to be tall.
    $this->assertSame('wrapped', $parts[0]['fallback']['type']);
    // About 12 lines of text fit; 25 lines run far past the photo.
    $this->assertTrue(BlockGaps::portraitTextFits('Title', str_repeat('<p>' . str_repeat('x', 180) . '</p>', 4)));
    $this->assertFalse(BlockGaps::portraitTextFits('Title', str_repeat('<p>' . str_repeat('x', 180) . '</p>', 8)));
  }

  /**
   * A person's bio, long prose and captioned photos stay Wrapped Images.
   *
   * @covers ::portraitSpotlights
   * @covers ::aboutPerson
   */
  public function testTallPhotoBesidePersonStaysWrapped(): void {
    // winterlab: a faculty member's photo and title.
    $bio = '<h3>Lea R. Winter</h3><p><img src="/files/winter.jpg" style="float:right" width="300" height="450">'
      . 'Assistant Professor of Chemical &amp; Environmental Engineering. Ph.D. Chemical Engineering, with a focus on '
      . 'electrochemistry and water treatment.</p>';
    $this->assertSame(['wrapped'], self::types($bio));
    $this->assertTrue(BlockGaps::aboutPerson('', 'She joined the department in 2019 after a postdoc.'));
    $this->assertTrue(BlockGaps::aboutPerson('', 'Write to jane.doe@yale.edu with questions about the program.'));
    // A memorial note that names its subject by first name only.
    $this->assertTrue(BlockGaps::aboutPerson('', 'Sam attended the School of Management and graduated in 1992. Sam went to work for a rail company, and was a committed believer in greening corporate practice. When Sam died, friends set up a fund in memory of him and his work.'));
    $this->assertFalse(BlockGaps::aboutPerson('Student Books', 'Conveniently serving as both textbook and workbook, the student books offer clear explanations.'));
    // Long prose wrapping a photo stays a Wrapped Image.
    $long = '<p><img src="/files/tall.jpg" style="float:left" width="200" height="320">' . str_repeat('A long history of the college and its buildings. ', 60) . '</p>';
    $this->assertSame(['wrapped'], self::types($long));
    // A photo with a caption keeps it in the Wrapped Image.
    $cap = '<p><img src="/files/tall.jpg" title="Photo by B. Smith" style="float:left" width="200" height="320">' . str_repeat('Short welcome text for visitors. ', 4) . '</p>';
    $this->assertSame(['wrapped'], self::types($cap));
  }

  /**
   * Block-gap-quote-classed: quote-styled and italic quoted paragraphs.
   *
   * @covers ::styledQuotes
   * @covers ::readsAsQuote
   */
  public function testStyledQuotesBecomeQuotes(): void {
    // conservationscholars: an italic quoted paragraph naming its speaker.
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Intro.</p><p><em>“It was an awesome experience to have been exposed to the work of so many conservation professionals.” – Maria Lopez, 2018 Scholar</em></p>');
    $this->assertSame(['text', 'quote'], array_column($parts, 'type'));
    $this->assertSame('“It was an awesome experience to have been exposed to the work of so many conservation professionals.”', $parts[1]['text']);
    $this->assertSame('Maria Lopez, 2018 Scholar', $parts[1]['cite']);
    // A pull-quote class with the speaker on its own line.
    $parts = HtmlToLayoutBuilder::splitHtml('<div class="pullquote"><p>“The intellectual and physical work has been deeply rewarding.”</p><p>— Sam Lee</p></div>');
    $this->assertSame(['quote'], array_column($parts, 'type'));
    $this->assertSame('Sam Lee', $parts[0]['cite']);
  }

  /**
   * Talk titles, quoted names and plain styled intros stay text.
   *
   * @covers ::styledQuotes
   * @covers ::readsAsQuote
   */
  public function testTalkTitlesInQuotesStayText(): void {
    $this->assertSame(['text'], self::types('<p><em>“Reading the Ruins: Archaeology, Memory and Empire in the Ancient Near East and the Classical World”</em></p>'));
    $this->assertSame(['text'], self::types('<p class="quote">“Hamlet”</p>'));
    // A quote-styled intro that names no speaker and has no quotation marks.
    $this->assertSame(['text'], self::types('<div class="quote"><p>Our program trains the next generation of conservation leaders.</p></div>'));
    // A quote with a link keeps its link as text.
    $this->assertSame(['text'], self::types('<p class="pullquote">“Read the <a href="/report">full report</a> for the details.” — Dean</p>'));
    // Loose text beside a paragraph in a quote box is never dropped
    // (Dave, yalesites-org/d7-migration#64).
    foreach ([
      '<div class="quote">Intro <p>"x." - A</p></div>' => ['Intro', '"x." - A'],
      '<div class="quote">Our scholars say it best: <p>“The intellectual and physical work has been deeply rewarding.” — Sam Lee</p></div>' => ['Our scholars say it best:', 'deeply rewarding', 'Sam Lee'],
    ] as $html => $kept) {
      $parts = HtmlToLayoutBuilder::splitHtml($html);
      $this->assertSame(['text'], array_column($parts, 'type'), $html);
      foreach ($kept as $bit) {
        $this->assertStringContainsString($bit, $parts[0]['html'], $html);
      }
    }
    $this->assertFalse(BlockGaps::readsAsQuote('“Speaking of Power”'));
    $this->assertTrue(BlockGaps::readsAsQuote('“We did it.”'));
  }

  /**
   * Block-gap-inline-message: a short "Note:" paragraph.
   *
   * @covers ::shortNote
   */
  public function testShortNoteIsAnInlineMessage(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Resources for fellows.</p><p><strong>Note:</strong> You must be logged into the Yale Library system to open <a href="/db">these databases</a>.</p><p>More.</p>');
    $this->assertSame(['text', 'notice', 'text'], array_column($parts, 'type'));
    $this->assertSame('block-gap-inline-message', $parts[1]['rule']);
    $this->assertSame('', $parts[1]['heading']);
    $this->assertStringContainsString('<strong>Note:</strong>', $parts[1]['html']);
    $this->assertStringContainsString('href="/db"', $parts[1]['html']);
    $this->assertSame(['notice'], self::types('<p>PLEASE NOTE: the film contains some scenes of sexual violence.</p>'));
  }

  /**
   * Long notes, notes in lists and "Notes" headings stay text.
   *
   * @covers ::shortNote
   */
  public function testLongNoteStaysText(): void {
    $this->assertSame(['text'], self::types('<p>Note: ' . str_repeat('This paragraph is really body text about the policy. ', 6) . '</p>'));
    $this->assertSame(['text'], self::types('<ul><li><p>Note: bring your ID.</p></li><li>Two</li></ul>'));
    $this->assertSame(['text'], self::types('<p>Notes from the field trip are below.</p>'));
  }

  /**
   * Block-gap-video-heading: the heading above and caption below move in.
   *
   * @covers ::videoTitles
   */
  public function testVideoHeadingAndCaptionMoveIntoTheVideo(): void {
    $html = '<p>Recordings from the series.</p><h3>21st Century Skills and Language Learning</h3>'
      . '<p><iframe src="https://www.youtube.com/embed/abcdefghi12"></iframe></p>'
      . '<p><em>Recorded March 3, 2021, with Professor Wang.</em></p><h3>Next session</h3><p>Soon.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['text', 'video', 'text'], array_column($parts, 'type'));
    $this->assertSame('21st Century Skills and Language Learning', $parts[1]['heading']);
    $this->assertSame('<p><em>Recorded March 3, 2021, with Professor Wang.</em></p>', $parts[1]['caption_html']);
    $this->assertSame('<p>Recordings from the series.</p>', $parts[0]['html']);
    $this->assertStringStartsWith('<h3>Next session</h3>', $parts[2]['html']);
  }

  /**
   * A heading over two videos, or over a video and more text, stays.
   *
   * @covers ::videoTitles
   */
  public function testSectionHeadingOverVideosStays(): void {
    $two = '<h2>Videos</h2><p><iframe src="https://www.youtube.com/embed/aaaaaaaaaa1"></iframe></p><p><iframe src="https://www.youtube.com/embed/bbbbbbbbbb2"></iframe></p>';
    $parts = HtmlToLayoutBuilder::splitHtml($two);
    $this->assertSame(['text', 'video', 'video'], array_column($parts, 'type'));
    $this->assertArrayNotHasKey('heading', $parts[1]);
    $more = '<h2>The 2019 conference</h2><p><iframe src="https://vimeo.com/123456"></iframe></p><p>Over 200 people came to the conference this year.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($more);
    $this->assertSame(['text', 'video', 'text'], array_column($parts, 'type'));
    $this->assertArrayNotHasKey('heading', $parts[1]);
  }

  /**
   * Block-gap-link-grid-multi: back-to-back headed link lists.
   *
   * @covers ::markLinkGrids
   * @covers ::linkGridLists
   */
  public function testHeadedLinkListsBecomeOneLinkGrid(): void {
    $list = static fn(string $n) => '<ul><li><a href="/' . $n . '1">' . $n . ' one</a></li><li><a href="/' . $n . '2">' . $n . ' two</a></li><li><a href="https://example.org/' . $n . '">' . $n . ' three</a></li></ul>';
    $html = '<p>Useful links.</p><h3>Guidelines</h3>' . $list('g') . '<p><strong>Synthetic Chemistry</strong></p>' . $list('s') . '<p>Questions? Email us.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['text', 'link_grid', 'text'], array_column($parts, 'type'));
    $this->assertSame(['Guidelines', 'Synthetic Chemistry'], array_column($parts[1]['lists'], 'heading'));
    $this->assertSame(['title' => 'g one', 'url' => '/g1'], $parts[1]['lists'][0]['links'][0]);
    $this->assertCount(3, $parts[1]['lists'][1]['links']);
  }

  /**
   * One headed list, lists with prose, short lists and long runs stay.
   *
   * @covers ::markLinkGrids
   * @covers ::linkOnlyList
   */
  public function testOneHeadedListOrProseListsStay(): void {
    $list = '<ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li><li><a href="/c">C</a></li></ul>';
    $this->assertSame(['text'], self::types('<h3>Guidelines</h3>' . $list . '<p>More text.</p>'));
    $prose = '<ul><li><a href="/a">A</a> is the first form you need.</li><li><a href="/b">B</a></li><li><a href="/c">C</a></li></ul>';
    $this->assertSame(['text'], self::types('<h3>Forms</h3>' . $prose . '<h3>Guides</h3>' . $list));
    $short = '<ul><li><a href="/a">A</a></li><li><a href="/b">B</a></li></ul>';
    $this->assertSame(['text'], self::types('<h3>Forms</h3>' . $short . '<h3>Guides</h3>' . $short));
    // Five lists in a row is more than one Link Grid holds: left as it was.
    $this->assertNotContains('link_grid', self::types(str_repeat('<h3>Group</h3>' . $list, 5)));
  }

}
