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
   * {@inheritdoc}
   */
  public function query() {
    $query = $this->select('menu_links', 'ml')
      ->fields('ml')
      ->condition('ml.menu_name', 'shortcut-set-%', 'NOT LIKE')
      ->condition('ml.router_path', ['admin/build/menu-customize/%', 'admin/structure/menu/manage/%'], 'NOT IN');
    if (isset($this->configuration['menu_name'])) {
      $query->condition('ml.menu_name', (array) $this->configuration['menu_name'], 'IN');
    }
    // Michael (hub feedback 2026-10-27, privacy and bell lab): a "Home" link
    // to the front page is dropped; the site title already links home. One
    // with children stays, so its children keep their parent.
    $query->where("NOT ([ml].[link_path] = '<front>' AND [ml].[has_children] = 0)");
    $query->leftJoin('menu_links', 'pl', '[ml].[plid] = [pl].[mlid]');
    $query->addField('pl', 'link_path', 'parent_link_path');
    $query->orderBy('ml.depth');
    $query->orderby('ml.mlid');
    return $query;
  }

}
