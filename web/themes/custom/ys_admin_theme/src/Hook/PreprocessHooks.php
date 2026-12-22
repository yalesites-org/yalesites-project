<?php

namespace Drupal\ys_admin_theme\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\node\NodeInterface;

/**
 * Preprocess hooks for the YaleSites admin theme.
 */
class PreprocessHooks {

  /**
   * Constructs a PreprocessHooks object.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected RouteMatchInterface $routeMatch,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_preprocess_HOOK() for page title templates.
   *
   * Overrides the page title defined in gin/includes/page.theme on node edit
   * forms. The name of the node bundle is prefixed to the title to improve the
   * authoring experience.
   *
   * @todo Move <em> to a styled class in admin theme CSS.
   */
  #[Hook('preprocess_page_title')]
  public function preprocessPageTitle(array &$variables): void {
    if ($this->routeMatch->getRouteName() !== 'entity.node.edit_form') {
      return;
    }
    $node = $this->routeMatch->getParameter('node');
    if ($node instanceof NodeInterface) {
      $bundle_label = $this->entityTypeManager
        ->getStorage('node_type')
        ->load($node->bundle())
        ->label();
      $variables['title'] = [
        '#markup' => "<em>" . $bundle_label . ":</em> " . $node->getTitle(),
      ];
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for menu-local-action templates.
   *
   * The "+" icon belongs to buttons that add something. Export to CSV adds
   * nothing, so drop the class that draws it (button--action) and keep the
   * button styling.
   */
  #[Hook('preprocess_menu_local_action')]
  public function preprocessMenuLocalAction(array &$variables): void {
    $route = $variables['element']['#link']['url']->getRouteName() ?? '';
    if (!str_starts_with($route, 'ys_content_export.')) {
      return;
    }
    $classes = &$variables['link']['#options']['attributes']['class'];
    $classes = array_values(array_diff($classes ?? [], ['button--action', 'button-action']));
  }

  /**
   * Implements hook_preprocess_HOOK() for form_element.
   *
   * Gin moves every description on a content form behind a "?" toggle. An
   * element flagged with #ys_description_inline keeps its description visible
   * below the field instead.
   *
   * @see \Drupal\gin\GinDescriptionToggle::preprocess()
   */
  #[Hook('preprocess_form_element')]
  public function preprocessFormElement(array &$variables): void {
    if (empty($variables['element']['#ys_description_inline']) || empty($variables['description_toggle'])) {
      return;
    }
    $variables['description_display'] = $variables['description_display_toggle'] ?? 'after';
    $variables['description_toggle'] = FALSE;
  }

}
