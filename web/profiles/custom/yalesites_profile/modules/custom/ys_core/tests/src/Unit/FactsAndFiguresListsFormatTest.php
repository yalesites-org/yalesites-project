<?php

namespace Drupal\Tests\ys_core\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Facts and Figures Content fields allow bulleted and numbered lists.
 *
 * Both Content fields, the block's own and each fact's, use the "Restricted
 * HTML with lists" format (restricted_html_lists). It is restricted_html plus
 * the list buttons and <ul>, <ol> and <li>, and nothing else. Restricted HTML
 * itself is unchanged, because 12 other fields share it.
 *
 * ys_core_deploy_10011() moves existing Facts and Figures values from
 * restricted_html to the new format on the grounds that nothing renders
 * differently. That holds only while the new format is a strict superset with
 * the same filters, so this test pins that too.
 *
 * Asserted against the exported YAML, like AudioTranscriptionFieldTest:
 * config/sync is what a deploy imports.
 *
 * @see yalesites-org/YaleSites-Internal#1801
 *
 * @group ys_core
 * @group yalesites
 */
class FactsAndFiguresListsFormatTest extends UnitTestCase {

  /**
   * The tags the list format adds to restricted_html.
   */
  protected const LIST_TAGS = '<ul> <ol> <li>';

  /**
   * Parses one exported config file from the profile's config/sync.
   */
  protected function syncConfig(string $name): array {
    $file = dirname(__DIR__, 6) . '/config/sync/' . $name . '.yml';
    $this->assertFileExists($file);
    return Yaml::parseFile($file);
  }

  /**
   * Both Facts and Figures Content fields allow only the list format.
   */
  public function testFactsContentFieldsUseListFormat(): void {
    foreach (['block_content.facts.field_text', 'paragraph.facts_item.field_text'] as $field_id) {
      $field = $this->syncConfig('field.field.' . $field_id);
      $this->assertSame(['restricted_html_lists'], $field['settings']['allowed_formats'], "$field_id should allow only restricted_html_lists.");
      $this->assertContains('filter.format.restricted_html_lists', $field['dependencies']['config']);
      $this->assertNotContains('filter.format.restricted_html', $field['dependencies']['config'], "$field_id still depends on restricted_html.");
    }
  }

  /**
   * The list format is restricted_html plus list tags, with the same filters.
   */
  public function testListFormatIsRestrictedHtmlPlusLists(): void {
    $restricted = $this->syncConfig('filter.format.restricted_html');
    $lists = $this->syncConfig('filter.format.restricted_html_lists');

    $this->assertSame('restricted_html_lists', $lists['format']);
    $this->assertSame('Restricted HTML with lists', $lists['name']);

    $restricted_tags = $restricted['filters']['filter_html']['settings']['allowed_html'];
    $this->assertSame(
      $restricted_tags . ' ' . self::LIST_TAGS,
      $lists['filters']['filter_html']['settings']['allowed_html'],
      'The list format should allow exactly what restricted_html allows, plus <ul>, <ol> and <li>.'
    );

    // Every other filter and setting must match, or moving a value between the
    // two formats could change how it renders.
    unset(
      $restricted['filters']['filter_html']['settings']['allowed_html'],
      $lists['filters']['filter_html']['settings']['allowed_html']
    );
    $this->assertSame($restricted['filters'], $lists['filters']);
    $this->assertSame($restricted['dependencies'], $lists['dependencies']);
  }

  /**
   * The editor adds only the two list buttons, without list properties.
   */
  public function testEditorAddsOnlyListButtons(): void {
    $restricted = $this->syncConfig('editor.editor.restricted_html')['settings'];
    $lists = $this->syncConfig('editor.editor.restricted_html_lists')['settings'];

    $this->assertSame(
      array_merge($restricted['toolbar']['items'], ['|', 'bulletedList', 'numberedList']),
      $lists['toolbar']['items']
    );

    // "Start at" and "Reversed" would need <ol start reversed>, which the
    // format does not allow.
    $this->assertSame([
      'properties' => ['reversed' => FALSE, 'startIndex' => FALSE],
      'multiBlock' => FALSE,
    ], $lists['plugins']['ckeditor5_list']);

    unset($lists['plugins']['ckeditor5_list']);
    $this->assertSame($restricted['plugins'], $lists['plugins']);
  }

  /**
   * Restricted HTML, shared with 12 other fields, still has no lists.
   */
  public function testRestrictedHtmlHasNoLists(): void {
    $allowed = $this->syncConfig('filter.format.restricted_html')['filters']['filter_html']['settings']['allowed_html'];
    foreach (['<ul', '<ol', '<li'] as $tag) {
      $this->assertStringNotContainsString($tag, $allowed);
    }

    $toolbar = $this->syncConfig('editor.editor.restricted_html')['settings']['toolbar']['items'];
    $this->assertNotContains('bulletedList', $toolbar);
    $this->assertNotContains('numberedList', $toolbar);
  }

  /**
   * Every signed-in user can use the list format, as with restricted_html.
   *
   * Without the permission core disables the field for editors.
   */
  public function testAuthenticatedUsersCanUseListFormat(): void {
    $role = $this->syncConfig('user.role.authenticated');
    $this->assertContains('use text format restricted_html', $role['permissions']);
    $this->assertContains('use text format restricted_html_lists', $role['permissions']);
    $this->assertContains('filter.format.restricted_html_lists', $role['dependencies']['config']);
  }

}
