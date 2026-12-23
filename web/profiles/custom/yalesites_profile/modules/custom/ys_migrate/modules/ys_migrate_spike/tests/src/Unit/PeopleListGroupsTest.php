<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Grouped D7 people lists (loop 2026-12-21, Post Lab /people, mbb).
 *
 * @group ys_migrate_spike
 */
class PeopleListGroupsTest extends UnitTestCase {

  /**
   * MBB /people/faculty: grouped by people type, two groups in filter order.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::viewGroups
   */
  public function testViewGroups(): void {
    $opts = [
      'style_options' => ['grouping' => [['field' => 'field_people_type', 'rendered' => 1]]],
      'filters' => [
        'status' => ['field' => 'status', 'value' => '1'],
        'field_people_type_value' => ['field' => 'field_people_type_value', 'value' => ['Primary Faculty' => 'Primary Faculty', 'Secondary Faculty' => 'Secondary Faculty']],
      ],
    ];
    $this->assertSame(['Primary Faculty', 'Secondary Faculty'], HtmlToLayoutBuilder::viewGroups($opts));
    // Not grouped, or grouped with no filter naming the groups: one list.
    $this->assertSame([], HtmlToLayoutBuilder::viewGroups(['style_options' => ['grouping' => []]] + $opts));
    $this->assertSame([], HtmlToLayoutBuilder::viewGroups(['filters' => []] + $opts));
    // An exposed filter is the visitor's choice, not the page's groups.
    $exposed = $opts;
    $exposed['filters']['field_people_type_value']['exposed'] = TRUE;
    $this->assertSame([], HtmlToLayoutBuilder::viewGroups($exposed));
  }

}
