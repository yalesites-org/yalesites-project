<?php

namespace Drupal\Tests\ys_admin_theme\Unit\Hook;

use Drupal\Core\Form\FormState;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_admin_theme\Hook\NodeFormHooks;

/**
 * Tests the form callbacks in NodeFormHooks.
 *
 * @group ys_admin_theme
 * @coversDefaultClass \Drupal\ys_admin_theme\Hook\NodeFormHooks
 */
class NodeFormHooksTest extends UnitTestCase {

  /**
   * The Archive button is denied access in both Gin action regions.
   *
   * @covers ::hideArchiveButton
   */
  public function testHideArchiveButton(): void {
    $form = [
      'actions' => ['moderation_state_archived' => ['#type' => 'submit'], 'submit' => ['#type' => 'submit']],
      'actions_top' => ['moderation_state_archived' => ['#type' => 'submit']],
    ];
    $result = NodeFormHooks::hideArchiveButton($form, new FormState());
    $this->assertFalse($result['actions']['moderation_state_archived']['#access']);
    $this->assertFalse($result['actions_top']['moderation_state_archived']['#access']);
    $this->assertArrayNotHasKey('#access', $result['actions']['submit']);
  }

  /**
   * The validate handler is a static callable, so it survives form caching.
   *
   * @covers ::bookFieldsValidate
   */
  public function testBookFieldsValidateIsStaticCallable(): void {
    $this->assertTrue(is_callable([NodeFormHooks::class, 'bookFieldsValidate']));
    $this->assertTrue(is_callable([NodeFormHooks::class, 'hideArchiveButton']));
  }

}
