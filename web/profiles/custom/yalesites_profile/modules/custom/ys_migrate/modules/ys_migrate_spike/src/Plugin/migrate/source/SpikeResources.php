<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\source;

use Drupal\migrate\Row;
use Drupal\node\Plugin\migrate\source\d7\Node;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\ResourceInfo;

/**
 * SPIKE: D7 nodes that become Resources, with their Publication Info.
 *
 * "publications" (round 3), plus the types the publications rule took
 * (Michael, 2026-12-18, yalesites-org/d7-migration#42). For those, each row
 * gets resource_* properties (ResourceInfo::values()) from the fields the
 * site settings step picked; a Bibliography module entry also reads the
 * module's own tables ({biblio}, {biblio_contributor},
 * {biblio_contributor_data}), since its details aren't node fields.
 *
 * @MigrateSource(
 *   id = "spike_resources",
 *   source_module = "node"
 * )
 */
class SpikeResources extends Node {

  /**
   * {@inheritdoc}
   */
  public function query() {
    $this->configuration['node_type'] = array_values(array_unique(['publications', ...array_map('strval', array_keys(self::picks()))]));
    return parent::query();
  }

  /**
   * {@inheritdoc}
   */
  public function prepareRow(Row $row) {
    $result = parent::prepareRow($row);
    $type = (string) $row->getSourceProperty('type');
    $picks = self::picks()[$type] ?? NULL;
    if ($picks === NULL) {
      return $result;
    }
    $items = [];
    foreach ($picks as $f) {
      foreach ((array) $f as $one) {
        foreach ((array) $one as $field) {
          $items[$field] = (array) $row->getSourceProperty($field);
        }
      }
    }
    $values = ResourceInfo::values($picks, $items, $this->names($picks, $items));
    if ($type === 'biblio' && $this->getDatabase()->schema()->tableExists('biblio')) {
      $biblio = $this->biblioRow((int) $row->getSourceProperty('nid'), (int) $row->getSourceProperty('vid'));
      $values = ResourceInfo::biblio($biblio, $this->contributors((int) $row->getSourceProperty('nid'), (int) $row->getSourceProperty('vid')), $this->biblioTypeName((int) ($biblio['biblio_type'] ?? 0))) + $values;
    }
    foreach (ResourceInfo::rowProperties($values) as $property => $value) {
      $row->setSourceProperty($property, $value);
    }
    return $result;
  }

  /**
   * The publications rule's field picks, by D7 type (site settings step).
   */
  private static function picks(): array {
    return (array) \Drupal::state()->get('ys_migrate_spike.resource_types', []);
  }

  /**
   * Names of the people, publishers and terms a row's fields refer to.
   *
   * A referenced node is "First Last" from its own first and last name
   * fields (JIE's book_author), else its title ("Last, First" turned round).
   */
  private function names(array $picks, array $items): array {
    $nids = [];
    $tids = [];
    $people = [];
    foreach ([...(array) ($picks['authors'] ?? []), $picks['journal'] ?? ''] as $f) {
      foreach ((array) ($items[$f] ?? []) as $item) {
        if (isset($item['target_id'])) {
          $nids[] = (int) $item['target_id'];
          // Review (Dave, yalesites-org/d7-migration#52): only an author
          // reference is a person; a publisher keeps its title as it is.
          if ($f !== ($picks['journal'] ?? '')) {
            $people[(int) $item['target_id']] = TRUE;
          }
        }
        if (isset($item['tid'])) {
          $tids[] = (int) $item['tid'];
        }
      }
    }
    $db = $this->getDatabase();
    $names = ['node' => [], 'term' => []];
    if ($tids) {
      $names['term'] = $db->query('SELECT tid, name FROM {taxonomy_term_data} WHERE tid IN (:t[])', [':t[]' => $tids])->fetchAllKeyed();
    }
    if ($nids) {
      $parts = [];
      foreach ($db->query("SELECT DISTINCT i.field_name FROM {field_config_instance} i JOIN {node} n ON n.type = i.bundle
        WHERE n.nid IN (:n[]) AND i.entity_type = 'node' AND i.deleted = 0 AND (i.field_name LIKE '%first%' OR i.field_name LIKE '%last%')", [':n[]' => $nids])->fetchCol() as $f) {
        if (!preg_match('/^[a-z0-9_]+$/', $f) || !$db->schema()->fieldExists("field_data_$f", "{$f}_value")) {
          continue;
        }
        $part = str_contains($f, 'first') ? 'first' : 'last';
        foreach ($db->query("SELECT entity_id, {$f}_value FROM {field_data_$f} WHERE entity_type = 'node' AND delta = 0 AND entity_id IN (:n[])", [':n[]' => $nids])->fetchAllKeyed() as $nid => $v) {
          $parts[$nid][$part] = trim(strip_tags((string) $v));
        }
      }
      foreach ($db->query('SELECT nid, title FROM {node} WHERE nid IN (:n[])', [':n[]' => $nids])->fetchAllKeyed() as $nid => $title) {
        $names['node'][$nid] = ResourceInfo::refName((string) $title, $parts[$nid] ?? [], isset($people[(int) $nid]));
      }
    }
    return $names;
  }

  /**
   * The {biblio} row of an entry's revision.
   */
  private function biblioRow(int $nid, int $vid): array {
    return (array) ($this->getDatabase()->query('SELECT * FROM {biblio} WHERE nid = :n AND vid = :v', [':n' => $nid, ':v' => $vid])->fetchAssoc() ?: []);
  }

  /**
   * The name of a Bibliography publication type (Journal Article), or ''.
   *
   * Michael (approvals board, 2026-12-19): it is the Resource's Category.
   */
  private function biblioTypeName(int $tid): string {
    $db = $this->getDatabase();
    if ($tid <= 0 || !$db->schema()->tableExists('biblio_types')) {
      return '';
    }
    return (string) ($db->query('SELECT name FROM {biblio_types} WHERE tid = :t', [':t' => $tid])->fetchField() ?: '');
  }

  /**
   * An entry's contributors, with their names.
   */
  private function contributors(int $nid, int $vid): array {
    $db = $this->getDatabase();
    if (!$db->schema()->tableExists('biblio_contributor') || !$db->schema()->tableExists('biblio_contributor_data')) {
      return [];
    }
    return $db->query('SELECT c.auth_category, c.rank, d.name, d.firstname, d.lastname FROM {biblio_contributor} c
      JOIN {biblio_contributor_data} d ON d.cid = c.cid WHERE c.nid = :n AND c.vid = :v ORDER BY c.rank', [':n' => $nid, ':v' => $vid])->fetchAll(\PDO::FETCH_ASSOC);
  }

}
