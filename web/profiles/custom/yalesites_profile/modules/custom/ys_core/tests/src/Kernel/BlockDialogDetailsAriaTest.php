<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\ys_core\Hook\FormHooks;

/**
 * Tests that Layout Builder block dialogs load the details aria-expanded sync.
 *
 * @group ys_core
 */
class BlockDialogDetailsAriaTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'ys_core'];

  /**
   * Block dialogs and the layout page attach the library; others do not.
   *
   * @dataProvider formIdProvider
   */
  public function testLibraryAttached(string $form_id, bool $expected): void {
    $form = [];
    $form_state = new FormState();
    \Drupal::service(FormHooks::class)->formAlter($form, $form_state, $form_id);
    $libraries = $form['#attached']['library'] ?? [];
    $this->assertSame($expected, in_array('ys_admin_theme/details_aria_expanded', $libraries, TRUE));
  }

  /**
   * Form ids and whether the library is expected.
   */
  public static function formIdProvider(): array {
    return [
      'add block' => ['layout_builder_add_block', TRUE],
      'update block' => ['layout_builder_update_block', TRUE],
      'layout page form' => ['node_page_layout_builder_form', TRUE],
      'unrelated form' => ['user_login_form', FALSE],
    ];
  }

}
