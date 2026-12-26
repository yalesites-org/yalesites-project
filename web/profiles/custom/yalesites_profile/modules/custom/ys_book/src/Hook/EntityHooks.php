<?php

namespace Drupal\ys_book\Hook;

use Drupal\book\BookManagerInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\node\NodeInterface;
use Drupal\ys_book\BookCollectionManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps collections correct as pages are prepared, saved and deleted.
 */
class EntityHooks {

  /**
   * Constructs an EntityHooks object.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\book\BookManagerInterface $bookManager
   *   The book manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\ys_book\BookCollectionManager $collections
   *   The collection manager.
   */
  public function __construct(
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'book.manager')] protected BookManagerInterface $bookManager,
    protected Connection $database,
    #[Autowire(service: 'ys_book.collection_manager')] protected BookCollectionManager $collections,
  ) {}

  /**
   * Implements hook_entity_prepare_form().
   */
  #[Hook('entity_prepare_form')]
  public function entityPrepareForm($entity, $operation, FormStateInterface $form_state) {
    // Only process page nodes being cloned.
    if ($entity->getEntityTypeId() !== 'node' || $entity->bundle() !== 'page') {
      return;
    }

    // Detect if this is a quick clone operation by checking the route.
    if ($this->routeMatch->getRouteName() === 'quick_node_clone.node.quick_clone') {
      // Clear book data before the form is built.
      // This runs BEFORE book_form_node_form_alter, so the book module
      // will build a clean form.
      if (isset($entity->book)) {
        $entity->book = [];
      }
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for nodes.
   */
  #[Hook('node_update')]
  public function nodeUpdate(NodeInterface $node): void {
    $this->saveMenuLinkTitle($node);

    // Scenario 1: field_collection_nav_position changed on a book root node.
    if ($node->hasField('field_collection_nav_position') && isset($node->original)) {
      $current_value = $node->get('field_collection_nav_position')->getString();
      $original_value = $node->original->get('field_collection_nav_position')->getString();

      if ($current_value !== $original_value) {
        $this->collections->invalidateNavCache($node->id());
      }
    }

    // Scenario 2: Book assignment changed (node added to, removed from,
    // or moved between books).
    $current_bid = $node->book['bid'] ?? NULL;
    $original_bid = $node->book['original_bid'] ?? $node->original->book['bid'] ?? NULL;

    if ($current_bid !== $original_bid) {
      // Invalidate both the old and new book's caches.
      if ($current_bid) {
        $this->collections->invalidateNavCache($current_bid);
      }
      if ($original_bid && $original_bid !== $current_bid) {
        $this->collections->invalidateNavCache($original_bid);
      }
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for nodes.
   */
  #[Hook('node_insert')]
  public function nodeInsert(NodeInterface $node): void {
    $this->saveMenuLinkTitle($node);
    if (!empty($node->book['bid'])) {
      $this->collections->invalidateNavCache($node->book['bid']);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for node entities.
   *
   * Keeps a node saved more than once in one request from re-inserting its
   * collection link, and prevents nested navigation position conflicts by
   * automatically resetting the navigation position to default when a node is
   * nested under another book.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    $this->keepExistingCollectionLink($node);

    // Only process nodes that have the navigation position field.
    if (!$node->hasField('field_collection_nav_position')) {
      return;
    }

    // Check if this node has a non-default navigation position.
    $nav_position = $node->get('field_collection_nav_position')->getString();

    if ($nav_position === 'in_content' || empty($nav_position)) {
      // Default position, nothing to do.
      return;
    }

    // Check if this node is in a book.
    if (empty($node->book['bid'])) {
      // Not in a book, nothing to do.
      return;
    }

    // Check if this node is a book root (bid == nid) or a child (bid != nid).
    $is_book_root = ($node->book['bid'] === 'new') || ($node->book['bid'] == $node->id());

    if (!$is_book_root) {
      // This node is a child in a book but has a non-default nav position.
      // Reset to the default.
      $node->set('field_collection_nav_position', 'in_content');
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for node entities.
   *
   * Invalidates the collection nav cache when a book node is deleted, and takes
   * the collection apart first when the page being deleted is its top-level
   * one.
   *
   * Deleting a collection's top-level page from Manage Content used to promote
   * every sub-page into the top page of a brand-new collection, because contrib
   * BookManager::deleteFromBook() re-points a book root's children at
   * themselves as new book IDs. The pages were never lost, but the editor was
   * left with a pile of junk collections cluttering the Collection dropdown and
   * no bulk way to undo it.
   *
   * Taking the collection apart here, ahead of book_node_predelete(), removes
   * every page from the outline deepest-first, so no page is ever a root with
   * children left to promote and the sub-pages come out as ordinary standalone
   * pages. That matches what "Delete collection" on Manage Content Collections
   * already does. Deleting a page in the middle of a collection is deliberately
   * untouched: contrib moves its children up under its parent and the
   * collection survives, which is the behaviour we want there.
   *
   * This must run before book: both modules are weight 0, so without the order
   * argument book_node_predelete() would promote a deleted collection's
   * sub-pages into new collections before we got the chance to take the
   * collection apart.
   *
   * @see \Drupal\ys_book\BookCollectionManager::dismantle()
   * @see yalesites-org/YaleSites-Internal#1511
   */
  #[Hook('node_predelete', order: Order::First)]
  public function nodePredelete(NodeInterface $node): void {
    if (empty($node->book['bid'])) {
      return;
    }

    if ($this->collections->isCollectionTop($node)) {
      $this->collections->dismantle((int) $node->book['bid']);
    }

    // This page may no longer be in the outline at all: the dismantle above
    // just took it out, or -- when a collection's top-level page and one of its
    // sub-pages go in the same bulk delete, which runs this hook for every
    // selected node before any of them is removed -- the top-level page's own
    // predelete already did. Contrib book_node_predelete() trusts the
    // in-memory copy and would go looking for a row that is gone, reading 'bid'
    // and 'pid' off the empty array loadBookLink() returns. Drop the stale copy
    // so it skips this node instead.
    if (!$this->bookManager->loadBookLink($node->id(), FALSE)) {
      $node->book = [];
      return;
    }

    $this->collections->invalidateNavCache($node->book['bid']);
  }

  /**
   * Saves the menu link title to the book table.
   */
  protected function saveMenuLinkTitle(NodeInterface $node): void {
    if (!$node->id()) {
      return;
    }

    // Get the title from node book data (already processed by submit handler).
    $title = NULL;
    if (isset($node->book['title'])) {
      $title = $node->book['title'];
      // Ensure it's NULL if empty or matches node title (safety check).
      if (!empty($title) && $title === $node->label()) {
        $title = NULL;
      }
    }

    // Check if book link exists in database and update the title.
    $book_link = $this->bookManager->loadBookLink($node->id(), FALSE);

    if ($book_link && !empty($book_link['bid'])) {
      $this->database->update('book')
        ->fields(['title' => $title])
        ->condition('nid', $node->id())
        ->execute();

      // BookManager::doBookTreeBuild() permanently caches the book tree
      // (including link titles) under a 'bid:<bid>' tag. That cache is only
      // busted by core on outline structure changes, so a title-only update
      // via this raw query must invalidate it manually or the tree (and any
      // nav built from it) keeps serving the stale title.
      Cache::invalidateTags(['bid:' . $book_link['bid']]);
    }
  }

  /**
   * Points a repeat save at the collection link the first save already wrote.
   *
   * Quick Node Clone saves a cloned node twice in one request: once to get a
   * node ID, then again to attach the Layout Builder blocks that need it. Both
   * saves carry the book values the clone form posted, and those contain
   * original_bid = 0 -- entityPrepareForm() clears $node->book on the clone
   * route, which sends book_node_prepare_form() down its
   * BookManager::getLinkDefaults() branch and past its own original_bid
   * correction.
   *
   * BookManager::updateOutline() reads an empty original_bid as "this outline
   * link is new" on every pass, so the second save tries to INSERT the {book}
   * row the first save already wrote. {book} is keyed on nid, so that is a
   * duplicate-key error: the second save rolls back, the editor gets a
   * site-wide error, and the clone is left published without the layout the
   * second save existed to attach.
   *
   * Naming the link the node already has makes updateOutline() take its UPDATE
   * path instead. Guarded on a link actually existing, so a genuine first
   * INSERT -- including the save-first-then-assign-a-collection workaround --
   * still creates one.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node being saved.
   *
   * @see yalesites-org/YaleSites-Internal#1490
   */
  protected function keepExistingCollectionLink(NodeInterface $node): void {
    if ($node->isNew() || empty($node->book['bid']) || !empty($node->book['original_bid'])) {
      return;
    }

    $existing = $this->bookManager->loadBookLink($node->id(), FALSE);
    if ($existing && !empty($existing['bid'])) {
      $node->book['original_bid'] = $existing['bid'];
    }
  }

}
