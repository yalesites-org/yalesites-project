<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;

/**
 * Fixtures from Michael's open-calls board (2026-10-29).
 *
 * @group ys_migrate_spike
 */
class OpenCallsTest extends UnitTestCase {

  /**
   * Babysitting-tutoring's student 'profile' type is left out, with a note.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::leftOut
   */
  public function testLeftOutTypeGetsAHandoffNote(): void {
    $types = ['page' => 12, 'profile' => 1341, 'jobs' => 9, 'webform' => 2];
    $override = ['leave_out_types' => ['profile' => 'student babysitter and tutor profiles with their contact details']];
    $this->assertSame([
      'profile' => 'Left out on purpose: D7 content type "profile" (1341 published, student babysitter and tutor profiles with their contact details). Talk to the owner first.',
    ], TypeMap::leftOut($types, $override));
  }

  /**
   * No override, or an override for a type the site doesn't have: nothing.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::leftOut
   */
  public function testOtherSitesLeaveNothingOut(): void {
    $types = ['page' => 12, 'profile' => 40];
    $this->assertSame([], TypeMap::leftOut($types, []));
    $this->assertSame([], TypeMap::leftOut($types, ['banner_heading' => 'Information, Advocacy, Support']));
    $this->assertSame([], TypeMap::leftOut($types, ['leave_out_types' => ['person' => 'students']]));
  }

}
