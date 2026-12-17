<?php

namespace Drupal\Tests\ys_core\Kernel;

/**
 * Tests ys_core_update_10022(), the CKEditor 5 list "styles" backfill.
 *
 * Without it the Drupal 11 update logs "Undefined array key styles" from
 * ListPlugin.php (yalesites-org/YaleSites-Internal#2429).
 *
 * @group ys_core
 * @group yalesites
 */
class ListStylesBackfillUpdateTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * The test writes bare editor config, without the filter formats and
   * ckeditor5 schema a real editor entity needs.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once __DIR__ . '/../../../ys_core.install';
  }

  /**
   * Missing keys are set to FALSE; existing values and other editors stay.
   */
  public function testBackfillsOnlyMissingStyles(): void {
    $factory = $this->container->get('config.factory');
    $list = fn(array $properties) => [
      'editor' => 'ckeditor5',
      'settings' => ['plugins' => ['ckeditor5_list' => ['properties' => $properties]]],
    ];
    $factory->getEditable('editor.editor.missing')->setData($list(['reversed' => FALSE, 'startIndex' => TRUE]))->save();
    $factory->getEditable('editor.editor.enabled')->setData($list(['styles' => TRUE]))->save();
    $factory->getEditable('editor.editor.nolist')->setData([
      'editor' => 'ckeditor5',
      'settings' => ['plugins' => []],
    ])->save();

    ys_core_update_10022();

    $this->assertFalse($factory->get('editor.editor.missing')->get('settings.plugins.ckeditor5_list.properties.styles'));
    $this->assertTrue($factory->get('editor.editor.missing')->get('settings.plugins.ckeditor5_list.properties.startIndex'));
    $this->assertTrue($factory->get('editor.editor.enabled')->get('settings.plugins.ckeditor5_list.properties.styles'));
    $this->assertNull($factory->get('editor.editor.nolist')->get('settings.plugins.ckeditor5_list'));
  }

}
