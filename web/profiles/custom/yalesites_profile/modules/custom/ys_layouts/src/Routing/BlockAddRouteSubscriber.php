<?php

namespace Drupal\ys_layouts\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Keeps the "Add reusable block" page title on core's /block/add route.
 *
 * Core titles the page "Add content block"; editors know these as reusable
 * blocks everywhere else, so only the title is changed. The controller stays
 * core's.
 */
class BlockAddRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('block_content.add_page')) {
      $route->setDefault('_title', 'Add reusable block');
    }
  }

}
