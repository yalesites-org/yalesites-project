<?php

namespace Drupal\ys_core\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Menu\LocalActionManager;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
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

  /**
   * Implements hook_coffee_commands().
   */
  #[Hook('coffee_commands')]
  public function coffeeCommands() {
    $commands = [];

    // Add content creation command.
    $commands[] = [
      'value' => Url::fromRoute('node.add_page')->toString(),
      'label' => 'Add Content',
      'command' => ':add_content',
    ];

    $commands[] = [
      'value' => Url::fromRoute('view.manage_pages.page_1')->toString(),
      'label' => 'Manage Pages',
      'command' => ':manage_pages',
    ];

    $commands[] = [
      'value' => Url::fromRoute('view.manage_posts.page_1')->toString(),
      'label' => 'Manage Posts',
      'command' => ':manage_posts',
    ];

    $commands[] = [
      'value' => Url::fromRoute('view.manage_events.page_1')->toString(),
      'label' => 'Manage Events',
      'command' => ':manage_events',
    ];

    $commands[] = [
      'value' => Url::fromRoute('view.manage_profiles.page_1')->toString(),
      'label' => 'Manage Profiles',
      'command' => ':manage_profiles',
    ];

    // Add Media management commands.
    $commands[] = [
      'value' => Url::fromRoute('view.media_library.page')->toString(),
      'label' => 'Media Library',
      'command' => ':media_library',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.media.collection')->toString(),
      'label' => 'Manage Media',
      'command' => ':manage_media',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.media.add_page')->toString(),
      'label' => 'Add Media',
      'command' => ':add_media',
    ];

    // Add commands for creating different media types.
    $commands[] = [
      'value' => Url::fromRoute('entity.media.add_form', ['media_type' => 'document'])->toString(),
      'label' => 'Add Document',
      'command' => ':add_document',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.media.add_form', ['media_type' => 'video'])->toString(),
      'label' => 'Add Video',
      'command' => ':add_video',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.media.add_form', ['media_type' => 'image'])->toString(),
      'label' => 'Add Image',
      'command' => ':add_image',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.media.add_form', ['media_type' => 'remote_video'])->toString(),
      'label' => 'Add Embed Video',
      'command' => ':add_embed_video',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.media.add_form', ['media_type' => 'background_video'])->toString(),
      'label' => 'Add Background Video',
      'command' => ':add_background_video',
    ];

    // Add Taxonomy management command.
    $commands[] = [
      'value' => Url::fromRoute('entity.taxonomy_vocabulary.collection')->toString(),
      'label' => 'Manage Taxonomy',
      'command' => ':taxonomy',
    ];

    // Add Book management command.
    $commands[] = [
      'value' => Url::fromRoute('book.admin')->toString(),
      'label' => 'Manage Content Collections',
      'command' => ':content_collections',
    ];

    // Add Menu management commands.
    $commands[] = [
      'value' => Url::fromRoute('entity.menu.collection')->toString(),
      'label' => 'Manage Menus',
      'command' => ':menus',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.menu.edit_form', ['menu' => 'main'])->toString(),
      'label' => 'Manage Main Menu',
      'command' => ':main_menu',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.menu.edit_form', ['menu' => 'utility-drop-button-navigation'])->toString(),
      'label' => 'Manage Utility Drop-button Navigation Menu',
      'command' => ':utility_drop_nav',
    ];

    $commands[] = [
      'value' => Url::fromRoute('entity.menu.edit_form', ['menu' => 'utility-navigation'])->toString(),
      'label' => 'Manage Utility Navigation Menu',
      'command' => ':utility_nav',
    ];

    // Add Block management command.
    $commands[] = [
      'value' => Url::fromRoute('entity.block_content.collection')->toString(),
      'label' => 'Manage Reusable Blocks',
      'command' => ':blocks',
    ];

    $commands[] = [
      'value' => Url::fromRoute('block_content.add_page')->toString(),
      'label' => 'Add Reusable Block',
      'command' => ':add_block',
    ];

    // Add YaleSites settings commands.
    $commands[] = [
      'value' => Url::fromRoute('ys_core.admin_yalesites')->toString(),
      'label' => 'YaleSites Settings',
      'command' => ':yalesites',
    ];

    // Add YaleSites dashboard command.
    $commands[] = [
      'value' => Url::fromRoute('ys_core.admin_dashboard')->toString(),
      'label' => 'YaleSites Dashboard',
      'command' => ':dashboard',
    ];

    // Add YaleSites settings commands.
    $commands[] = [
      'value' => Url::fromRoute('ys_core.admin_site_settings')->toString(),
      'label' => 'Site Settings',
      'command' => ':site_settings',
    ];

    // Add YaleSites settings commands.
    $commands[] = [
      'value' => Url::fromRoute('ys_core.admin_header_settings')->toString(),
      'label' => 'Header Settings',
      'command' => ':header_settings',
    ];

    // Add YaleSites settings commands.
    $commands[] = [
      'value' => Url::fromRoute('ys_core.admin_footer_settings')->toString(),
      'label' => 'Footer Settings',
      'command' => ':footer_settings',
    ];

    // Add YaleSites settings commands.
    $commands[] = [
      'value' => Url::fromRoute('ys_core.admin_views_settings')->toString(),
      'label' => 'Search Settings',
      'command' => ':views_settings',
    ];

    // Add YaleSites settings commands.
    $commands[] = [
      'value' => Url::fromRoute('ys_integrations.admin_yalesites_integrations')->toString(),
      'label' => 'Integrations Settings',
      'command' => ':integrations',
    ];

    // Add URL management commands.
    $commands[] = [
      'value' => Url::fromRoute('redirect.list')->toString(),
      'label' => 'Manage Redirects',
      'command' => ':redirects',
    ];

    // Add user management commands.
    $commands[] = [
      'value' => Url::fromRoute('entity.user.collection')->toString(),
      'label' => 'Manage People',
      'command' => ':people',
    ];

    $commands[] = [
      'value' => Url::fromRoute('user.admin_create')->toString(),
      'label' => 'Add User',
      'command' => ':add_user',
    ];

    $commands[] = [
      'value' => Url::fromRoute('cas.bulk_add_cas_users')->toString(),
      'label' => 'Add CAS Users',
      'command' => ':add_cas_users',
    ];

    return $commands;
  }

}
