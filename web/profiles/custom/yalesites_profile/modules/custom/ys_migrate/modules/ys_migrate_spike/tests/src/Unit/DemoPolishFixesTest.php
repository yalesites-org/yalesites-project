<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Converter fixes from the Frank demo polish board (Michael, 2026-12-08).
 *
 * @group ys_migrate_spike
 */
class DemoPolishFixesTest extends UnitTestCase {

  /**
   * Archaeology /people: a department block's heading.
   *
   * D7 blocks titled <none> fall back to the view display's title, then to
   * the people type they filter on.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::groupBlockHeading
   */
  public function testGroupBlockHeading(): void {
    $this->assertSame('Anthropology', D7Context::groupBlockHeading('<none>', 'Anthropology', ['Anthropology']));
    $this->assertSame('Faculty of Medicine', D7Context::groupBlockHeading('Faculty of Medicine', 'People', ['School of Medicine']));
    $this->assertSame('School of Medicine', D7Context::groupBlockHeading('', '', ['School of Medicine']));
    $this->assertSame('History &amp; Art', htmlspecialchars(D7Context::groupBlockHeading('', 'History &amp; Art', ['x'])));
  }

  /**
   * Archaeology /people: emeritus and retired groups go last.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::emeritusLast
   */
  public function testEmeritusLast(): void {
    $groups = [
      ['heading' => 'Anthropology', 'types' => ['Anthropology']],
      ['heading' => 'Emeritus/Retired', 'types' => ['Emeritus Professors']],
      ['heading' => 'Classics', 'types' => ['Classics']],
    ];
    $this->assertSame(['Anthropology', 'Classics', 'Emeritus/Retired'], array_column(D7Context::emeritusLast($groups), 'heading'));
  }

  /**
   * Environmental Humanities /about/programs: image-and-link tiles are cards.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields::tileHtml
   */
  public function testImageLinkTileIsACard(): void {
    $html = '<div data-spike-cards="">'
      . ExtraFields::tileHtml('http://effy.yale.edu/', 'Environmental Film Festival at Yale', 'public://programs/effy logo.png', '')
      . ExtraFields::tileHtml('http://fore.yale.edu/', '', 'public://fore.jpg', 'FORE')
      . ExtraFields::tileHtml('http://frankeprogram.yale.edu/', 'Franke Program', 'public://franke.jpg', '')
      . '</div>';
    $parts = HtmlToLayoutBuilder::splitHtml($html);
    $this->assertSame('cards', $parts[0]['type']);
    $cards = $parts[0]['cards'];
    $this->assertCount(3, $cards);
    $this->assertSame('Environmental Film Festival at Yale', $cards[0]['heading']);
    $this->assertSame('http://effy.yale.edu/', $cards[0]['href']);
    $this->assertSame('/sites/default/files/programs/effy%20logo.png', $cards[0]['img']['src']);
    // No link words: the site address stands in.
    $this->assertSame('fore.yale.edu', $cards[1]['heading']);
    $this->assertSame('', $cards[0]['text']);
  }

  /**
   * Chubb homepage News: a list of some post types is filtered to them.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::postTypeSubset
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::typesArePosts
   */
  public function testPostTypeSubset(): void {
    $map = ['news' => 'post', 'fellows' => 'post', 'page' => 'page'];
    $counts = ['news' => 22, 'fellows' => 306, 'page' => 10];
    $this->assertSame(['news'], D7Context::postTypeSubset(['news'], $map, $counts));
    $this->assertSame(['fellows'], D7Context::postTypeSubset(['fellows'], $map, $counts));
    // Every post type: no filter needed.
    $this->assertSame([], D7Context::postTypeSubset(['news', 'fellows'], $map, $counts));
    // A post type with no published items doesn't count as "other".
    $this->assertSame([], D7Context::postTypeSubset(['news'], $map, ['news' => 22, 'fellows' => 0]));
    $this->assertSame([], D7Context::postTypeSubset(['page'], $map, $counts));
    $this->assertTrue(D7Context::typesArePosts(['fellows'], $map));
    $this->assertFalse(D7Context::typesArePosts([], $map));
  }

  /**
   * Chubb Fellows pages: what each D7 display says about its list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::viewListShape
   */
  public function testViewListShape(): void {
    $alpha = D7Context::viewListShape([
      'sorts' => ['field_last_name_value' => ['field' => 'field_last_name_value', 'order' => 'ASC']],
      'pager' => ['type' => 'some', 'options' => ['items_per_page' => '0']],
      'style_options' => ['grouping' => []],
      'filters' => ['type' => ['table' => 'node', 'field' => 'type', 'value' => ['fellows' => 'fellows']]],
    ]);
    $this->assertSame('field_last_name', $alpha['order_field']);
    $this->assertSame('', $alpha['group_field']);
    $this->assertSame(0, $alpha['limit']);
    $this->assertSame([], $alpha['field_filters']);

    $by_date = D7Context::viewListShape([
      'sorts' => ['field_year_date_value2' => ['field' => 'field_year_date_value2', 'order' => 'DESC']],
      'style_options' => ['grouping' => [['field' => 'field_year_date']]],
      'filters' => [
        'field_current_chubb_fellow_value' => ['table' => 'field_data_field_current_chubb_fellow', 'field' => 'field_current_chubb_fellow_value', 'operator' => 'not', 'value' => ['1' => '1']],
        'field_year_date_value' => ['table' => 'field_data_field_year_date', 'field' => 'field_year_date_value', 'operator' => '=', 'value' => ['min' => NULL, 'max' => NULL, 'value' => NULL]],
      ],
    ]);
    $this->assertSame('', $by_date['order_field']);
    $this->assertSame('field_year_date', $by_date['group_field']);
    $this->assertSame('year', $by_date['group_label']);
    $this->assertSame([['field' => 'field_current_chubb_fellow', 'column' => 'value', 'values' => ['1'], 'not' => TRUE]], $by_date['field_filters']);

    $current = D7Context::viewListShape(['pager' => ['type' => 'some', 'options' => ['items_per_page' => '1']]]);
    $this->assertSame(1, $current['limit']);
  }

  /**
   * Chubb Fellows pages: name-sorted and year-grouped lists of links.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::groupedLinksHtml
   */
  public function testGroupedLinksHtml(): void {
    $rows = [
      ['title' => 'Katie Ledecky', 'href' => '/k', 'key' => 'ledecky katie ledecky', 'group' => '2025-09-01T00:00:00'],
      ['title' => 'Tom Steyer', 'href' => '/t', 'key' => 'steyer tom steyer', 'group' => '2026-09-01T00:00:00'],
      ['title' => 'John Lewis', 'href' => '/j', 'key' => 'lewis john lewis', 'group' => '2025-01-01T00:00:00'],
    ];
    $az = D7Context::groupedLinksHtml($rows, FALSE);
    $this->assertSame('<h2>L</h2><ul><li><a href="/k">Katie Ledecky</a></li><li><a href="/j">John Lewis</a></li></ul><h2>S</h2><ul><li><a href="/t">Tom Steyer</a></li></ul>', $az);
    $years = D7Context::groupedLinksHtml($rows, TRUE);
    $this->assertStringStartsWith('<h2>2026</h2><ul><li><a href="/t">Tom Steyer</a></li></ul><h2>2025</h2>', $years);
    $this->assertStringContainsString('<li><a href="/k">Katie Ledecky</a></li><li><a href="/j">John Lewis</a></li>', $years);
  }

  /**
   * Faculty homepage: Panels panes read top, columns left to right, bottom.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::panelsOrder
   */
  public function testPanelsOrder(): void {
    $rows = [
      ['panel' => 'bottom', 'type' => 'block', 'subtype' => 'views-news-block', 'conf' => []],
      ['panel' => 'left', 'type' => 'block', 'subtype' => 'block-8', 'conf' => []],
      ['panel' => 'right', 'type' => 'block', 'subtype' => 'block-5', 'conf' => []],
      ['panel' => 'top', 'type' => 'custom', 'subtype' => 'custom', 'conf' => []],
      ['panel' => 'left', 'type' => 'custom', 'subtype' => 'second-left', 'conf' => []],
    ];
    $this->assertSame(['custom', 'block-8', 'second-left', 'block-5', 'views-news-block'], array_column(D7Context::panelsOrder($rows), 'subtype'));
  }

  /**
   * Faculty /faculty-demographics: a Power BI iframe matches by its src.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::embedCandidates
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::modernCalendarEmbed
   */
  public function testEmbedCandidates(): void {
    $pbi = '<iframe title="Faculty" width="100%" height="600" src="https://app.powerbi.com/view?r=eyJrIjoi&amp;pageName=x" frameborder="0" allowFullScreen="true"></iframe>';
    $c = HtmlToLayoutBuilder::embedCandidates($pbi);
    $this->assertSame($pbi, $c[0]);
    $this->assertSame('https://app.powerbi.com/view?r=eyJrIjoi&pageName=x', $c[1]);
    $this->assertMatchesRegularExpression('/^https:\/\/app\.powerbi\.com\/(?<type>view|reportEmbed)(?<form_params>\?.+)/', $c[1]);
    // Protocol-relative and unquoted sources; http becomes https.
    $this->assertSame('https://yalesurvey.ca1.qualtrics.com/jfe/form/SV_1', HtmlToLayoutBuilder::embedCandidates('<iframe src=//yalesurvey.ca1.qualtrics.com/jfe/form/SV_1 width=600></iframe>')[1]);
    $this->assertSame('https://app.powerbi.com/view?r=1', HtmlToLayoutBuilder::embedCandidates('<iframe src="http://app.powerbi.com/view?r=1"></iframe>')[1]);
    // Old Google Calendar address.
    $cal = HtmlToLayoutBuilder::embedCandidates('<iframe src="https://www.google.com/calendar/embed?src=x%40gmail.com" width="800"></iframe>')[0];
    $this->assertStringContainsString('src="https://calendar.google.com/calendar/embed?src=x%40gmail.com"', $cal);
  }

  /**
   * Archaeology homepage: links to the site's own domain are site links.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::ownSitePattern
   */
  public function testOwnSitePattern(): void {
    $p = HtmlToLayoutBuilder::ownSitePattern('archaeology.yale.edu');
    foreach (['https://archaeology.yale.edu/doctoral-program', 'http://www.archaeology.yale.edu/doctoral-program', 'https://WWW.archaeology.yale.edu/doctoral-program'] as $u) {
      $this->assertSame(1, preg_match($p, $u, $m), $u);
      $this->assertSame($u, $m[0]);
      $this->assertSame('/doctoral-program', $m[1]);
    }
    preg_match($p, 'https://archaeology.yale.edu/masters?tab=2#apply', $m);
    $this->assertSame('/masters', $m[1]);
    $this->assertSame('?tab=2#apply', $m[2]);
    $this->assertSame(0, preg_match($p, 'https://anthropology.yale.edu/'));
    // Another host that starts the same is never a whole match (callers check $m[0] is the whole URI).
    preg_match($p, 'https://archaeology.yale.edu.example.com/x', $m);
    $this->assertNotSame('https://archaeology.yale.edu.example.com/x', $m[0] ?? '');
  }

  /**
   * Archaeology header: a Yale blue band filling most of a white header.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::headerColor
   */
  public function testHeaderColor(): void {
    [$c] = HtmlToLayoutBuilder::headerColor('rgb(255, 255, 255)', ['color' => 'rgb(3, 53, 106)', 'share' => 0.56]);
    $this->assertSame('rgb(3, 53, 106)', $c);
    // A thin band (a 4px stripe) doesn't count.
    [$c] = HtmlToLayoutBuilder::headerColor('rgb(255, 255, 255)', ['color' => 'rgb(3, 53, 106)', 'share' => 0.03]);
    $this->assertSame('rgb(255, 255, 255)', $c);
    // A light band never darkens it; a dark header keeps its own color.
    [$c] = HtmlToLayoutBuilder::headerColor('rgb(255, 255, 255)', ['color' => 'rgb(249, 249, 249)', 'share' => 0.9]);
    $this->assertSame('rgb(255, 255, 255)', $c);
    [$c] = HtmlToLayoutBuilder::headerColor('rgb(34, 34, 34)', ['color' => 'rgb(3, 53, 106)', 'share' => 0.9]);
    $this->assertSame('rgb(34, 34, 34)', $c);
    // Older probes have no fill.
    [$c] = HtmlToLayoutBuilder::headerColor('rgb(0, 53, 107)', NULL);
    $this->assertSame('rgb(0, 53, 107)', $c);
  }

  /**
   * CBB "Useful Resources": links each wrapped in a heading are a link list.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::linkListLinks
   */
  public function testHeadingWrappedLinks(): void {
    $links = HtmlToLayoutBuilder::linkListLinks('<h5><a href="https://medicine.yale.edu/bbs/">Biological and biomedical sciences (BBS)</a></h5>'
      . "\n<h5><a href=\"https://gsas.yale.edu/\">Yale Graduate School (GSAS)</a></h5>");
    $this->assertSame(['Biological and biomedical sciences (BBS)', 'Yale Graduate School (GSAS)'], array_column($links, 'title'));
    // A real heading after the links still means two groups.
    $this->assertSame([], HtmlToLayoutBuilder::linkListLinks('<ul><li><a href="/a">A</a></li></ul><h3>Related sites</h3><ul><li><a href="/b">B</a></li></ul>'));
    // A box title above the links still goes.
    $this->assertSame(['A'], array_column(HtmlToLayoutBuilder::linkListLinks('<h3>Resources</h3><p><a href="/a">A</a></p>'), 'title'));
  }

}
