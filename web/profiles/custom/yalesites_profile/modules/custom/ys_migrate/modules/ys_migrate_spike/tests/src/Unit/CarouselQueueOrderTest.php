<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;

/**
 * Loop round 3 (Nursing): a homepage carousel in queue order.
 *
 * @group ys_migrate_spike
 */
class CarouselQueueOrderTest extends UnitTestCase {

  /**
   * A nodequeue position sort on a queue relationship is the slide order.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::queueOrder
   */
  public function testQueueOrder(): void {
    // Nursing's feature_carousel block_3, merged with its default display.
    $nursing = [
      'sorts' => ['position' => ['table' => 'nodequeue_nodes', 'field' => 'position', 'relationship' => 'nodequeue_rel', 'order' => 'ASC']],
      'relationships' => ['nodequeue_rel' => ['table' => 'node', 'field' => 'nodequeue_rel', 'required' => 1, 'names' => ['feature_carousel' => 'feature_carousel']]],
      'pager' => ['type' => 'some', 'options' => ['items_per_page' => '6', 'offset' => '0']],
    ];
    $this->assertSame(['names' => ['feature_carousel'], 'qids' => [], 'order' => 'ASC', 'limit' => 6], D7Context::queueOrder($nursing));
    // A date sort is not a queue.
    $this->assertNull(D7Context::queueOrder(['sorts' => ['field_date_value' => ['table' => 'field_data_field_date', 'field' => 'field_date_value', 'order' => 'DESC']]] + $nursing));
    // A queue sort with no queue relationship can't be read.
    $this->assertNull(D7Context::queueOrder(['relationships' => []] + $nursing));
    // Queue ids, no pager limit.
    $by_id = ['relationships' => ['nodequeue_rel' => ['field' => 'nodequeue_rel', 'qids' => ['3' => '3', '4' => 0]]], 'pager' => ['type' => 'none']] + $nursing;
    $this->assertSame(['names' => [], 'qids' => [3], 'order' => 'ASC', 'limit' => NULL], D7Context::queueOrder($by_id));
  }

}
