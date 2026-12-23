<?php

namespace Drupal\ys_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Menu\LocalActionManager;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\ys_core\PlatformAdminCheckerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Menu, local task, local action and toolbar hooks.
 */
class MenuHooks {

  /**
   * Constructs a MenuHooks object.
   *
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Menu\LocalActionManager $localActionManager
   *   The local action plugin manager.
   * @param \Drupal\ys_core\PlatformAdminCheckerInterface $platformAdminChecker
   *   The platform admin checker.
   */
  public function __construct(
    #[Autowire(service: 'current_user')] protected AccountProxyInterface $currentUser,
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'plugin.manager.menu.local_action')] protected LocalActionManager $localActionManager,
    #[Autowire(service: 'ys_core.platform_admin_checker')] protected PlatformAdminCheckerInterface $platformAdminChecker,
  ) {}

  /**
   * Implements hook_menu_local_tasks_alter().
   *
   * Removes the single content sync tab for everyone but user 1. Deliberately
   * narrower than the platform admin gate used elsewhere in this module, and
   * narrower than single_content_sync's own permissions: no role in config/sync
   * grants "export single content" or "import single content", so this is a
   * user 1 tool by design, and the explicit check keeps the tab hidden even on
   * a site that grants those permissions locally
   * (yalesites-org/YaleSites-Internal#1610).
   */
  #[Hook('menu_local_tasks_alter')]
  public function menuLocalTasksAlter(&$data, $route_name, $cachability) {
    // The tab list depends on who is viewing, so it must vary by user.
    $cachability->addCacheContexts(['user']);
    if (isset($data['tabs'][0])) {
      foreach ($data['tabs'][0] as $key => $tab) {
        if (strpos($key, 'single_content_sync') === 0 &&
          $this->currentUser->id() != 1) {
          unset($data['tabs'][0][$key]);
        }
      }
    }
  }

  /**
   * Implements hook_menu_links_discovered_alter().
   *
   * Moves core's Reports link under the platform-admin section. Reports is
   * platform-admin-only on YaleSites ('access site reports' is held by the
   * platform_admin role alone), so it does not earn a top-level slot of its
   * own.
   *
   * Its own module declares the link, so this hook is the only place ys_core
   * can state the intent in code. It is not what takes effect on a built site,
   * though: core.menu.static_menu_link_overrides pins every top-level admin
   * link and is applied after this hook, so the exported override must agree
   * with the parent set here or it silently wins. PlatformAdminSectionTest
   * asserts they agree.
   *
   * @see \Drupal\Core\Menu\StaticMenuLinkOverrides
   */
  #[Hook('menu_links_discovered_alter')]
  public function menuLinksDiscoveredAlter(&$links) {
    if (isset($links['system.admin_reports'])) {
      $links['system.admin_reports']['parent'] = 'ys_core.admin_platform_admin';
      $links['system.admin_reports']['weight'] = 20;
    }
  }

  /**
   * Implements hook_toolbar_alter().
   *
   * Remove Coffee module's "Go to" item from secondary toolbar and attach
   * Coffee functionality to our custom menu item.
   */
  #[Hook('toolbar_alter')]
  public function toolbarAlter(&$items) {
    // Remove Coffee item from secondary toolbar if it exists.
    if (isset($items['coffee'])) {
      unset($items['coffee']);
    }
  }

  /**
   * Implements hook_menu_local_actions_alter().
   *
   * Hide the 'Add user' action from everyone who is not a platform admin.
   */
  #[Hook('menu_local_actions_alter')]
  public function menuLocalActionsAlter(&$local_actions) {
    // Get the current route name.
    $route_name = $this->routeMatch->getRouteName();

    // Only affect the user admin page where the user creation actions appear.
    if ($route_name === 'entity.user.collection') {
      // Disable caching for local actions on this page to prevent aching
      // issues.
      $this->localActionManager->useCaches(FALSE);

      $is_platform_admin = $this->platformAdminChecker
        ->isPlatformAdmin();

      // Hide the actions from everyone who is not a platform admin.
      if (!$is_platform_admin) {
        // Remove "Add user" action.
        if (isset($local_actions['user_admin_create'])) {
          unset($local_actions['user_admin_create']);
        }

        // Change the title of the CAS bulk add action.
        if (isset($local_actions['cas.bulk_add_cas_users'])) {
          $local_actions['cas.bulk_add_cas_users']['title'] = 'Add NetID Users';
        }
      }
    }
  }

}
