<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Tests the shipped configuration of the Timeline block.
 *
 * @group ys_core
 * @group yalesites
 */
class TimelineBlockConfigTest extends UnitTestCase {

  /**
   * The profile directory.
   */
  protected function profile(): string {
    return dirname(__DIR__, 6);
  }

  /**
   * Reads one exported config object.
   */
  protected function config(string $name): array {
    $file = $this->profile() . "/config/sync/$name.yml";
    $this->assertFileExists($file);
    return Yaml::decode(file_get_contents($file));
  }

  /**
   * Editors give the block a heading, and at most an optional intro.
   */
  public function testBlockFields(): void {
    $heading = $this->config('field.field.block_content.timeline.field_heading');
    $this->assertTrue($heading['required']);
    $this->assertSame('Shown above the timeline.', $heading['description']);
    $this->assertFalse($this->config('field.field.block_content.timeline.field_text')['required']);
    $items = $this->config('field.storage.block_content.field_timeline_items');
    $this->assertSame(-1, $items['cardinality']);
  }

  /**
   * An event needs a date and body; its heading and image are optional.
   */
  public function testEventFields(): void {
    $required = [
      'field_timeline_date' => TRUE,
      'field_heading' => FALSE,
      'field_text' => TRUE,
      'field_media' => FALSE,
    ];
    foreach ($required as $field => $expected) {
      $this->assertSame($expected, $this->config("field.field.paragraph.timeline_item.$field")['required'], $field);
    }
  }

  /**
   * The Layout setting offers three choices and defaults to Vertical.
   */
  public function testLayoutSetting(): void {
    $layout = $this->config('ys_themes.component_overrides')['timeline']['field_style_variation'];
    $this->assertSame([
      'vertical' => 'Vertical',
      'collapsed' => 'Vertical + collapsed',
      'horizontal' => 'Horizontal',
    ], $layout['values']);
    $this->assertSame('vertical', $layout['default']);
  }

  /**
   * The block sits in the Featured Content picker category with its icon.
   */
  public function testBlockPickerEntry(): void {
    $entry = $this->config('layout_builder_browser.layout_builder_browser_block.timeline');
    $this->assertSame('featured_content', $entry['category']);
    $this->assertSame('inline_block:timeline', $entry['block_id']);
    $this->assertFileExists($this->profile() . str_replace('/profiles/custom/yalesites_profile', '', $entry['image_path']));
  }

  /**
   * No content type offers the block outside a one-column section.
   *
   * Covers the inline block and the reusable copy of it.
   */
  public function testOneColumnOnly(): void {
    foreach (['event', 'page', 'post', 'profile', 'resource'] as $bundle) {
      $display = $this->config("core.entity_view_display.node.$bundle.default");
      $rules = $display['third_party_settings']['layout_builder_restrictions']['entity_view_mode_restriction_by_region'];
      // One column stays open: an allowlist there would hide the block.
      $one_column = $rules['allowlisted_blocks']['layout_onecol']['all_regions'] ?? [];
      $this->assertArrayNotHasKey('Inline blocks', $one_column, $bundle);
      $this->assertNotContains('inline_block:timeline', $rules['denylisted_blocks']['layout_onecol']['all_regions']['Inline blocks'] ?? [], $bundle);

      // With no list of allowed layouts, core's column layouts are offered too.
      $layouts = ($rules['allowed_layouts'] ?? []) ?: [
        'layout_twocol_section',
        'layout_threecol_section',
        'layout_fourcol_section',
        'ys_layout_banner',
        'ys_layout_page_meta',
        'ys_layout_three_column_33_33_33',
        'ys_layout_two_column',
        'ys_layout_two_column_30_70',
        'ys_layout_two_column_50_50',
      ];
      foreach (array_diff($layouts, ['layout_onecol']) as $layout) {
        $regions = ($rules['allowlisted_blocks'][$layout] ?? []) + ($rules['denylisted_blocks'][$layout] ?? []);
        $this->assertNotEmpty($regions, "$bundle $layout");
        foreach (array_keys($regions) as $region) {
          foreach (['Inline blocks' => 'inline_block:timeline', 'Custom block types' => 'timeline'] as $category => $id) {
            $allowed = $rules['allowlisted_blocks'][$layout][$region][$category] ?? NULL;
            $denied = $rules['denylisted_blocks'][$layout][$region][$category] ?? [];
            $restricted = $rules['restricted_categories'][$layout][$region] ?? [];
            $this->assertTrue(
              in_array($category, $restricted, TRUE) || ($allowed !== NULL && !in_array($id, $allowed, TRUE)) || in_array($id, $denied, TRUE),
              "$bundle $layout $region $category"
            );
          }
        }
      }
    }
  }

  /**
   * Every role that can manage Facts and Figures can manage Timeline.
   */
  public function testRolePermissions(): void {
    foreach (glob($this->profile() . '/config/sync/user.role.*.yml') as $file) {
      $permissions = Yaml::decode(file_get_contents($file))['permissions'] ?? [];
      $facts = preg_grep('/\bfacts block content/', $permissions);
      $expected = str_replace('facts block', 'timeline block', $facts);
      $this->assertSame([], array_values(array_diff($expected, $permissions)), basename($file));
    }
  }

}
