<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * People list groups follow D7's hand sort (loop 2026-12-21, Post Lab /people).
 *
 * @group ys_migrate_spike
 */
class PeopleGroupOrderTest extends UnitTestCase {

  /**
   * Post Lab /people: groups follow D7's hand sort (PI first).
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::orderGroupsBySeen
   */
  public function testGroupsFollowTheHandSort(): void {
    $groups = ['Graduate Students', 'Research Scientists', 'Staff', 'Principal Investigator'];
    $rows = ['Principal Investigator', 'Former Lab Members', 'Graduate Students', 'Graduate Students', 'Staff', 'Research Scientists'];
    $this->assertSame(['Principal Investigator', 'Graduate Students', 'Staff', 'Research Scientists'], HtmlToLayoutBuilder::orderGroupsBySeen($groups, $rows));
    // No rows: the filter's order stands.
    $this->assertSame($groups, HtmlToLayoutBuilder::orderGroupsBySeen($groups, []));
  }

}
