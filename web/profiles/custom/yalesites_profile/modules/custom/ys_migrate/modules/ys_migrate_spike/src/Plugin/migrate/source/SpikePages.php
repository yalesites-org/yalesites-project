<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\source;

use Drupal\node\Plugin\migrate\source\d7\Node;

/**
 * SPIKE (day round 12): D7 pages, plus the one node D7 uses as its homepage.
 *
 * Changlab's homepage was a "slideshow" node, greenchemistry's a custom
 * "home_page" node. The site settings step stores that node's type; adding
 * only that type keeps large sites from loading every node here, and
 * spike_front_only keeps just the homepage node of it.
 *
 * @MigrateSource(
 *   id = "spike_pages",
 *   source_module = "node"
 * )
 */
class SpikePages extends Node {

  /**
   * {@inheritdoc}
   */
  public function query() {
    $extra = (string) \Drupal::state()->get('ys_migrate_spike.front_extra_type', '');
    $this->configuration['node_type'] = array_values(array_unique(array_filter(['page', $extra])));
    return parent::query();
  }

}
