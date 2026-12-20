<?php

namespace Drupal\Tests\ys_themes\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Grand Hero offers a Calls to Action Style dial (YaleSites-Internal#2614).
 *
 * Links is today's rendering and the default; Buttons shows the first call to
 * action as a filled button and the second as an outline button. Asserted
 * against the exported YAML because config/sync is what a deploy imports.
 *
 * @group ys_themes
 * @group yalesites
 */
class GrandHeroCtaTypeDialTest extends UnitTestCase {

  /**
   * The field carrying the style.
   */
  const FIELD = 'field_style_cta_type';

  /**
   * Absolute path to the profile's exported config/sync directory.
   */
  protected static function configSyncDir(): string {
    return dirname(__DIR__, 6) . '/config/sync';
  }

  /**
   * Links is first and the default, so existing banners are unchanged.
   *
   * @dataProvider \Drupal\Tests\ys_themes\Unit\EditorOptionsWave1DialsTest::overridesFiles
   */
  public function testDialOptionsAndDefault(string $file): void {
    $dial = Yaml::parseFile($file)['grand_hero'][self::FIELD] ?? NULL;
    $this->assertNotNull($dial, 'grand_hero.field_style_cta_type missing');
    $this->assertSame(['links' => 'Links', 'buttons' => 'Buttons'], $dial['values']);
    $this->assertSame('links', $dial['default']);
  }

  /**
   * The field instance is required, defaulted by ys_themes, and explained.
   */
  public function testFieldInstance(): void {
    $file = self::configSyncDir() . '/field.field.block_content.grand_hero.' . self::FIELD . '.yml';
    $this->assertFileExists($file);
    $field = Yaml::parseFile($file);

    $this->assertSame('Calls to Action Style', $field['label']);
    $this->assertTrue($field['required']);
    $this->assertSame('ys_themes_default_value_function', $field['default_value_callback']);
    $this->assertContains('field.storage.block_content.' . self::FIELD, $field['dependencies']['config']);
  }

  /**
   * The storage takes its values from the ys_themes dial function.
   */
  public function testFieldStorage(): void {
    $storage = Yaml::parseFile(self::configSyncDir() . '/field.storage.block_content.' . self::FIELD . '.yml');
    $this->assertSame('list_string', $storage['type']);
    $this->assertSame('ys_themes_allowed_values_function', $storage['settings']['allowed_values_function']);
  }

  /**
   * The dial is on the form as a select.
   */
  public function testFormDisplay(): void {
    $display = Yaml::parseFile(self::configSyncDir() . '/core.entity_form_display.block_content.grand_hero.default.yml');

    $this->assertArrayHasKey(self::FIELD, $display['content']);
    $this->assertSame('options_select', $display['content'][self::FIELD]['type']);
    $this->assertContains('field.field.block_content.grand_hero.' . self::FIELD, $display['dependencies']['config']);
  }

  /**
   * The view display renders the key, which atomic hands to the component.
   */
  public function testViewDisplayRendersKey(): void {
    $display = Yaml::parseFile(self::configSyncDir() . '/core.entity_view_display.block_content.grand_hero.default.yml');

    $this->assertArrayHasKey(self::FIELD, $display['content']);
    $this->assertSame('list_key', $display['content'][self::FIELD]['type']);
    $this->assertSame('hidden', $display['content'][self::FIELD]['label']);
    $this->assertContains('field.field.block_content.grand_hero.' . self::FIELD, $display['dependencies']['config']);
  }

}
