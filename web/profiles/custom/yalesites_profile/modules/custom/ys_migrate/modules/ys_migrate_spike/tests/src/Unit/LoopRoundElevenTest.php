<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo;

/**
 * Loop round 11 (walpole.library.yale.edu) fixes.
 *
 * @group ys_migrate_spike
 */
class LoopRoundElevenTest extends UnitTestCase {

  /**
   * A publications list leaves out categories only other Resources carry.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::otherResourceTerms
   */
  public function testOtherResourceTerms(): void {
    // Books 10 and 11 (no category); puzzles 20-21 (term 3), essays 22 (term 2),
    // one stray page-built Resource with no category (23).
    $by_node = [10 => [], 11 => [], 20 => [3], 21 => [3], 22 => [2], 23 => []];
    $this->assertSame(['exclude' => [2, 3], 'leaked' => [23]], D7Context::otherResourceTerms($by_node, [10, 11]));
    // A category a listed book carries too stays in.
    $by_node[11] = [3];
    $this->assertSame(['exclude' => [2], 'leaked' => [20, 21, 23]], D7Context::otherResourceTerms($by_node, [10, 11]));
    // Nothing else: nothing to leave out.
    $this->assertSame(['exclude' => [], 'leaked' => []], D7Context::otherResourceTerms([10 => [1]], [10]));
  }

  /**
   * D7 first and last name fields on a publications list are its authors.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::resourceListShows
   */
  public function testNameFieldsShowAuthors(): void {
    [$mode, $shown] = D7Context::resourceListShows(['fields' => [
      'field_fellowpublication_image' => ['field' => 'field_fellowpublication_image', 'type' => 'image'],
      'field_first_name' => ['field' => 'field_first_name'],
      'field_last_name' => ['field' => 'field_last_name'],
      'title' => ['field' => 'title'],
    ]]);
    $this->assertSame('portrait_grid', $mode);
    $this->assertArrayHasKey('show_authors', $shown);
    // walpole's own view: the names are excluded but drawn through the
    // fellowship year's rewrite.
    $fields = [
      'field_first_name' => ['field' => 'field_first_name', 'exclude' => 1],
      'field_last_name' => ['field' => 'field_last_name', 'exclude' => 1],
      'field_fellowpublication_image' => ['field' => 'field_fellowpublication_image', 'type' => 'image'],
      'field_fellowship_year' => ['field' => 'field_fellowship_year', 'alter' => ['alter_text' => 1, 'text' => '[field_first_name] [field_last_name] ([field_fellowship_year] Fellow)']],
      'field_publication_citation' => ['field' => 'field_publication_citation', 'exclude' => 1],
    ];
    $this->assertArrayHasKey('show_authors', D7Context::resourceListShows(['fields' => $fields])[1]);
    // Excluded and not drawn anywhere: not shown.
    $fields['field_fellowship_year']['alter']['text'] = '[field_fellowship_year] Fellow';
    $this->assertArrayNotHasKey('show_authors', D7Context::resourceListShows(['fields' => $fields])[1]);
  }

  /**
   * A publisher link's text is the publication name when nothing else is.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo::values
   */
  public function testPublisherLinkTitle(): void {
    $picks = ['link' => 'field_link_to_doi_or_publisher'];
    $items = ['field_link_to_doi_or_publisher' => [['url' => 'https://www.routledge.com/x', 'title' => 'Routledge']]];
    $this->assertSame('Routledge', ResourceInfo::values($picks, $items)['journal']);
    // A bare URL as link text isn't a name.
    $items['field_link_to_doi_or_publisher'][0]['title'] = 'https://www.routledge.com/x';
    $this->assertSame('', ResourceInfo::values($picks, $items)['journal']);
    // A link field not named for the publisher doesn't count.
    $this->assertSame('', ResourceInfo::values(['link' => 'field_doi_link'], ['field_doi_link' => [['url' => 'https://doi.org/1', 'title' => 'Read']]])['journal']);
  }

  /**
   * One hours line per paragraph is one Office Hours block.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::mergeOfficeHours
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::parseOfficeHours
   */
  public function testOfficeHoursParagraphs(): void {
    $parts = HtmlToLayoutBuilder::splitHtml("<p><strong>Library Hours</strong></p>\n<p><strong>MON - TUE</strong> 8:30 AM-4:45 PM</p>\n<p><strong>WED</strong> 10:00 AM- 4:45 PM</p>\n<p><strong>THU - FRI</strong> 8:30 AM - 4:45 PM&nbsp;</p>\n<p>&nbsp;</p>\n");
    $hours = array_values(array_filter($parts, static fn($p) => $p['type'] === 'office_hours'));
    $this->assertCount(1, $hours);
    $this->assertSame([1, 2, 3, 4, 5], array_column($hours[0]['hours'], 'day'));
    $this->assertSame(1000, $hours[0]['hours'][2]['starthours']);
    $this->assertSame(1645, $hours[0]['hours'][4]['endhours']);
    // Text between them keeps them apart.
    $apart = HtmlToLayoutBuilder::mergeOfficeHours([
      ['type' => 'office_hours', 'hours' => [['day' => 1, 'starthours' => 900, 'endhours' => 1700]]],
      ['type' => 'text', 'html' => '<p>Summer:</p>'],
      ['type' => 'office_hours', 'hours' => [['day' => 1, 'starthours' => 1000, 'endhours' => 1500]]],
    ]);
    $this->assertCount(3, $apart);
  }

  /**
   * A D7 view's own title is the list page's title unless it varies.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::plainViewTitle
   */
  public function testPlainViewTitle(): void {
    $this->assertSame('Lecture Recordings', HtmlToLayoutBuilder::plainViewTitle(' Lecture Recordings '));
    $this->assertSame('Senior Essay Library', HtmlToLayoutBuilder::plainViewTitle('Senior Essay Library'));
    $this->assertSame('', HtmlToLayoutBuilder::plainViewTitle('Publications by %1'));
    $this->assertSame('', HtmlToLayoutBuilder::plainViewTitle('[node:title] news'));
    $this->assertSame('', HtmlToLayoutBuilder::plainViewTitle(''));
  }

  /**
   * A list of one type narrowed to fixed terms, and nothing else.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::termListFilter
   */
  public function testTermListFilter(): void {
    $status = ['field' => 'status', 'value' => 1];
    $type = ['field' => 'type', 'value' => ['research_item' => 'research_item']];
    $sub = ['field' => 'field_collection_subcategories_tid', 'operator' => 'or', 'value' => ['10' => '10']];
    $this->assertSame(['types' => ['research_item'], 'tids' => [10]],
      D7Context::termListFilter(['filters' => ['status' => $status, 'type' => $type, 'field_collection_subcategories_tid' => $sub]]));
    // The display's own filters win over the default's.
    $this->assertSame(['types' => ['u_s_archive'], 'tids' => [26]],
      D7Context::termListFilter(['filters' => ['type' => ['field' => 'type', 'value' => ['u_s_archive' => 'u_s_archive']], 'tid' => ['field' => 'tid', 'operator' => 'or', 'value' => ['26' => '26']]]], ['filters' => ['type' => $type]]));
    // Exposed, contextual, other filters, two types or no term: not one.
    $this->assertNull(D7Context::termListFilter(['filters' => ['type' => $type, 'f' => ['exposed' => TRUE] + $sub]]));
    $this->assertNull(D7Context::termListFilter(['filters' => ['type' => $type, 'f' => $sub], 'arguments' => ['nid' => []]]));
    $this->assertNull(D7Context::termListFilter(['filters' => ['type' => $type, 'f' => $sub, 'title' => ['field' => 'title', 'value' => 'x']]]));
    $this->assertNull(D7Context::termListFilter(['filters' => ['type' => ['field' => 'type', 'value' => ['a' => 'a', 'b' => 'b']], 'f' => $sub]]));
    $this->assertNull(D7Context::termListFilter(['filters' => ['type' => $type]]));
  }

  /**
   * A layout's title right before a field is that field's heading.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::dsTitleBefore
   */
  public function testDsTitleBefore(): void {
    $settings = ['regions' => ['ds_content' => ['field_donate_title', 'title', 'field_add_content_', 'field_alert_content']]];
    $this->assertTrue(D7Context::dsTitleBefore($settings, 'field_add_content_'));
    $this->assertFalse(D7Context::dsTitleBefore($settings, 'field_alert_content'));
    $this->assertFalse(D7Context::dsTitleBefore($settings, 'field_donate_title'));
    $this->assertFalse(D7Context::dsTitleBefore([], 'field_add_content_'));
  }

  /**
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PublicMember::pick
   */
  public function testMemberPick(): void {
    $rows = [
      ['uid' => 18, 'name' => 'Michael Denning', 'fn' => 'Michael', 'ln' => 'Denning', 'made' => 119],
      ['uid' => 209, 'name' => 'Madeleine Han', 'fn' => 'Madeleine', 'ln' => 'Han', 'made' => 6],
      ['uid' => 208, 'name' => 'madeleine.han@yale.edu', 'fn' => 'Madeleine', 'ln' => 'Han', 'made' => 0],
      ['uid' => 40, 'name' => 'x@yale.edu', 'fn' => 'Ann', 'ln' => 'Lee', 'made' => 0],
      ['uid' => 41, 'name' => 'Ann Lee', 'fn' => 'Ann', 'ln' => 'Lee', 'made' => 0],
    ];
    $this->assertSame([18, 209, 41], \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PublicMember::pick($rows));
    $this->assertTrue(\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PublicMember::listsByAuthor(['arguments' => ['uid' => ['id' => 'uid', 'table' => 'node', 'field' => 'uid']]]));
    $this->assertFalse(\Drupal\ys_migrate_spike\Plugin\migrate\process\spike\PublicMember::listsByAuthor(['arguments' => ['tid' => ['field' => 'tid']], 'fields' => ['uid' => ['field' => 'uid']]]));
  }

}
