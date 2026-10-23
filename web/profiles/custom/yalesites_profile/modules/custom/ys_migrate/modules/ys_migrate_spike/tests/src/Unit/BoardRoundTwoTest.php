<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures from the POC round 2 board (hebrew.yale.edu, 2026-10-23).
 *
 * @group ys_migrate_spike
 */
class BoardRoundTwoTest extends UnitTestCase {

  /**
   * Class="floatright" (the Yale D7 template's float) is a floated image.
   */
  public function testTemplateFloatClassWraps(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img class="floatright" src="/sites/default/files/g.jpg" alt="Group"></p><h2>Sub-head</h2><p>Body text.</p><h2>Next</h2><p>More.</p>');
    $this->assertSame('wrapped', $parts[0]['type']);
    $this->assertSame('right', $parts[0]['position']);
    // Floated right before a heading: it wraps that heading's section only.
    $this->assertStringContainsString('<h2>Sub-head</h2>', $parts[0]['html']);
    $this->assertStringContainsString('Body text.', $parts[0]['html']);
    $this->assertStringNotContainsString('Next', $parts[0]['html']);
  }

  /**
   * A short blockquote becomes a pull quote, with a dash line as attribution.
   */
  public function testShortBlockquoteIsPullQuote(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<blockquote><p>Language is the road map of a culture.</p><p>— Rita Mae Brown</p></blockquote>');
    $this->assertSame('quote', $parts[0]['type']);
    $this->assertSame('Language is the road map of a culture.', $parts[0]['text']);
    $this->assertSame('Rita Mae Brown', $parts[0]['cite']);
  }

  /**
   * A blockquote used as a section (headings, lists) stays as text.
   */
  public function testStructuredBlockquoteStaysText(): void {
    $parts = HtmlToLayoutBuilder::splitHtml('<blockquote><h3>Hours</h3><ul><li>Mon</li></ul></blockquote>');
    $this->assertSame('text', $parts[0]['type']);
    $this->assertStringContainsString('<blockquote>', $parts[0]['html']);
  }

  /**
   * The template's sample pages are recognized; real pages are not.
   */
  public function testTemplateSamplePage(): void {
    $this->assertTrue(HtmlToLayoutBuilder::isTemplateSample('<p>This page shows the various text and formatting styles offered through YaleSites Templates.</p>'));
    $this->assertFalse(HtmlToLayoutBuilder::isTemplateSample('<p>Welcome to the Modern Hebrew Program.</p>'));
  }

  /**
   * D7 block visibility paths: wildcards, alias or node path, <front>.
   */
  public function testMatchPath(): void {
    $this->assertTrue(D7Context::matchPath(['node/17', 'courses'], "courses*", FALSE));
    $this->assertTrue(D7Context::matchPath(['node/1', 'welcome'], "<front>\nabout-us", TRUE));
    $this->assertFalse(D7Context::matchPath(['node/5', 'people'], "<front>\nabout-us", FALSE));
    $this->assertTrue(D7Context::matchPath(['node/5', 'People'], "people", FALSE));
  }

}
