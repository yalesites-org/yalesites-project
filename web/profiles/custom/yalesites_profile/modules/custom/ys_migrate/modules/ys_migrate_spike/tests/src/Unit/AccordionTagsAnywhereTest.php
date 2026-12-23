<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Accordion-tags-anywhere (Michael, Nursing notes board, 2026-12-21).
 *
 * @group ys_migrate_spike
 */
class AccordionTagsAnywhereTest extends UnitTestCase {

  /**
   * Nursing's Master of Nursing page: the shortcode sits in a spacing box.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::liftAccordionWrappers
   */
  public function testShortcodeInABoxBecomesAnAccordion(): void {
    $html = '<p>Intro.</p><div style="margin-top:20px;"><p>[accordion]</p><h2>Pathways Forward</h2><ul><li>Practice as a registered nurse</li></ul><h2>Who Can Apply</h2><p>Anyone with a degree.</p><p>[/accordion]</p></div><p>After.</p>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $acc = array_values(array_filter($parts, static fn($p) => $p['type'] === 'accordion'));
    $this->assertCount(1, $acc);
    $this->assertSame(['Pathways Forward', 'Who Can Apply'], array_column($acc[0]['items'], 'heading'));
    $this->assertStringNotContainsString('[accordion]', json_encode($parts));
    // Nursing build: a page photo placed above the text is not a people column.
    $parts = HtmlToLayoutBuilder::splitHtml('<p><img src="/sites/default/files/mn.jpg" alt=""></p>' . $html);
    $this->assertCount(1, array_filter($parts, static fn($p) => $p['type'] === 'accordion'));
  }

  /**
   * Nursing's advisory board page: beside a people column, the View wins.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::liftAccordionWrappers
   */
  public function testShortcodeBesidePeopleColumnStays(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="r"><div class="row"><div class="grid-3"><img src="a.jpg" alt="Jane Doe"></div><div class="grid-9">[accordion]<h3>Jane Doe</h3><p>Bio.</p>[/accordion]</div></div></div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $root = $doc->getElementById('r');
    $this->assertSame(0, HtmlToLayoutBuilder::liftAccordionWrappers($root));
    $this->assertSame(1, (new \DOMXPath($doc))->query('//div[@class="grid-9"]')->length);
  }

  /**
   * Nested boxes lift until the shortcode is at the top.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::liftAccordionWrappers
   */
  public function testNestedBoxesLift(): void {
    $doc = new \DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="r"><section><div><p>[accordion]</p><h3>A</h3><p>a</p><p>[/accordion]</p></div></section></div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    $root = $doc->getElementById('r');
    $this->assertSame(2, HtmlToLayoutBuilder::liftAccordionWrappers($root));
    $this->assertSame('p', $root->firstChild->nodeName);
  }

}
