<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields;

/**
 * Loop round 7 (wggc.yale.edu) fixes.
 *
 * @group ys_migrate_spike
 */
class LoopRoundSevenTest extends UnitTestCase {

  /**
   * A D7 file field's file comes over as a link to its public URL.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ExtraFields::fileLink
   */
  public function testFileLink(): void {
    $this->assertSame('<a href="/sites/default/files/papers/Market%20Dependence.pdf">Market Dependence.pdf</a>', ExtraFields::fileLink('public://papers/Market Dependence.pdf', 'Market Dependence.pdf'));
    $this->assertSame('<a href="/sites/default/files/a.pdf">Read the paper &amp; notes</a>', ExtraFields::fileLink('public://a.pdf', 'a.pdf', ' Read the paper & notes '));
  }

}
