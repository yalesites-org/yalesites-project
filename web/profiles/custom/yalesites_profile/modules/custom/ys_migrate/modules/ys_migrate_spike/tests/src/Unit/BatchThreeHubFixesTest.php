<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Fixtures for the bugs found on the batch-3 review hub (2026-11-01).
 *
 * @group ys_migrate_spike
 */
class BatchThreeHubFixesTest extends UnitTestCase {

  /**
   * The text HTML of a split, whitespace squeezed.
   */
  private static function text(string $html): string {
    $parts = HtmlToLayoutBuilder::splitHtml($html, 'd7');
    return preg_replace('/\s+/', ' ', implode('', array_map(static fn($p) => $p['html'] ?? '', $parts)));
  }

  /**
   * Environmental Humanities archived courses: a link around a lone &nbsp;.
   *
   * The D7 line as stored (yalesite900, node 1946). The empty link showed a
   * second download icon beside the "Environmental Humanities Courses" one.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testLinkWithNoWordsIsUnwrapped(): void {
    $html = '<p><a href="/sites/default/files/files/Fall%202019%20Photos.pdf"><span>Fall 2019&nbsp;</span></a>'
      . '<a href="https://environmentalhumanities.yale.edu/sites/default/files/files/Spring%202019%20with%20Photos.pdf">Environmental Humanities Courses</a>'
      . '<span><a href="/sites/default/files/files/Fall%202019%20Photos.pdf">&nbsp;</a>(PDF&nbsp;of Undergraduate and Graduate listings)</span></p>';
    $out = self::text($html);
    $this->assertSame(2, substr_count($out, '<a '));
    $this->assertSame(1, substr_count($out, '(PDF'));
    $this->assertStringContainsString("<span> (PDF", $out);
    $this->assertContains('Link with no words unwrapped (it showed a stray link or file icon)', HtmlToLayoutBuilder::splitNotes());
  }

  /**
   * Named anchors and icon-font links keep their link.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::splitHtml
   */
  public function testLinksWithAFaceStay(): void {
    $out = self::text('<p><a name="top"></a>Intro'
      . ' <a href="https://twitter.com/x"><i class="fa fa-twitter"></i></a> <a href="/b.pdf">Words</a></p>');
    $this->assertStringContainsString('<a href="https://twitter.com/x">', $out);
    $this->assertStringContainsString('<a href="/b.pdf">Words</a>', $out);
    $this->assertNotContains('Link with no words unwrapped (it showed a stray link or file icon)', HtmlToLayoutBuilder::splitNotes());
  }

  /**
   * Environmental Humanities /grant-news and /publications: field filters.
   *
   * The display options as stored (yalesite900, views grant_news and news):
   * grant_news-page inherits the default's "Type is Public Humanities Grant"
   * filter; news-page_1 (/publications) overrides it with "Publications".
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::viewFieldFilters
   */
  public function testViewFieldFiltersFollowTheDisplay(): void {
    $grant_default = ['filters' => [
      'status' => ['field' => 'status', 'table' => 'node', 'value' => 1],
      'type' => ['field' => 'type', 'table' => 'node', 'operator' => 'in', 'value' => ['news' => 'news']],
      'field_type_value' => ['field' => 'field_type_value', 'table' => 'field_data_field_type', 'operator' => 'or', 'value' => ['Public Humanities Grant' => 'Public Humanities Grant']],
    ]];
    $this->assertSame([['field' => 'field_type', 'column' => 'value', 'values' => ['Public Humanities Grant']]],
      D7Context::viewFieldFilters($grant_default, ['path' => 'grant-news']));

    $news_default = ['filters' => [
      'type' => ['field' => 'type', 'table' => 'node', 'value' => ['news' => 'news']],
      'status' => ['field' => 'status', 'table' => 'node', 'value' => '1'],
    ]];
    $this->assertSame([], D7Context::viewFieldFilters($news_default, ['path' => 'news']));
    $publications = ['path' => 'publications', 'filters' => $news_default['filters'] + [
      'field_type_value' => ['field' => 'field_type_value', 'table' => 'field_data_field_type', 'operator' => 'or', 'value' => ['Publications' => 'Publications']],
    ]];
    $this->assertSame([['field' => 'field_type', 'column' => 'value', 'values' => ['Publications']]],
      D7Context::viewFieldFilters($news_default, $publications));

    // A term filter keeps its term IDs; "is not" and exposed filters don't
    // limit the list.
    $this->assertSame([['field' => 'field_topic', 'column' => 'tid', 'values' => ['12', '14']]], D7Context::viewFieldFilters([], ['filters' => [
      ['field' => 'field_topic_tid', 'operator' => 'or', 'value' => [12 => 12, 14 => 14]],
      ['field' => 'field_type_value', 'operator' => 'not', 'value' => ['Events' => 'Events']],
      ['field' => 'field_region_tid', 'operator' => 'or', 'exposed' => TRUE, 'value' => [3 => 3]],
    ]]));
  }

}
