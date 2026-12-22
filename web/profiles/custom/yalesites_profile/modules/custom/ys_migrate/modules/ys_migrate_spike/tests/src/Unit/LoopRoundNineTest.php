<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\NodeLookup;

/**
 * Loop round 9 (lgbts.yale.edu) fixes.
 *
 * @group ys_migrate_spike
 */
class LoopRoundNineTest extends UnitTestCase {

  /**
   * A migration that skipped the nid doesn't hide one that made a node.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\NodeLookup::firstMade
   */
  public function testFirstMade(): void {
    // spike_posts skipped the report (no destination); spike_report_resources made node 297.
    $maps = ['spike_pages' => NULL, 'spike_posts' => NULL, 'spike_report_resources' => '297'];
    $made = static fn(string $m) => $maps[$m] ?? NULL;
    $this->assertSame('297', NodeLookup::firstMade(array_keys($maps), $made));
    // The first migration that made one wins.
    $this->assertSame('5', NodeLookup::firstMade(['a', 'b'], static fn($m) => $m === 'a' ? '5' : '9'));
    $this->assertNull(NodeLookup::firstMade(['a', 'b'], static fn($m) => NULL));
    $this->assertNull(NodeLookup::firstMade([], static fn($m) => '1'));
  }

}
