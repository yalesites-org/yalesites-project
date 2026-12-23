<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\block_content\BlockContentInterface;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Unit tests for the HTML splitting in spike_html_to_layout_builder.
 *
 * Each case is a "this HTML -> these parts" fixture. When a reviewed pattern
 * gets a ruling, it should land here as a new case.
 *
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 * @group ys_migrate_spike
 */
class HtmlToLayoutBuilderTest extends UnitTestCase {

  /**
   * Text, image, text keeps document order as three parts.
   *
   * @covers ::splitHtml
   */
  public function testTextImageTextKeepsOrder(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Before</p><p><img src="/sites/default/files/a.jpg" alt="Cadets"></p><p>After</p>');
    $this->assertSame(['text', 'image', 'text'], array_column($parts, 'type'));
    $this->assertSame('<p>Before</p>', $parts[0]['html']);
    $this->assertSame('Cadets', $parts[1]['alt']);
    $this->assertSame('<p>After</p>', $parts[2]['html']);
  }

  /**
   * An image in the middle of a paragraph splits the paragraph around it.
   *
   * @covers ::splitHtml
   */
  public function testImageInsideParagraphSplitsIt(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Left <img src="/sites/default/files/b.png"> right</p>');
    $this->assertSame(['text', 'image', 'text'], array_column($parts, 'type'));
    $this->assertSame('<p>Left </p>', $parts[0]['html']);
    $this->assertSame('<p> right</p>', $parts[2]['html']);
  }

  /**
   * Divs, spans with styles and fonts are unwrapped; inline styles dropped.
   *
   * @covers ::splitHtml
   */
  public function testWrappersAndStylesAreDropped(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<div class="x"><p style="color:red">Hi <font face="Arial">there</font></p></div>');
    $this->assertSame([['type' => 'text', 'html' => '<p>Hi there</p>']], $parts);
  }

  /**
   * Links keep href; empty paragraphs vanish.
   *
   * @covers ::splitHtml
   */
  public function testLinksKeptEmptyParagraphsDropped(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>&nbsp;</p><p><a href="/about" target="_blank">About</a></p><p></p>');
    $this->assertSame([['type' => 'text', 'html' => '<p><a href="/about">About</a></p>']], $parts);
    // Demo board round 3 (Michael, Dec 8): a link styled as a button is a Button.
    $parts = HtmlToLayoutBuilder::splitHtml('<p>&nbsp;</p><p><a href="/about" target="_blank" class="btn">About</a></p><p></p>');
    $this->assertSame([['type' => 'button', 'href' => '/about', 'title' => 'About']], $parts);
  }

  /**
   * Pattern ruling: unsupported iframe hosts are flagged for the embed audit.
   *
   * @covers ::splitHtml
   */
  public function testUnsupportedIframeIsFlagged(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Watch:</p><iframe src="https://yale.hosted.panopto.com/Embed.aspx?id=1"></iframe>');
    $this->assertSame(['text', 'embed_unsupported'], array_column($parts, 'type'));
    $this->assertSame('yale.hosted.panopto.com', $parts[1]['host']);
  }

  /**
   * Qualtrics embeds are inactive on YaleSites (YSP-618), so they're flagged.
   *
   * @covers ::splitHtml
   */
  public function testQualtricsIframeIsFlagged(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<iframe src="https://yalesurvey.ca1.qualtrics.com/jfe/form/SV_abc123"></iframe>');
    $this->assertSame(['embed_unsupported'], array_column($parts, 'type'));
    $this->assertSame('yalesurvey.ca1.qualtrics.com', $parts[0]['host']);
  }

  /**
   * Pattern ruling: iframes from supported hosts become Embed parts.
   *
   * @covers ::splitHtml
   */
  public function testSupportedIframeBecomesEmbed(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<iframe src="https://www.google.com/maps/embed?pb=1"></iframe>');
    $this->assertSame('embed', $parts[0]['type']);
    $this->assertStringContainsString('google.com/maps/embed', $parts[0]['code']);
  }

  /**
   * Pattern ruling: scripts and objects are dropped and reported.
   *
   * @covers ::splitHtml
   */
  public function testScriptIsUnsupported(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Hi</p><script src="https://widgets.example.com/w.js"></script>');
    $this->assertSame(['text', 'unsupported'], array_column($parts, 'type'));
    $this->assertSame('script', $parts[1]['tag']);
  }

  /**
   * Pattern ruling: <hr> becomes a Divider.
   *
   * @covers ::splitHtml
   */
  public function testHrBecomesDivider(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>One</p><hr /><p>Two</p>');
    $this->assertSame(['text', 'divider', 'text'], array_column($parts, 'type'));
  }

  /**
   * Pattern ruling: bold-only paragraphs become headings.
   *
   * One level below the last real heading (h2 when there is none).
   *
   * @covers ::splitHtml
   */
  public function testBoldParagraphsStayBold(): void {
    // Demo board round 3 (Michael, Dec 8) replaces the Dec 6 fix: bold-only
    // lines Editoria11y flags are headings again, one below the last heading.
    $parts = HtmlToLayoutBuilder::splitHtml('<p><strong>Overview</strong></p><p>Intro.</p><h2>Programs</h2><p><b>Summer</b></p><p>Details.</p>');
    $this->assertSame('<h2>Overview</h2><p>Intro.</p><h2>Programs</h2><h3>Summer</h3><p>Details.</p>', $parts[0]['html']);
  }

  /**
   * Pattern ruling: an h1 in the body becomes h2 and lower headings shift.
   *
   * @covers ::splitHtml
   */
  public function testH1Shifts(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<h1>Top</h1><h2>Sub</h2><p>x</p>');
    $this->assertSame('<h2>Top</h2><h3>Sub</h3><p>x</p>', $parts[0]['html']);
  }

  /**
   * Pattern ruling: definition lists become bold terms with their text.
   *
   * @covers ::splitHtml
   */
  public function testDefinitionListBecomesBoldTerms(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<dl><dt>Term</dt><dd>Meaning of it.</dd></dl>');
    $this->assertSame('<p><strong>Term</strong></p><p>Meaning of it.</p>', $parts[0]['html']);
  }

  /**
   * Pattern ruling: [accordion] shortcodes become an Accordion (item per h3).
   *
   * @covers ::splitHtml
   */
  public function testAccordionShortcode(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p>Before</p><p>[accordion collapsed]</p><h3>First</h3><p>One.</p><h3>Second</h3><p>Two.</p><p>[/accordion]</p><p>After</p>');
    $this->assertSame(['text', 'accordion', 'text'], array_column($parts, 'type'));
    $this->assertSame([
      ['heading' => 'First', 'html' => '<p>One.</p>'],
      ['heading' => 'Second', 'html' => '<p>Two.</p>'],
    ], $parts[1]['items']);
  }

  /**
   * Pattern ruling: a layout table becomes a column section (cell per column).
   *
   * @covers ::splitHtml
   */
  public function testLayoutTableBecomesColumns(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<table><tr><td><p>Left text</p></td><td><img src="/sites/default/files/a.jpg"></td></tr></table>');
    $this->assertSame('columns', $parts[0]['type']);
    $this->assertCount(2, $parts[0]['cells']);
    $this->assertSame('text', $parts[0]['cells'][0][0]['type']);
    $this->assertSame('image', $parts[0]['cells'][1][0]['type']);
  }

  /**
   * A data table (header row, several rows) stays a table in the text.
   *
   * @covers ::splitHtml
   */
  public function testDataTableStaysText(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<table><tr><th>Name</th><th>Room</th></tr><tr><td>A</td><td>1</td></tr><tr><td>B</td><td>2</td></tr></table>');
    $this->assertSame('text', $parts[0]['type']);
    $this->assertStringStartsWith('<table>', $parts[0]['html']);
  }

  /**
   * Pattern ruling: div columns become a column section.
   *
   * @covers ::splitHtml
   */
  public function testDivColumns(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<div class="row"><div class="col-md-6"><p>A</p></div><div class="col-md-6"><p>B</p></div></div>');
    $this->assertSame('columns', $parts[0]['type']);
    $this->assertSame('<p>A</p>', $parts[0]['cells'][0][0]['html']);
    $this->assertSame('<p>B</p>', $parts[0]['cells'][1][0]['html']);
  }

  /**
   * Pattern ruling: three or more images with little text become a Gallery.
   *
   * @covers ::splitHtml
   */
  public function testGallery(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/1.jpg"> <img src="/sites/default/files/2.jpg"> <img src="/sites/default/files/3.jpg" alt="c"></p>');
    $this->assertSame('gallery', $parts[0]['type']);
    $this->assertCount(3, $parts[0]['images']);
    $this->assertSame('c', $parts[0]['images'][2]['alt']);
  }

  /**
   * Pattern ruling: an image with a caption keeps the caption.
   *
   * @covers ::splitHtml
   */
  public function testCaptions(): void {
    $p = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/a.jpg" alt="Hall"><br>Battell Chapel, 1876</p>');
    $this->assertSame([
      'type' => 'image',
      'src' => '/sites/default/files/a.jpg',
      'alt' => 'Hall',
      'caption' => 'Battell Chapel, 1876',
    ], $p[0]);
    $f = HtmlToLayoutBuilder::splitHtml('<figure><img src="/sites/default/files/b.jpg"><figcaption>The quad</figcaption></figure>');
    $this->assertSame('The quad', $f[0]['caption']);
  }

  /**
   * Pattern ruling: a linked image becomes an image with its link.
   *
   * @covers ::splitHtml
   */
  public function testLinkedImage(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><a href="https://example.org/book" title="Workbook"><img src="/sites/default/files/b.png"></a></p>');
    $this->assertSame('image', $parts[0]['type']);
    $this->assertSame('https://example.org/book', $parts[0]['link']);
    $this->assertSame('Workbook', $parts[0]['link_text']);
  }

  /**
   * Pattern ruling: document links point at the migrated file (download icon).
   *
   * @covers ::documentHref
   */
  public function testDocumentLinksRewritten(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><a href="/sites/default/files/forms/apply.pdf">Apply</a> or <a href="/about">read more</a></p>');
    $this->assertSame('<p><a href="/sites/default/files/d7/forms/apply.pdf">Apply</a> or <a href="/about">read more</a></p>', $parts[0]['html']);
    $this->assertSame('/sites/default/files/d7/x.docx', HtmlToLayoutBuilder::documentHref('https://old.yale.edu/sites/default/files/x.docx', 'd7'));
  }

  /**
   * YouTube and Vimeo iframes become video parts with oEmbed watch URLs.
   *
   * @covers ::splitHtml
   * @covers ::videoUrl
   */
  public function testVideoIframesBecomeVideoParts(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><iframe src="https://player.vimeo.com/video/24241787?title=0"></iframe></p><iframe src="//www.youtube.com/embed/dQw4w9WgXcQ"></iframe>');
    $this->assertSame([
      ['type' => 'video', 'url' => 'https://vimeo.com/24241787'],
      ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    ], $parts);
  }

  /**
   * Reviewed (rotc Contacts): D7 "<br />" + newline must not double up.
   *
   * Basic_html runs filter_autop, which turns newlines into <br>.
   *
   * @covers ::splitHtml
   */
  public function testNewlinesAfterBreaksAreCollapsed(): void {
    $parts = HtmlToLayoutBuilder::splitHtml("<p><strong>Naval ROTC</strong><br />\nYale University<br />\n55 Whitney Avenue</p>\n");
    $expected = '<p><strong>Naval ROTC</strong><br> Yale University<br> 55 Whitney Avenue</p>';
    $this->assertSame([['type' => 'text', 'html' => $expected]], $parts);
  }

  /**
   * Reviewed (rotc History): a floated image becomes a Wrapped Image block.
   *
   * The paragraph it sits in and the paragraphs after it wrap around the
   * image, up to the next heading. Issue 28 (Michael, 2026-12-18): the heading
   * right above the image's paragraph goes in the wrap too.
   *
   * @covers ::splitHtml
   */
  public function testFloatedImageBecomesWrappedImage(): void {
    $html = '<h3>A Record of Honor</h3><p>Founding of the Republic and<img alt="" src="/sites/default/files/images/OnDuty.jpg" style="width: 192px; float: right;" /> continues to this day.</p><p>Since Hale.</p><h3>Next</h3><p>Later.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['wrapped', 'text'], array_column($parts, 'type'));
    $this->assertSame('right', $parts[0]['position']);
    $this->assertSame('/sites/default/files/images/OnDuty.jpg', $parts[0]['src']);
    $this->assertSame('<h3>A Record of Honor</h3>', $parts[0]['lead']);
    $this->assertSame('<h3>A Record of Honor</h3><p>Founding of the Republic and continues to this day.</p><p>Since Hale.</p>', $parts[0]['html']);
    $this->assertSame('<h3>Next</h3><p>Later.</p>', $parts[1]['html']);
  }

  /**
   * Issue 28: a bold name label right above a floated photo joins the wrap.
   *
   * The demo board's possible-heading rule (Dec 8, fakeHeadings()) runs first
   * and makes a bold name followed by text a heading, so it joins the wrap as
   * a heading. A label that rule leaves bold (a full date) joins it as bold.
   *
   * @covers ::splitHtml
   */
  public function testBoldLabelAboveFloatJoinsTheWrap(): void {
    $html = '<p>Alumni say:</p><p><strong>Julie Gonzales</strong></p><p><img src="/sites/default/files/julie.jpg" style="width: 120px; float: left;" />The major gave me tools.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['text', 'wrapped'], array_column($parts, 'type'));
    $this->assertSame('<p>Alumni say:</p>', $parts[0]['html']);
    $this->assertSame('<h2>Julie Gonzales</h2><p>The major gave me tools.</p>', $parts[1]['html']);

    $html = '<p>Alumni say:</p><p><strong>March 3, 2024</strong></p><p><img src="/sites/default/files/julie.jpg" style="width: 120px; float: left;" />The major gave me tools.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['text', 'wrapped'], array_column($parts, 'type'));
    $this->assertSame('<p><strong>March 3, 2024</strong></p><p>The major gave me tools.</p>', $parts[1]['html']);
  }

  /**
   * Issue 28 (Michael, 2026-12-18): only the heading directly above.
   *
   * With paragraphs between the heading and the image's paragraph, the
   * heading and those paragraphs stay above the wrap, as D7 shows them.
   *
   * @covers ::splitHtml
   */
  public function testHeadingWithTextAboveFloatStaysOut(): void {
    $html = '<h2>Spring 2027</h2><p>On view in February.</p><p><img src="/sites/default/files/pf.png" style="width: 200px; float: left;" /><a href="/more">More information</a>.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['text', 'wrapped'], array_column($parts, 'type'));
    $this->assertSame('<h2>Spring 2027</h2><p>On view in February.</p>', $parts[0]['html']);
    $this->assertArrayNotHasKey('lead', $parts[1]);
  }

  /**
   * Issue 28 with the hebrew ruling: an image alone before the next heading.
   *
   * The image wraps the next heading and its text, as before; the heading
   * above stays above, since in D7 the image sits beside the next one.
   *
   * @covers ::splitHtml
   */
  public function testLoneFloatBeforeNextHeadingLeavesTheHeadingAbove(): void {
    $html = '<h2>About</h2><p><img src="/sites/default/files/a.jpg" style="width: 300px; float: right;" /></p><h2>People</h2><p>Our team.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame(['text', 'wrapped'], array_column($parts, 'type'));
    $this->assertSame('<h2>About</h2>', $parts[0]['html']);
    $this->assertSame('<h2>People</h2><p>Our team.</p>', $parts[1]['html']);
    $this->assertArrayNotHasKey('lead', $parts[1]);
  }

  /**
   * Issue 28 in columns: the pulled heading stays above the image.
   *
   * A Wrapped Image doesn't fit a column, so it falls back to Text, Image,
   * Text. The heading pulled into the wrap comes first, once, and the rest of
   * the wrap's text follows the image.
   *
   * @covers ::blocksFor
   */
  public function testPulledHeadingStaysAboveTheImageInColumns(): void {
    $html = '<h2>A Record of Honor</h2><p>Founding of the Republic and<img alt="" src="/sites/default/files/images/OnDuty.jpg" style="width: 192px; float: right;" /> continues to this day.</p><p>Since Hale.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame('wrapped', $parts[0]['type']);
    $this->assertSame('<h2>A Record of Honor</h2>', $parts[0]['lead']);

    $created = [];
    $blocks = $this->createMock(EntityStorageInterface::class);
    $blocks->method('create')->willReturnCallback(function (array $values) use (&$created) {
      $created[] = $values;
      return $this->createMock(BlockContentInterface::class);
    });
    // The image's file and media are already migrated.
    $file = new class() {

      /**
       * The file id.
       */
      public function id() {
        return 5;
      }

    };
    $media = new class() {

      /**
       * The media id.
       */
      public function id() {
        return 9;
      }

    };
    $files = $this->createMock(EntityStorageInterface::class);
    $files->method('loadByProperties')->willReturn([$file]);
    $medias = $this->createMock(EntityStorageInterface::class);
    $medias->method('loadByProperties')->willReturn([$media]);
    $etm = $this->createMock(EntityTypeManagerInterface::class);
    $etm->method('getStorage')->willReturnMap([['block_content', $blocks], ['file', $files], ['media', $medias]]);
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturn('');
    $container = new ContainerBuilder();
    $container->set('state', $state);
    \Drupal::setContainer($container);

    $plugin = new HtmlToLayoutBuilder([], 'spike_html_to_layout_builder', [], $etm, $this->createMock(UuidInterface::class));
    $out = (new \ReflectionMethod(HtmlToLayoutBuilder::class, 'blocksFor'))->invoke($plugin, $parts[0], TRUE);
    $this->assertCount(3, $out);
    $this->assertSame(['text', 'image', 'text'], array_column($created, 'type'));
    $this->assertSame('<h2>A Record of Honor</h2>', $created[0]['field_text']['value']);
    $this->assertSame(['target_id' => 9], $created[1]['field_media']);
    $this->assertSame('<p>Founding of the Republic and continues to this day.</p><p>Since Hale.</p>', $created[2]['field_text']['value']);
  }

  /**
   * A wide image that isn't floated still becomes its own image block.
   *
   * @covers ::splitHtml
   */
  public function testUnfloatedImageStaysAnImage(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/a.jpg" style="width:241px"></p>');
    $this->assertSame([['type' => 'image', 'src' => '/sites/default/files/a.jpg', 'alt' => '']], $parts);
  }

  /**
   * An image D7 draws narrow comes over Small, even when it isn't floated.
   *
   * @covers ::splitHtml
   */
  public function testNarrowImageComesOverSmall(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/a.jpg" style="width:240px"></p>');
    $this->assertSame('wrapped', $parts[0]['type']);
    $this->assertSame('left', $parts[0]['position']);
    $this->assertTrue($parts[0]['small']);
  }

  /**
   * Image URLs, including style derivatives, map to the migrated file URI.
   *
   * @covers ::srcToUri
   */
  public function testSrcToUri(): void {
    $this->assertSame('public://d7/pics/a b.jpg', HtmlToLayoutBuilder::srcToUri('https://rotc.yale.edu/sites/default/files/pics/a%20b.jpg', 'd7'));
    $this->assertSame('public://d7/x.png', HtmlToLayoutBuilder::srcToUri('/sites/default/files/styles/large/public/x.png?itok=abc', 'd7'));
    $this->assertNull(HtmlToLayoutBuilder::srcToUri('https://example.com/elsewhere.png', 'd7'));
  }

  /**
   * A short notice of links becomes an Inline Message piece (privacy's NEWS).
   *
   * @covers ::noticeHtml
   * @covers ::splitHtml
   */
  public function testShortNoticeBecomesInlineMessage(): void {
    $body = '<p class="intro"><a href="/sites/default/files/files/Notice.pdf"><strong>Information on Use of AI Assistants</strong></a></p>'
      . '<p class="intro"><strong>Check out our new brief <a href="/sites/default/files/files/v.mp4">video</a> on data retention!</strong></p>';
    $marked = HtmlToLayoutBuilder::noticeHtml('NEWS', $body);
    $this->assertNotNull($marked);
    $parts = HtmlToLayoutBuilder::splitHtml($marked);
    $this->assertSame(['notice'], array_column($parts, 'type'));
    $this->assertSame('NEWS', $parts[0]['heading']);
    $this->assertStringContainsString('Information on Use of AI Assistants', $parts[0]['html']);
    $this->assertStringContainsString('v.mp4', $parts[0]['html']);
  }

  /**
   * Anything more than a few short linked lines is not a notice.
   *
   * @covers ::noticeHtml
   */
  public function testNotANotice(): void {
    $this->assertNull(HtmlToLayoutBuilder::noticeHtml('', '<p>Welcome to the office.</p>'));
    $this->assertNull(HtmlToLayoutBuilder::noticeHtml('', '<p><a href="/a">A</a></p><p>No link here.</p>'));
    $this->assertNull(HtmlToLayoutBuilder::noticeHtml('', '<p><img src="/x.png"> <a href="/a">A</a></p>'));
    $this->assertNull(HtmlToLayoutBuilder::noticeHtml('', '<ul><li><a href="/a">A</a></li></ul>'));
    $this->assertNull(HtmlToLayoutBuilder::noticeHtml('', '<p><a href="/a">A</a> ' . str_repeat('word ', 100) . '</p>'));
    $this->assertNull(HtmlToLayoutBuilder::noticeHtml('', str_repeat('<p><a href="/a">A</a></p>', 4)));
  }

  /**
   * An icon under 100 pixels beside its own words is a tiny icon; others not.
   *
   * @covers ::isTinyIcon
   */
  public function testTinyIconBesideWords(): void {
    $img = static function (string $html): \DOMElement {
      $doc = new \DOMDocument();
      @$doc->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>');
      return $doc->getElementsByTagName('img')->item(0);
    };
    $lock = static fn(string $uri): array => [58, 73];
    $big = static fn(string $uri): array => [600, 400];
    $this->assertTrue(HtmlToLayoutBuilder::isTinyIcon($img('<div><img alt="Confidential" src="/sites/default/files/images/lock-icon-2.jpg"><div>Not required to report</div></div>'), 'd7', $lock));
    $this->assertFalse(HtmlToLayoutBuilder::isTinyIcon($img('<div><img src="/sites/default/files/images/an-icon.jpg"><div>Caption</div></div>'), 'd7', $big));
    $this->assertFalse(HtmlToLayoutBuilder::isTinyIcon($img('<p><img src="/sites/default/files/images/lock.jpg"></p>'), 'd7', $lock));
    $this->assertFalse(HtmlToLayoutBuilder::isTinyIcon($img('<p><a href="/x"><img src="/sites/default/files/images/lock.jpg"></a> Facebook</p>'), 'd7', $lock));
    $this->assertTrue(HtmlToLayoutBuilder::isTinyIcon($img('<p><img src="/elsewhere/phone-icon.png" width="20" height="20"> Call us</p>'), 'd7', static fn() => NULL));
    // English: a small book cover beside its title is content, not an icon.
    $this->assertFalse(HtmlToLayoutBuilder::isTinyIcon($img('<p><img src="http://yalepress.yale.edu/yupbooks/images/full13/9780300194470.jpg" width="60" height="90"> The Book Title</p>'), 'd7', static fn() => NULL));
    $this->assertFalse(HtmlToLayoutBuilder::isTinyIcon($img('<p><img src="/sites/default/files/unknown-icon.png"> Text</p>'), 'd7', static fn() => NULL));
  }

}
