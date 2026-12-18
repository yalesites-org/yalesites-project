<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\source;

use Drupal\menu_link_content\Plugin\migrate\source\MenuLink;

/**
 * SPIKE (overnight round 2): D7 menu links, including ones D7 Views made.
 *
 * Core's source only takes links the menu module made or someone customized.
 * A View's page link ("People" on delacruzlab) is a system link nobody
 * edited, so core skipped it although D7 showed it in the main menu. This
 * takes every link in the configured menus; spike_menu_parent_visible still
 * leaves out the ones D7 never showed (hidden, no route, unpublished).
 *
 * @code
 * source:
 *   plugin: spike_menu_link
 *   menu_name: [main-menu]
 * @endcode
 *
 * @MigrateSource(
 *   id = "spike_menu_link",
 *   source_module = "menu"
 * )
 */
class SpikeMenuLink extends MenuLink {

  /**
   * The D7 menus to read, with main-menu swapped for D7's own main menu.
   *
   * Michael (hub note, 2026-12-15, funding.yale.edu: "where is the site
   * menu?"): D7's "Source for the Main links" setting can name a custom menu
   * (funding's "Main Site Navigation"). The header showed that menu, so the
   * YaleSites main menu comes from it, not from the unused main-menu.
   */
  public static function mainMenuSource(array $menus, string $source): array {
    if ($source === '' || $source === 'main-menu') {
      return $menus;
    }
    return array_values(array_unique(array_map(static fn(string $m): string => $m === 'main-menu' ? $source : $m, $menus)));
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    $query = $this->select('menu_links', 'ml')
      ->fields('ml')
      ->condition('ml.menu_name', 'shortcut-set-%', 'NOT LIKE')
      ->condition('ml.router_path', ['admin/build/menu-customize/%', 'admin/structure/menu/manage/%'], 'NOT IN');
    if (isset($this->configuration['menu_name'])) {
      $query->condition('ml.menu_name', self::mainMenuSource((array) $this->configuration['menu_name'], (string) $this->variableGet('menu_main_links_source', 'main-menu')), 'IN');
    }
    // Michael (hub feedback 2026-10-27, privacy and bell lab): a "Home" link
    // to the front page is dropped; the site title already links home. One
    // with children stays, so its children keep their parent.
    $query->where("NOT ([ml].[link_path] = '<front>' AND [ml].[has_children] = 0)");
    // Dec 7 second pass (yalesite218, yalesite170; Michael: "more
    // aggressive"): a childless link to the front page in any menu goes,
    // whether it says <front>, the front node's path (node/1), its alias or
    // /home. One with children stays, so its children keep their parent.
    $front = trim((string) $this->variableGet('site_frontpage', 'node'), '/');
    $paths = ['<front>', '', 'home', $front];
    if ($front !== '') {
      $paths = array_merge($paths, $this->select('url_alias', 'ua')->fields('ua', ['alias'])->condition('ua.source', $front)->execute()->fetchCol());
    }
    $query->where("NOT (LOWER([ml].[link_path]) IN (:front[]) AND [ml].[has_children] = 0)", [':front[]' => array_values(array_unique(array_map('strtolower', $paths)))]);
    $query->leftJoin('menu_links', 'pl', '[ml].[plid] = [pl].[mlid]');
    $query->addField('pl', 'link_path', 'parent_link_path');
    $query->orderBy('ml.depth');
    $query->orderby('ml.mlid');
    return $query;
  }

}
