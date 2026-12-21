<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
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


  /**
   * A block that is only a login link is not content.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::loginOnly
   */
  public function testLoginOnly(): void {
    $this->assertTrue(D7Context::loginOnly('<p><a href="/user"><img alt="" src="/sites/default/files/images/button.png" /></a></p>'));
    $this->assertTrue(D7Context::loginOnly('<a href="https://wggc.yale.edu/cas?destination=node">Log in</a>&nbsp;'));
    $this->assertFalse(D7Context::loginOnly('<p>Members: <a href="/user/login">log in</a> to see drafts.</p>'));
    $this->assertFalse(D7Context::loginOnly('<p><a href="/users">People</a></p>'));
    $this->assertFalse(D7Context::loginOnly('<p><a href="/user">Login</a></p><img src="/x.png">'));
  }

}
