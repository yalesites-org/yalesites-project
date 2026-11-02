<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for the bugs found on the batch-3 review hub (2026-11-01).
 *
 * @group ys_migrate_spike
 */
class BatchThreeHubFixesTest extends UnitTestCase {

  /**
   * The text HTML of a split, whitespace squeezed.
   */
  private static function text(string $html): string {
    $parts = HtmlToLayoutBuilder::splitHtml($html, 'd7');
    return preg_replace('/\s+/', ' ', implode('', array_map(static fn($p) => $p['html'] ?? '', $parts)));
  }

  /**
   * Environmental Humanities archived courses: a link around a lone &nbsp;.
   *
   * The D7 line as stored (yalesite900, node 1946). The empty link showed a
   * second download icon beside the "Environmental Humanities Courses" one.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testLinkWithNoWordsIsUnwrapped(): void {
    $html = '<p><a href="/sites/default/files/files/Fall%202019%20Photos.pdf"><span>Fall 2019&nbsp;</span></a>'
      . '<a href="https://environmentalhumanities.yale.edu/sites/default/files/files/Spring%202019%20with%20Photos.pdf">Environmental Humanities Courses</a>'
      . '<span><a href="/sites/default/files/files/Fall%202019%20Photos.pdf">&nbsp;</a>(PDF&nbsp;of Undergraduate and Graduate listings)</span></p>';
    $out = self::text($html);
    $this->assertSame(2, substr_count($out, '<a '));
    $this->assertSame(1, substr_count($out, '(PDF'));
    $this->assertStringContainsString("<span> (PDF", $out);
    $this->assertContains('Link with no words unwrapped (it showed a stray link or file icon)', HtmlToLayoutBuilder::splitNotes());
  }

  /**
   * Named anchors and icon-font links keep their link.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testLinksWithAFaceStay(): void {
    $out = self::text('<p><a name="top"></a>Intro'
      . ' <a href="https://twitter.com/x"><i class="fa fa-twitter"></i></a> <a href="/b.pdf">Words</a></p>');
    $this->assertStringContainsString('<a href="https://twitter.com/x">', $out);
    $this->assertStringContainsString('<a href="/b.pdf">Words</a>', $out);
    $this->assertNotContains('Link with no words unwrapped (it showed a stray link or file icon)', HtmlToLayoutBuilder::splitNotes());
  }

}
