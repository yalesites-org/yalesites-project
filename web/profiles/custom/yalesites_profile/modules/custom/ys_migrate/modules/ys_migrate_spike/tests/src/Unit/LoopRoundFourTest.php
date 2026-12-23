<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ListLabel;

/**
 * Loop round 4 (EPE minors): initials in bold titles, list-key group labels.
 *
 * @group ys_migrate_spike
 */
class LoopRoundFourTest extends UnitTestCase {

  /**
   * A bold line with a middle initial is a heading like its sibling.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::fakeHeadingLine
   */
  public function testMiddleInitialIsNotPunctuation(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?><div><p id="a"><strong>The Robert H. Litowitz Lecture Series</strong></p><p id="b"><strong>Thanks. See you soon</strong></p><p id="c"><strong>Dr. Smith</strong></p></div>');
    $this->assertNotNull(HtmlToLayoutBuilder::fakeHeadingLine($doc->getElementById('a'), FALSE, TRUE));
    // A real sentence break still rules a line out.
    $this->assertNull(HtmlToLayoutBuilder::fakeHeadingLine($doc->getElementById('b'), FALSE, TRUE));
    // Only a single capital between words counts as an initial.
    $this->assertNull(HtmlToLayoutBuilder::fakeHeadingLine($doc->getElementById('c'), FALSE, TRUE));
  }

  /**
   * A people group keyed by a list value is headed by the label D7 shows.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ListLabel::label
   */
  public function testPeopleGroupLabel(): void {
    $epe = ['Faculty' => 'Faculty', 'Postdocs' => 'Postdocs and Fellows', 'Staff' => 'Staff'];
    $this->assertSame('Postdocs and Fellows', ListLabel::label('Postdocs', $epe));
    $this->assertSame('Faculty', ListLabel::label('Faculty', $epe));
    $this->assertSame('Primary Faculty', ListLabel::label('Primary Faculty', []));
  }

}
