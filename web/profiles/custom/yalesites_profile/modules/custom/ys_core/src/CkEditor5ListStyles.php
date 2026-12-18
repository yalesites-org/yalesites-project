<?php

namespace Drupal\ys_core;

use Drupal\Component\Utility\NestedArray;

/**
 * Limits the numbered list styles CKEditor 5 offers editors.
 *
 * Drupal core's list plugin offers every style CKEditor 5 knows. The YaleSites
 * theme only styles decimal, lower-roman and lower-latin, so those are the
 * only ones editors should be able to pick.
 */
class CkEditor5ListStyles {

  /**
   * The numbered list styles the YaleSites theme has CSS for.
   */
  protected const NUMBERED_STYLES = ['decimal', 'lower-roman', 'lower-latin'];

  /**
   * Restricts the numbered styles on every format that shows the dropdown.
   *
   * Formats where the list style dropdown is off (the "styles" property is not
   * set) are left alone.
   *
   * @param array $settings
   *   The editor JavaScript settings, as given to
   *   hook_editor_js_settings_alter().
   */
  public static function limitNumberedStyles(array &$settings): void {
    $path = ['editorSettings', 'config', 'list', 'properties', 'styles'];
    foreach (array_keys($settings['editor']['formats'] ?? []) as $format_id) {
      $styles_path = array_merge(['editor', 'formats', $format_id], $path);
      if (is_array(NestedArray::getValue($settings, $styles_path))) {
        NestedArray::setValue($settings, array_merge($styles_path, ['listStyleTypes', 'numbered']), self::NUMBERED_STYLES);
      }
    }
  }

}
