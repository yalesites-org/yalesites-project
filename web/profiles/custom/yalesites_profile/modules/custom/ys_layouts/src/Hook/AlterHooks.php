<?php

namespace Drupal\ys_layouts\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ys_layouts\CloneBlockLinkBuilder;
use Drupal\ys_layouts\Plugin\Layout\YSLayoutOneColumn;
use Drupal\ys_layouts\Render\DetachContextualOperations;
use Drupal\ys_layouts\SectionCloneLinkBuilder;
use Drupal\ys_layouts\WebformResultsLinkBuilder;

/**
 * Alters to element, library, contextual link and layout definitions.
 */
class AlterHooks {
  use StringTranslationTrait;

  /**
   * Implements hook_element_info_alter().
   *
   * Registers the "Make non-reusable", "Clone" and "View form submissions"
   * actions in Layout Builder's contextual link metadata. Without this, adding
   * an action never changes the contextual link id, so browsers keep replaying
   * the previously cached menu out of sessionStorage and never ask the server
   * for the new link.
   *
   * "Clone" is attached to inline blocks only (issue #190), and
   * "View form submissions" only to blocks that reference a webform. The
   * section-level "Clone" (issue #1638) is a plain link rather than a
   * contextual one, because Layout Builder sections have no contextual link
   * group.
   *
   * @see \Drupal\ys_layouts\Render\DetachContextualOperations
   * @see \Drupal\ys_layouts\CloneBlockLinkBuilder
   * @see \Drupal\ys_layouts\SectionCloneLinkBuilder
   * @see \Drupal\ys_layouts\WebformResultsLinkBuilder
   */
  #[Hook('element_info_alter')]
  public function elementInfoAlter(array &$info) {
    if (isset($info['layout_builder'])) {
      // Appended so they run after Layout Builder's own pre_render has built
      // the sections, and before the theme layer derives the contextual link
      // id.
      $info['layout_builder']['#pre_render'][] = [
        DetachContextualOperations::class,
        'addDetachOperation',
      ];
      $info['layout_builder']['#pre_render'][] = [
        CloneBlockLinkBuilder::class,
        'preRender',
      ];
      $info['layout_builder']['#pre_render'][] = [
        WebformResultsLinkBuilder::class,
        'preRender',
      ];
      // Sections carry no contextual links at all, so the "Clone" section
      // action is injected straight into the built section render array
      // instead.
      $info['layout_builder']['#pre_render'][] = [
        SectionCloneLinkBuilder::class,
        'preRender',
      ];
    }
  }

  /**
   * Implements hook_library_info_alter().
   *
   * Loads the color-scheme fix for gin_lb's form controls and the visible
   * off-canvas resize edge wherever gin_lb's own stylesheet loads; see
   * css/gin-lb-color-scheme.css and css/off-canvas-resize-handle.css for why.
   */
  #[Hook('library_info_alter')]
  public function libraryInfoAlter(array &$libraries, $extension) {
    // The isset() matters if a gin_lb release renames the library: without it
    // this would recreate 'gin_lb' as a stub holding only this dependency.
    if ($extension === 'gin_lb' && isset($libraries['gin_lb'])) {
      $libraries['gin_lb']['dependencies'][] = 'ys_layouts/gin_lb_color_scheme';
      $libraries['gin_lb']['dependencies'][] = 'ys_layouts/off_canvas_resize_handle';
      $libraries['gin_lb']['dependencies'][] = 'ys_layouts/lb_move_focus';
    }
  }

  /**
   * Implements hook_contextual_links_plugins_alter().
   *
   * Keeps "Remove" the last action in a Layout Builder block's contextual menu,
   * and trims "block" from its label to match "Clone" (issue #190).
   *
   * Core ships no weight on Configure/Move/Remove, so every link sorts equal
   * and the order falls out of which group was attached first — which put the
   * "Clone" link this module adds after the destructive "Remove". Weighting
   * Remove past Clone makes that order explicit instead of incidental.
   */
  #[Hook('contextual_links_plugins_alter')]
  public function contextualLinksPluginsAlter(array &$contextual_links) {
    if (isset($contextual_links['layout_builder_block_remove'])) {
      $contextual_links['layout_builder_block_remove']['title'] = $this->t('Remove');
      $contextual_links['layout_builder_block_remove']['weight'] = 10;
    }
  }

  /**
   * Implements hook_layout_alter().
   *
   * Core's "One column" layout (`layout_onecol`, from layout_discovery) is the
   * generic, fully editable main-content Section every page gets, but unlike
   * Two Column (50/50), Two Column (70/30), and Three Column (33/33/33), it
   * ships with core's LayoutDefault class and never gets YSLayoutOptions'
   * "Component theme" picker. Because it's a core plugin, not one
   * ys_layouts.layouts.yml declares, its class can't be set there -- it has to
   * be attached here instead.
   *
   * @see \Drupal\ys_layouts\Plugin\Layout\YSLayoutOneColumn
   */
  #[Hook('layout_alter')]
  public function layoutAlter(&$definitions) {
    if (isset($definitions['layout_onecol'])) {
      $definitions['layout_onecol']->setClass(YSLayoutOneColumn::class);
      // setLibrary() replaces rather than merges, so this also detaches core's
      // own 'layout_discovery/onecol' library -- ys_layout_onecol carries that
      // library's one rule over so it isn't silently lost. See that library's
      // CSS file for the theming rule this is actually here for.
      $definitions['layout_onecol']->setLibrary('ys_layouts/ys_layout_onecol');
    }
  }

}
