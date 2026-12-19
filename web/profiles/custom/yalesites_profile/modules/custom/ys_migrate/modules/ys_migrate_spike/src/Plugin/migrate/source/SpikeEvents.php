<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\source;

use Drupal\node\Plugin\migrate\source\d7\Node;

/**
 * SPIKE: D7 events, plus the event-like types the site settings step mapped.
 *
 * Event-like ruling (Michael, 2026-12-18, yalesites-org/d7-migration#44):
 * a D7 type like family_event or lectures_colloquium with a real date field
 * comes over as Events, its start from that field (spike_smartdate reads
 * ys_migrate_spike.event_date_fields).
 *
 * @MigrateSource(
 *   id = "spike_events",
 *   source_module = "node"
 * )
 */
class SpikeEvents extends Node {

  /**
   * {@inheritdoc}
   */
  public function query() {
    $map = (array) \Drupal::state()->get('ys_migrate_spike.type_map', []);
    $this->configuration['node_type'] = self::nodeTypes($map);
    return parent::query();
  }

  /**
   * The D7 types this source reads: "event" and the types mapped to events.
   */
  public static function nodeTypes(array $map): array {
    return array_values(array_unique(['event', ...array_map('strval', array_keys(array_filter($map, static fn($b) => $b === 'event')))]));
  }

}
