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
    $grant_default = [
      'filters' => [
        'status' => ['field' => 'status', 'table' => 'node', 'value' => 1],
        'type' => ['field' => 'type', 'table' => 'node', 'operator' => 'in', 'value' => ['news' => 'news']],
        'field_type_value' => ['field' => 'field_type_value', 'table' => 'field_data_field_type', 'operator' => 'or', 'value' => ['Public Humanities Grant' => 'Public Humanities Grant']],
      ],
    ];
    $this->assertSame([['field' => 'field_type', 'column' => 'value', 'values' => ['Public Humanities Grant']]],
      D7Context::viewFieldFilters($grant_default, ['path' => 'grant-news']));

    $news_default = [
      'filters' => [
        'type' => ['field' => 'type', 'table' => 'node', 'value' => ['news' => 'news']],
        'status' => ['field' => 'status', 'table' => 'node', 'value' => '1'],
      ],
    ];
    $this->assertSame([], D7Context::viewFieldFilters($news_default, ['path' => 'news']));
    $publications = [
      'path' => 'publications',
      'filters' => $news_default['filters'] + [
        'field_type_value' => ['field' => 'field_type_value', 'table' => 'field_data_field_type', 'operator' => 'or', 'value' => ['Publications' => 'Publications']],
      ],
    ];
    $this->assertSame([['field' => 'field_type', 'column' => 'value', 'values' => ['Publications']]],
      D7Context::viewFieldFilters($news_default, $publications));

    // A term filter keeps its term IDs; "is not" and exposed filters don't
    // limit the list.
    $this->assertSame([['field' => 'field_topic', 'column' => 'tid', 'values' => ['12', '14']]], D7Context::viewFieldFilters([], [
      'filters' => [
      ['field' => 'field_topic_tid', 'operator' => 'or', 'value' => [12 => 12, 14 => 14]],
      ['field' => 'field_type_value', 'operator' => 'not', 'value' => ['Events' => 'Events']],
      ['field' => 'field_region_tid', 'operator' => 'or', 'exposed' => TRUE, 'value' => [3 => 3]],
      ],
    ]));
  }

  /**
   * Global Justice /people: lists of D7 accounts and people with no type filter.
   *
   * The D7 page body is empty; D7 showed three Views blocks (yalesite66,
   * node 80). "people" is a view of D7 accounts filtered on the user field
   * "People type is Director" (or "Current Fellows"); "people_past_fellows"
   * a view of people_directory nodes filtered only on field_people_type_dl.
   * Neither has a content type filter, so they weren't read as profile lists
   * and came over as an image grid. Display options as stored.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::filterFields
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::listsPeople
   */
  public function testPeopleViewsWithNoTypeFilterAreProfileLists(): void {
    $people_type = static fn(string $v) => [
      'field_people_type_value' => [
        'id' => 'field_people_type_value',
        'table' => 'field_data_field_people_type',
        'field' => 'field_people_type_value',
        'operator' => 'or',
        'value' => [$v => $v],
        'exposed' => FALSE,
      ],
    ];
    $default = ['title' => 'Current Fellows', 'filters' => $people_type('Postdoctoral Associate')];
    $block_1 = ['title' => 'Director', 'filters' => $people_type('Director')];
    $this->assertSame(['field_people_type'], D7Context::filterFields($default, $block_1));
    // block_2 has no filters of its own: the default's apply.
    $this->assertSame(['field_people_type'], D7Context::filterFields($default, ['title' => 'Postdoctoral Associate']));
    $past_default = ['filters' => ['status' => ['field' => 'status', 'table' => 'node', 'value' => 1]]];
    $past_block = [
      'filters' => [
        'field_people_type_dl_value_1' => [
          'field' => 'field_people_type_dl_value',
          'table' => 'field_data_field_people_type_dl',
          'value' => ['Past Fellows' => 'Past Fellows'],
        ],
      ],
    ];
    $this->assertSame(['field_people_type_dl'], D7Context::filterFields($past_default, $past_block));
    $this->assertSame([], D7Context::filterFields($past_default, []));

    $map = ['news' => 'post', 'people_directory' => 'profile'];
    // The field is on D7 accounts (field_config_instance entity_type user).
    $this->assertTrue(D7Context::listsPeople(['user'], $map));
    $this->assertTrue(D7Context::listsPeople(['people_directory'], $map));
    $this->assertFalse(D7Context::listsPeople(['news'], $map));
    $this->assertFalse(D7Context::listsPeople(['people_directory', 'page'], $map));
    $this->assertFalse(D7Context::listsPeople([], $map));
  }

  /**
   * Global Justice homepage: the slide link "www.academicsstand.org".
   *
   * D7 stored the first slide's link without a scheme (yalesite66,
   * rotating_feature). The Grand Hero already added one; the Image Banner
   * caption wrote it as is, a link to /www.academicsstand.org.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::slideLink
   */
  public function testSlideLinkWithNoSchemeIsAnOutsideLink(): void {
    $this->assertSame('http://www.academicsstand.org', HtmlToLayoutBuilder::slideLink(' www.academicsstand.org '));
    $this->assertSame('http://bit.ly/x', HtmlToLayoutBuilder::slideLink('bit.ly/x'));
    $this->assertSame('https://globaljustice.yale.edu/', HtmlToLayoutBuilder::slideLink('https://globaljustice.yale.edu/'));
    $this->assertSame('/people', HtmlToLayoutBuilder::slideLink('/people'));
    $this->assertSame('', HtmlToLayoutBuilder::slideLink(''));
    $plan = HtmlToLayoutBuilder::slideBlock(['title' => 'Image 1', 'caption' => 'Academics Stand Against Poverty: mobilizing the resources and capabilities of academics to accelerate the end of poverty.', 'link' => 'www.academicsstand.org', 'link_text' => '']);
    $this->assertSame('grand_hero', $plan['type']);
    $this->assertSame('http://www.academicsstand.org', $plan['link']);
  }

}
