<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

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
   * Batch 2 banners: Short by default, Tall only for a big, tall image.
   *
   * @covers ::bannerSize
   */
  public function testBannerIsShortUnlessHighResAndTall(): void {
    $this->assertSame('tall', HtmlToLayoutBuilder::bannerSize(2000, 1000));
    $this->assertSame('tall', HtmlToLayoutBuilder::bannerSize(1600, 1200));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(2400, 600));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(1200, 900));
    $this->assertSame('short', HtmlToLayoutBuilder::bannerSize(0, 0));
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

}
