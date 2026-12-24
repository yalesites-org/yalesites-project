<?php

namespace Drupal\ys_book\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Preprocess hooks for the collection navigation and page titles.
 */
class PreprocessHooks {

  /**
   * Constructs a PreprocessHooks object.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer.
   */
  public function __construct(
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    protected RendererInterface $renderer,
  ) {}

  /**
   * Implements hook_preprocess_HOOK() for block.
   */
  #[Hook('preprocess_block')]
  public function preprocessBlock(&$variables) {
    // Add top level book link to the book navigation sub-nav.
    if ($variables['base_plugin_id'] == 'custom_book_navigation') {
      if (isset($variables['content']['#items']) && is_array($variables['content']['#items'])) {

        foreach ($variables['content']['#items'] as &$menuItem) {
          if (empty($menuItem['below'])) {
            continue;
          }

          // Clone top level menu item.
          $clonedMenuItem = $menuItem;

          // We don't want any other subitems, just the top level.
          $clonedMenuItem['below'] = NULL;

          array_unshift($menuItem['below'], $clonedMenuItem);
        }
      }
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for page_title.
   */
  #[Hook('preprocess_page_title')]
  public function preprocessPageTitle(&$variables) {
    // Replace "book outline" with "collection outline" in page titles.
    if ($this->routeMatch->getRouteName() === 'book.admin_edit') {
      if (isset($variables['title'])) {
        $title = $variables['title'];
        // Handle both string and render array formats.
        if (is_array($title)) {
          $title = $this->renderer->renderInIsolation($title);
        }
        $title = (string) $title;
        $new_title = str_replace('book outline', 'collection outline', $title);
        // Mark as safe HTML to preserve the markup.
        $variables['title'] = Markup::create($new_title);
      }
    }
  }

}
