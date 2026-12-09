<?php

namespace Drupal\ys_core\Menu;

use Drupal\Core\Menu\MenuActiveTrail;

/**
 * Active trail that still follows a page's menu link when it is disabled.
 *
 * "Hide from menu" disables a node's menu link so the page keeps its section,
 * breadcrumbs and nested alias (yalesites-org/YaleSites-Internal#1406).
 * Drupal 10 built the active trail from the first link that matched the
 * route, enabled or not. Drupal 11 only accepts an enabled link, so a hidden
 * page gets no menu trail: menu_breadcrumb steps aside and core's path-based
 * builder labels the crumbs with page titles, leaves the current page off, and
 * returns only "Home" for a top-level page, which hides the breadcrumb bar.
 *
 * An enabled link still wins, as in Drupal 11. A disabled one is used only
 * when no enabled link matches, which is Drupal 10's result for a page with a
 * single link.
 *
 * @see https://github.com/yalesites-org/YaleSites-Internal/issues/2409
 */
class YaleSitesMenuActiveTrail extends MenuActiveTrail {

  /**
   * {@inheritdoc}
   */
  public function getActiveLink($menu_name = NULL) {
    if ($link = parent::getActiveLink($menu_name)) {
      return $link;
    }

    $route_name = $this->routeMatch->getRouteName();
    if (!$route_name) {
      return NULL;
    }

    // Links come from storage already sorted by depth, weight and ID.
    $links = $this->menuLinkManager->loadLinksByRoute($route_name, $this->routeMatch->getRawParameters()->all(), $menu_name);
    if ($this->pathMatcher?->isFrontPage()) {
      $links = array_merge($links, $this->menuLinkManager->loadLinksByRoute('<front>', [], $menu_name));
    }
    // None is enabled, or the parent would have returned it.
    return $links ? reset($links) : NULL;
  }

}
