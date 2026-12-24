<?php

namespace Drupal\ys_core\Toolbar;

use Drupal\Core\Security\TrustedCallbackInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ys_core\DashboardAnnouncements;

/**
 * Lazy builder that renders the unread-announcements badge on the admin menu.
 *
 * The placeholder is attached to the Dashboard menu link in
 * `PreprocessHooks::preprocessMenu()`. Keeping the per-user count behind a lazy
 * builder lets the surrounding admin menu render stay shared across users.
 *
 * The viewer is resolved here rather than passed in as an argument.
 *
 * @see \Drupal\ys_core\Hook\PreprocessHooks::attachDashboardBadgeWalk()
 */
class DashboardToolbarLazyBuilders implements TrustedCallbackInterface {

  use StringTranslationTrait;

  public function __construct(
    protected DashboardAnnouncements $announcements,
    protected AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['renderBadge'];
  }

  /**
   * Builds the unread-announcements pill for the Dashboard menu link.
   *
   * Returns an empty render array when the user has nothing unread.
   *
   * There is no `#cache['keys']`, so the badge is rebuilt for whoever the
   * placeholder is replaced for rather than stored. That, not tag
   * invalidation, is what keeps it per-user correct: on the page pipeline
   * placeholders are rendered by HtmlResponseAttachmentsProcessor at
   * `kernel.response` priority 0, after Dynamic Page Cache has already stored
   * the response at priority 7, so these tags never reach that entry. They are
   * carried for render paths that do replace placeholders within renderRoot().
   */
  public function renderBadge(): array {
    $build = [
      '#cache' => [
        'contexts' => ['user'],
        'tags' => [
          DashboardAnnouncements::unreadCacheTag((int) $this->currentUser->id()),
          DashboardAnnouncements::FEED_CACHE_TAG,
          'config:ys_core.dashboard_settings',
        ],
        'max-age' => 3600,
      ],
    ];
    // An anonymous account resolves no unread state, so this is 0 for them.
    $count = $this->announcements->getUnreadCount($this->currentUser);
    if ($count <= 0) {
      return $build;
    }
    // ARIA ignores aria-label on a role-less span, so some screen readers read
    // only the bare number. Hide the visible pill from assistive tech and add
    // the phrase as visually hidden text; it joins the link's accessible name.
    $build['badge'] = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => $count,
      '#attributes' => [
        'class' => ['ys-dashboard-badge', 'ys-dashboard-badge--unread'],
        'aria-hidden' => 'true',
      ],
    ];
    // The leading space keeps the name from reading "Dashboard2 unread...".
    $build['label'] = [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#value' => ' ' . $this->formatPlural($count, '1 unread announcement', '@count unread announcements'),
      '#attributes' => ['class' => ['visually-hidden']],
    ];
    return $build;
  }

}
