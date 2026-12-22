<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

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

}
