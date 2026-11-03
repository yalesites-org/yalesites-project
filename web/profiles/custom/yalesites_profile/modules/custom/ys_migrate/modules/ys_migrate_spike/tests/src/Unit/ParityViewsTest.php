<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for the content parity scan fixes (Green Chemistry, 2026-11-03).
 *
 * @group ys_migrate_spike
 */
class ParityViewsTest extends UnitTestCase {

  /**
   * Green Chemistry /education/yale-university-courses: "F&amp;amp;ES".
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::plainHeading
   */
  public function testCardHeadingIsPlainText(): void {
    // A D7 title as stored: the theme escapes it once, so it stays raw.
    $this->assertSame('F&ES 950a Life Cycle Assessment Practicum', HtmlToLayoutBuilder::plainHeading('F&ES 950a Life Cycle Assessment Practicum'));
    // A title D7 kept escaped, or with markup, comes back as its words.
    $this->assertSame('F&ES 885b/ENVE 360b', HtmlToLayoutBuilder::plainHeading('F&amp;ES 885b/ENVE 360b'));
    $this->assertSame('Stephanie S. O’Malley', HtmlToLayoutBuilder::plainHeading(" <em>Stephanie S. O&rsquo;Malley</em>\n"));
    $this->assertSame('R&D <beta>', HtmlToLayoutBuilder::plainHeading('R&amp;D &lt;beta&gt;'));
  }

}
