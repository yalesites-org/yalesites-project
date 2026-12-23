<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop round 5 (wgss): footer address lines keep single line breaks.
 *
 * @group ys_migrate_spike
 */
class FooterTextBreaksTest extends UnitTestCase {

  /**
   * No newline is left after a break; paragraph breaks are untouched.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::footerTextBreaks
   */
  public function testFooterTextBreaks(): void {
    $this->assertSame(
      "<p><strong>Postal Address:</strong><br>Yale University<br />P.O. Box 208319</p>\r\n<p>Room 315</p>",
      HtmlToLayoutBuilder::footerTextBreaks("<p><strong>Postal Address:</strong><br>\r\nYale University<br />\n  P.O. Box 208319</p>\r\n<p>Room 315</p>")
    );
    $this->assertSame('Plain line one', HtmlToLayoutBuilder::footerTextBreaks('Plain line one'));
  }

}
