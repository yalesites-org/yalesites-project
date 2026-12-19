<?php

namespace Drupal\ys_core\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\ys_core\Access\PlatformAdminAccessCheck;
use Symfony\Component\Routing\RouteCollection;

/**
 * Limits the Add user route, which creates local accounts, to platform admins.
 *
 * Site admins hold `administer users` and could add an account with a
 * username and password and no CAS link, so no MFA
 * (yalesites-org/YaleSites-Internal#2515). They add people by NetID through
 * the CAS bulk add route instead, which this does not touch.
 */
class UserAdminCreateRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    if ($route = $collection->get('user.admin_create')) {
      $route->setRequirement(PlatformAdminAccessCheck::REQUIREMENT, 'TRUE');
    }
  }

}
