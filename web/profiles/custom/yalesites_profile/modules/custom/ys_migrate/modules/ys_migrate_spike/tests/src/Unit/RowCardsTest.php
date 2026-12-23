<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Picture-and-link table rows become Custom Cards (loop 2026-12-21, mbb /wellness).
 *
 * @group ys_migrate_spike
 */
class RowCardsTest extends UnitTestCase {

  /**
   * MBB's Wellness table: one card per link, its own photo, D7's order.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::rowCards
   */
  public function testWellnessRowsAreCards(): void {
    $html = '<p><em>Wellness</em> is a process.</p><table border="1" style="width:500px"><tbody>'
      . '<tr><td><p>&nbsp;</p><p><a href="/node/555"><img alt="" src="/sites/default/files/images/heart.jpg" style="width:400px"></a></p></td><td><p>&nbsp;</p><p><a href="/node/555">Advocating for Diversity</a></p></td></tr>'
      . '<tr><td><a href="https://mbb.yale.edu/wellness/being-well-yale"><img alt="" src="/sites/default/files/images/breathe.jpg"></a></td><td><a href="https://mbb.yale.edu/wellness/being-well-yale">Being Well at Yale</a></td></tr>'
      . '<tr><td><p><a href="https://mbb.yale.edu/wellness/inspiring-self-care"><img alt="" src="/sites/default/files/images/self-care.jpg"></a></p><p><a href="https://lgbtq.yale.edu/"><img alt="" src="/sites/default/files/images/LGBTQ.jpg"></a></p></td>'
      . '<td><p><a href="https://mbb.yale.edu/wellness/inspiring-self-care">Inspiring Self-Care</a></p><p><a href="https://lgbtq.yale.edu/">LGBTQ Resources</a></p></td></tr>'
      . '<tr><td><a href="/wellness/covid-19#overlay-context=wellness"><img alt="" src="/sites/default/files/images/covid.jpg"></a></td><td><a href="/wellness/covid-19">COVID-19</a></td></tr>'
      . '<tr><td>&nbsp;</td><td>&nbsp;</td></tr></tbody></table>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $cards = array_values(array_filter($parts, static fn($p) => $p['type'] === 'cards'));
    $this->assertCount(1, $cards);
    $this->assertSame(['Advocating for Diversity', 'Being Well at Yale', 'Inspiring Self-Care', 'LGBTQ Resources', 'COVID-19'], array_column($cards[0]['cards'], 'heading'));
    $this->assertSame('/sites/default/files/images/LGBTQ.jpg', $cards[0]['cards'][3]['img']['src']);
    $this->assertSame('/sites/default/files/images/covid.jpg', $cards[0]['cards'][4]['img']['src']);
  }

  /**
   * A people table (photo, name, title, email) keeps its columns.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::rowCards
   */
  public function testPeopleTableIsNotCards(): void {
    $row = '<tr><td><img src="/a.jpg"></td><td><a href="/people/a">Ann Lee</a><br>Professor of Chemistry<br>ann.lee@yale.edu</td></tr>';
    $parts = HtmlToLayoutBuilder::splitHtml('<table>' . str_repeat($row, 3) . '</table>');
    $this->assertNotContains('cards', array_column($parts, 'type'));
  }

}
