<?php

namespace Drupal\Tests\ys_themes\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Grand Hero offers the Button Link block's Button Style (#2614).
 *
 * The field reuses the Button Link block's storage and options, so editors see
 * the same wording. It only matters when Calls to Action Style is Buttons.
 * Asserted against the exported YAML because config/sync is what a deploy
 * imports.
 *
 * @group ys_themes
 * @group yalesites
 */
class GrandHeroButtonStyleDialTest extends UnitTestCase {

  /**
   * The field carrying the style.
   */
  const FIELD = 'field_button_style_consistency';

  /**
   * Absolute path to the profile's exported config/sync directory.
   */
  protected static function configSyncDir(): string {
    return dirname(__DIR__, 6) . '/config/sync';
  }

  /**
   * The options match the Button Link block and Filled, Outline is default.
   *
   * @dataProvider \Drupal\Tests\ys_themes\Unit\EditorOptionsWave1DialsTest::overridesFiles
   */
  public function testDialOptionsAndDefault(string $file): void {
    $overrides = Yaml::parseFile($file);
    $dial = $overrides['grand_hero'][self::FIELD] ?? NULL;
    $this->assertNotNull($dial, 'grand_hero.field_button_style_consistency missing');
    $this->assertSame($overrides['button_link'][self::FIELD]['values'], $dial['values']);
    $this->assertSame('filled_outline', $dial['default']);
  }

  /**
   * The field instance is required, defaulted by ys_themes, and labeled.
   */
  public function testFieldInstance(): void {
    $file = self::configSyncDir() . '/field.field.block_content.grand_hero.' . self::FIELD . '.yml';
    $this->assertFileExists($file);
    $field = Yaml::parseFile($file);

    $this->assertSame('Button Style', $field['label']);
    $this->assertTrue($field['required']);
    $this->assertSame('ys_themes_default_value_function', $field['default_value_callback']);
    $this->assertContains('field.storage.block_content.' . self::FIELD, $field['dependencies']['config']);
  }

  /**
   * The form shows a select and the view renders the key for atomic.
   */
  public function testDisplays(): void {
    $form = Yaml::parseFile(self::configSyncDir() . '/core.entity_form_display.block_content.grand_hero.default.yml');
    $view = Yaml::parseFile(self::configSyncDir() . '/core.entity_view_display.block_content.grand_hero.default.yml');
    $dependency = 'field.field.block_content.grand_hero.' . self::FIELD;

    $this->assertSame('options_select', $form['content'][self::FIELD]['type']);
    $this->assertContains($dependency, $form['dependencies']['config']);
    $this->assertSame('list_key', $view['content'][self::FIELD]['type']);
    $this->assertContains($dependency, $view['dependencies']['config']);
  }

}
