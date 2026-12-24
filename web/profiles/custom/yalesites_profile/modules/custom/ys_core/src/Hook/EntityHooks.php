<?php

namespace Drupal\ys_core\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\NodeInterface;
use Drupal\ys_core\Menu\MenuLinkDraftState;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Entity hooks.
 *
 * Covers cache invalidation, entity type alterations and menu link syncing.
 */
class EntityHooks {

  /**
   * Constructs a EntityHooks object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Cache\CacheBackendInterface|null $dynamicPageCache
   *   The dynamic page cache bin, NULL where dynamic_page_cache is not
   *   installed.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Closure $dashboardAnnouncements
   *   Returns the dashboard announcements service. A closure because these
   *   hooks are built while entity types are still being discovered, which is
   *   too early for the services the announcements need.
   * @param \Drupal\ys_core\Menu\MenuLinkDraftState $menuLinkDraftState
   *   The pending menu link state.
   * @param ?object $pathautoGenerator
   *   The Pathauto generator, NULL when Pathauto is not installed.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'cache.dynamic_page_cache')] protected ?CacheBackendInterface $dynamicPageCache,
    protected ConfigFactoryInterface $configFactory,
    #[AutowireServiceClosure('ys_core.dashboard_announcements')] protected \Closure $dashboardAnnouncements,
    #[Autowire(service: 'ys_core.menu_link_draft_state')] protected MenuLinkDraftState $menuLinkDraftState,
    #[Autowire(service: 'pathauto.generator')] protected ?object $pathautoGenerator = NULL,
  ) {}

  /**
   * Implements hook_ENTITY_update().
   *
   * Clears the cache for rendered items on taxonomy term update.
   */
  #[Hook('taxonomy_term_update')]
  public function taxonomyTermUpdate() {
    Cache::invalidateTags(['rendered']);
  }

  /**
   * Implements hook_ENTITY_insert().
   *
   * Refresh the announcements feed cache when a new post is created on a site
   * that is publishing the announcements feed.
   */
  #[Hook('node_insert')]
  public function nodeInsert($node) {
    $this->clearAnnouncementsCacheIfSource($node);
  }

  /**
   * Implements hook_ENTITY_delete().
   *
   * Refresh the announcements feed cache when a post is deleted on a site
   * that is publishing the announcements feed.
   */
  #[Hook('node_delete')]
  public function nodeDelete($node) {
    $this->clearAnnouncementsCacheIfSource($node);
  }

  /**
   * Implements hook_ENTITY_update().
   *
   * Clears entity and page cache when field_external_source is updated on a
   * node. This ensures the ExternalSourceRedirectSubscriber sees fresh field
   * data. Also applies a published draft's pending menu link changes.
   */
  #[Hook('node_update')]
  public function nodeUpdate($node) {
    $this->clearAnnouncementsCacheIfSource($node);
    $this->publishPendingMenuLinks($node);

    // Only process nodes that have the external source field.
    if (!$node->hasField('field_external_source')) {
      return;
    }

    // Check if the external source field was changed.
    $original_node = $node->original;
    if (!$original_node || !$original_node->hasField('field_external_source')) {
      return;
    }

    // Get current and original field values.
    // Use first() and getValue() to properly access link field data.
    $current_field = $node->get('field_external_source')->first();
    $current_value = $current_field ? $current_field->getValue() : NULL;
    $current_uri = $current_value['uri'] ?? '';

    $original_field = $original_node->get('field_external_source')->first();
    $original_value = $original_field ? $original_field->getValue() : NULL;
    $original_uri = $original_value['uri'] ?? '';

    // If the external source URL has changed, invalidate relevant caches. This
    // handles all cases: value to empty, empty to value, value to different
    // value.
    if ($current_uri !== $original_uri) {
      // Clear multiple cache layers that could affect the redirect behavior:
      $cache_tags = [
        // Node-specific cache.
        'node:' . $node->id(),
        // General render cache.
        'rendered',
        // Response cache.
        'response',
        // Page cache.
        'page',
        // HTTP response cache.
        'http_response',
      ];
      Cache::invalidateTags($cache_tags);

      // Clear entity storage cache to ensure fresh data for the event
      // subscriber.
      $this->entityTypeManager->getStorage('node')->resetCache([$node->id()]);

      // Clear the dynamic page cache for comprehensive coverage.
      $this->dynamicPageCache?->invalidateAll();
    }
  }

  /**
   * Implements hook_entity_type_alter().
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types) {
    if (isset($entity_types['taxonomy_vocabulary'])) {
      // Override the collection route class for taxonomy vocabularies.
      // @see /admin/structure/taxonomy
      $entity_types['taxonomy_vocabulary']->setHandlerClass('list_builder', 'Drupal\ys_core\YaleSitesVocabularyListBuilder');
    }

    // Enforce the item limits on Tabs, Quick Links, Link Grid, Gallery and
    // Media Grid on the server, so they hold when the browser check is skipped.
    // @see \Drupal\ys_core\Plugin\Validation\Constraint\BlockItemCountConstraintValidator
    if (isset($entity_types['block_content'])) {
      $entity_types['block_content']->addConstraint('YsBlockItemCount');
    }
  }

  /**
   * Implements hook_entity_display_build_alter().
   *
   * Drops the Office Hours Closed control's marker from every formatter's
   * output. The widget (js/office-hours-widget.js) stores it as the day's
   * comment, and only atomic's Office Hours block template knows to hide it, so
   * any other render of the field (a View, another display, a markdown feed)
   * would print it as the day's note. Every one of those builds the field
   * through an entity view display, which is where this runs.
   */
  #[Hook('entity_display_build_alter')]
  public function entityDisplayBuildAlter(array &$build, array $context) {
    foreach (Element::children($build) as $field_name) {
      if (($build[$field_name]['#field_type'] ?? NULL) === 'office_hours') {
        static::stripOfficeHoursClosedMarker($build[$field_name]);
      }
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for menu_link_content.
   *
   * Applies the "Hide from menu" choice from the node form to the link core is
   * about to save. A published save supersedes any pending revision a draft
   * left behind; a draft save is stored as a pending revision, never the live
   * link.
   */
  #[Hook('menu_link_content_presave')]
  public function menuLinkContentPresave(MenuLinkContent $link) {
    $enabled = $this->menuLinkDraftState->getPendingEnabled($link->id());
    if ($enabled !== NULL) {
      $link->set('enabled', $enabled);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for menu_link_content.
   *
   * A page's alias is built from its menu link's parent, but nothing rebuilds
   * it when the link goes away: the node form deletes the link after saving the
   * node, and menu admin deletes do not save the node at all. Rebuild it now,
   * as the node's next save would, so the page leaves its section's web address
   * right away.
   */
  #[Hook('menu_link_content_delete')]
  public function menuLinkContentDelete(MenuLinkContent $link) {
    if ($this->pathautoGenerator === NULL) {
      return;
    }
    $url = $link->getUrlObject();
    if (!$url->isRouted() || $url->getRouteName() !== 'entity.node.canonical') {
      return;
    }
    $node = $this->entityTypeManager->getStorage('node')->load($url->getRouteParameters()['node'] ?? 0);
    if ($node) {
      $this->pathautoGenerator->updateEntityAlias($node, 'update');
    }
  }

  /**
   * Clears the announcements cache when a post changes on a source site.
   *
   * Without this, the consumer keyvalue cache holds the previous set of items
   * for up to an hour, so newly-published announcements would not appear on the
   * dashboard or in the toolbar badge until that window expires.
   */
  protected function clearAnnouncementsCacheIfSource($node) {
    if (!$node instanceof NodeInterface) {
      return;
    }
    if ($node->bundle() !== 'post') {
      return;
    }
    if (!$this->configFactory->get('ys_core.dashboard_settings')->get('announcements_source_enabled')) {
      return;
    }
    // Clear the consumer's parsed-feed keyvalue and bust the dashboard/badge
    // render caches via FEED_CACHE_TAG.
    ($this->dashboardAnnouncements)()->clearCache();

    // Also bust the source endpoint's HTTP response cache. Drupal auto-
    // invalidates `node_list:post` on insert and delete, but NOT on update — so
    // a draft being published (an update) would leave the cached feed response
    // serving stale items until the cache lifetime expires.
    Cache::invalidateTags(['node_list:post']);
  }

  /**
   * Applies a node's pending menu link revisions when its draft is published.
   *
   * The node form saves "Hide from menu" on a draft as a pending link revision
   * and its submit handler makes it live on publish. Publishing elsewhere (the
   * content moderation "Change to" control, bulk or scheduled publish) skips
   * that handler, so do it here. Only a save that starts from the pending
   * draft counts; re-saving or reverting to another revision leaves it alone.
   */
  protected function publishPendingMenuLinks(NodeInterface $node): void {
    // $node->original is not the live revision on Drupal 11.4 (it is the
    // revision being saved), so the live-versus-draft test is the
    // newest-revision check below, not a comparison with it.
    if (!$node->isDefaultRevision()) {
      return;
    }
    // The save must start from the draft itself, the newest revision before
    // this one. Reverting to an older revision, or re-saving the live revision
    // while a newer draft exists, leaves the draft unpublished.
    $previous = $this->entityTypeManager->getStorage('node')->getQuery()
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition('nid', $node->id())
      ->condition('vid', $node->getRevisionId(), '<')
      ->sort('vid', 'DESC')
      ->range(0, 1)
      ->execute();
    if (key($previous) != $node->getLoadedRevisionId()) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('menu_link_content');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('link.uri', ['entity:node/' . $node->id(), 'internal:/node/' . $node->id()], 'IN')
      ->execute();
    foreach ($storage->loadMultiple($ids) as $id => $link) {
      if (!$link->isLatestRevision()) {
        $latest = $this->menuLinkDraftState->getActive($id);
        $latest->setNewRevision(TRUE);
        $latest->isDefaultRevision(TRUE);
        $latest->save();
      }
    }
  }

  /**
   * Removes the Closed marker from every formatted string in a field build.
   *
   * The contrib formatters join a day's comments into one string before this
   * runs, so the marker is cut out together with one adjacent ", " separator.
   *
   * @param array $element
   *   The office_hours field's render array, walked recursively. Objects (the
   *   field items themselves) are left untouched, so the stored value and
   *   atomic's own filter on it are unaffected.
   */
  protected static function stripOfficeHoursClosedMarker(array &$element): void {
    foreach ($element as &$value) {
      if (is_array($value)) {
        static::stripOfficeHoursClosedMarker($value);
      }
      elseif (is_string($value) && str_contains($value, '__ys_office_hours_closed__')) {
        // Must match CLOSED_MARKER in js/office-hours-widget.js.
        $value = preg_replace('/__ys_office_hours_closed__(, )?|, __ys_office_hours_closed__$/', '', $value);
      }
    }
  }

}
