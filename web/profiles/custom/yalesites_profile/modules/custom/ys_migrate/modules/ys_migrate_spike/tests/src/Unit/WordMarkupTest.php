<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Word and IE conditional markup in pasted HTML (hub fix, 2026-10-29).
 *
 * @group ys_migrate_spike
 */
class WordMarkupTest extends UnitTestCase {

  /**
   * A Word-pasted bulleted list and an mso comment, as on a batch-2 page.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::wordConditionals
   */
  public function testWordListAndMsoComment(): void {
    $html = '<!--[if gte mso 9]><xml><w:WordDocument><w:View>Normal</w:View></w:WordDocument></xml><![endif]-->'
      . '<p class="MsoListParagraph"><![if !supportLists]><span style="font-family:Symbol">&middot;<span>&nbsp;&nbsp;&nbsp; </span></span><![endif]>Biblical Hebrew I</p>'
      . '<p class="MsoListParagraph"><![if !supportLists]><span>o<span>&nbsp; </span></span><![endif]>Modern Hebrew</p>'
      . '<p class="MsoListParagraph"><![if !supportLists]><span>1.<span>&nbsp; </span></span><![endif]>Apply by May 1</p>'
      . '<p>Contact<![if !supportLineBreakNewLine]><br><![endif]> us</p>';
    $this->assertSame('<p class="MsoListParagraph">Biblical Hebrew I</p>'
      . '<p class="MsoListParagraph">Modern Hebrew</p>'
      . '<p class="MsoListParagraph"><span>1.<span>&nbsp; </span></span>Apply by May 1</p>'
      . '<p>Contact<br> us</p>',
      HtmlToLayoutBuilder::wordConditionals($html));
  }

  /**
   * IE wrappers: hidden content goes, revealed content stays.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::wordConditionals
   */
  public function testIeConditionals(): void {
    $this->assertSame('<p>Hello</p><p>Modern</p>',
      HtmlToLayoutBuilder::wordConditionals('<!--[if lt IE 9]><p>Old IE</p><![endif]--><p>Hello</p><!--[if gte IE 9]><!--><p>Modern</p><!--<![endif]-->'));
    $plain = '<p>No Word markup <!-- a note --> here</p>';
    $this->assertSame($plain, HtmlToLayoutBuilder::wordConditionals($plain));
  }

}
