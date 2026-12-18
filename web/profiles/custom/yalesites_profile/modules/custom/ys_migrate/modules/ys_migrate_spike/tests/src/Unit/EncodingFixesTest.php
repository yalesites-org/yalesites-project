<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Overnight Dec 16: text comes over exactly as D7 shows it.
 *
 * @group ys_migrate_spike
 * @coversDefaultClass \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder
 */
class EncodingFixesTest extends UnitTestCase {

  /**
   * Odonnelllab /publications: a citation's title had raw entities in it.
   *
   * @covers ::citationHtmlTitle
   */
  public function testCitationTitleFromHtmlDecodesEntities(): void {
    // The D7 body of the citation, as the list plan has it (no parsed title).
    $html = '<span style="margin:0px; padding:0px; border:0px">Michael P. O&rsquo;Donnell</span>, Bennett W. Fox, Pin-Hao Chao, Frank C. Schroeder and Piali Sengupta.&nbsp;<a href="https://www.biorxiv.org/content/10.1101/735845v1">A</a><a href="https://www.nature.com/articles/s41586-020-2395-5">&nbsp;neurotransmitter produced by gut bacteria modulates host sensory behavior</a>.&nbsp;Nature, 2020.&nbsp;';
    $title = HtmlToLayoutBuilder::citationHtmlTitle($html);
    $this->assertSame("Michael P. O\u{2019}Donnell, Bennett W. Fox, Pin-Hao Chao, Frank C. Schroeder and Piali Sengupta. A neurotransmitter produced by gut bacteria modulates host sensory behavior. Nature, 2020.", $title);
    $this->assertStringNotContainsString('&', $title);
  }

}
