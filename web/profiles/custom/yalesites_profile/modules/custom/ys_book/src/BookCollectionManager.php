<?php

namespace Drupal\ys_book;

use Drupal\book\BookManagerInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\node\NodeInterface;

/**
 * Queries, dismantles and refreshes content collections.
 *
 * A content collection is a Drupal book.
 */
class BookCollectionManager {

  /**
   * Constructs a BookCollectionManager object.
   *
   * @param \Drupal\book\BookManagerInterface $bookManager
   *   The book manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The default cache backend.
   */
  public function __construct(
    protected BookManagerInterface $bookManager,
    protected Connection $database,
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Checks whether a node is the top-level page of a content collection.
   *
   * A collection's outline rows all carry the top page's node ID as their book
   * ID, so the top page is the one whose book ID is its own node ID.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to check.
   *
   * @return bool
   *   TRUE if the node is a collection's top-level page.
   */
  public function isCollectionTop(NodeInterface $node): bool {
    return !empty($node->book['bid']) && $node->book['bid'] == $node->id();
  }

  /**
   * Gets all node IDs belonging to a book.
   *
   * @param int $bid
   *   The book ID.
   *
   * @return array
   *   An array of node IDs in the book.
   */
  public function getAllBookNids(int $bid): array {
    return $this->database->select('book', 'b')
      ->fields('b', ['nid'])
      ->condition('b.bid', $bid)
      ->execute()
      ->fetchCol();
  }

  /**
   * Invalidates all collection navigation caches for a book.
   *
   * This clears:
   * 1. The persistent cache entry for the navigation position function.
   * 2. The rendered navigation block cache (tagged by bookTreeOutput).
   * 3. The rendered page cache for all nodes in the book so headers re-render.
   *
   * @param int $bid
   *   The book ID (nid of the root book node).
   * @param int[]|null $nids
   *   (optional) The node IDs in the book. Callers that have already removed
   *   the book outline rows (for example when deleting a whole collection) must
   *   pass the node IDs captured beforehand, since they can no longer be
   *   queried. Defaults to querying the current members of the book.
   */
  public function invalidateNavCache(int $bid, ?array $nids = NULL): void {
    // 1. Delete the persistent navigation position cache entry.
    $this->cache->delete('collection:nav_position:' . $bid);

    // 2. Invalidate the custom cache tag used by the preprocess functions.
    // This will invalidate the render cache for all pages that checked
    // the navigation position for this book.
    Cache::invalidateTags(['ys_collection_nav:' . $bid]);

    // 3. Invalidate the cache tag that bookTreeOutput() sets on the navigation
    // block render array. Without this, the block render cache keeps serving
    // the old page order even after weights are saved.
    Cache::invalidateTags(['config:system.book.' . $bid]);

    // 4. Invalidate node cache tags for all nodes in the book.
    // This ensures the rendered pages are rebuilt with the new header.
    $nids = $nids ?? $this->getAllBookNids($bid);
    if (!empty($nids)) {
      $tags = [];
      foreach ($nids as $nid) {
        $tags[] = 'node:' . $nid;
      }
      Cache::invalidateTags($tags);
    }
  }

  /**
   * Deletes a content collection while keeping its pages as standalone content.
   *
   * This removes every page from the book outline, dismantling the collection
   * grouping and navigation, without deleting any page node. Pages are removed
   * deepest-first so the contrib book manager never promotes a child into a new
   * standalone collection: BookManager::deleteFromBook() only promotes the
   * children of a top-level page, and by the time the top-level page is reached
   * it has no remaining children.
   *
   * @param int $bid
   *   The book ID (nid of the collection's top-level page).
   */
  public function dismantle(int $bid): void {
    // Capture the node IDs before removing outline rows so the caches can still
    // be invalidated afterwards.
    $nids = $this->getAllBookNids($bid);
    if (empty($nids)) {
      return;
    }

    // Order the pages deepest-first before removing them from the outline.
    $links = $this->bookManager->loadBookLinks($nids, FALSE);
    usort($links, fn(array $a, array $b) => $b['depth'] <=> $a['depth']);

    foreach ($links as $link) {
      $this->bookManager->deleteFromBook((int) $link['nid']);
    }

    $this->invalidateNavCache($bid, $nids);
  }

}
