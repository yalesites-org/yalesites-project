<?php

namespace Drupal\ys_core\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\ys_core\Editoria11yRouteSuppressor;
use Drupal\ys_core\Plugin\PlatformAdminSetting\EnvironmentIndicatorPlatformAdminSetting;
use Drupal\ys_core\SiteimproveRouteChecker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Page-level hooks: theme registry, help, attachments, page top and CAS.
 */
class PageHooks {
  use StringTranslationTrait;

  /**
   * Constructs a PageHooks object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Routing\AdminContext $adminContext
   *   The admin route context.
   * @param \Drupal\Core\Path\CurrentPathStack $currentPath
   *   The current path stack.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'router.admin_context')] protected AdminContext $adminContext,
    #[Autowire(service: 'path.current')] protected CurrentPathStack $currentPath,
  ) {}

  /**
   * Add template file for social links.
   *
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme($existing, $type, $theme, $path): array {
    return [
      'ys_breadcrumb_block' => [
        'variables' => [
          'items' => [],
          'always_show_breadcrumbs' => FALSE,
        ],
      ],
      'ys_dashboard' => [
        'variables' => [
          'platform_version' => NULL,
          'announcements' => [],
          // Only built when the user actually has unread announcements, so this
          // stays NULL the rest of the time and the control is not rendered.
          'mark_all_read_form' => NULL,
        ],
      ],
      'ys_social_links' => [
        'variables' => [
          'icons' => [],
        ],
      ],
      'ys_search_form' => [
        'variables' => [
          'show_content_type_filter' => NULL,
          'content_type_list' => [],
        ],
      ],
      'ys_title_breadcrumb' => [
        'variables' => [
          'page_title' => NULL,
          'page_title_display' => NULL,
          'breadcrumbs_placeholder' => [],
        ],
      ],
      'ys_icon_preview' => [
        'variables' => [
          'icon_name' => NULL,
        ],
      ],
      'ys_footer_block' => [
        'variables' => [
          'footer_variation' => 'basic',
          'footer_logos' => [],
          'school_logo' => NULL,
          'school_logo_url' => '/',
          'footer_text' => NULL,
          'footer_links_col_1_heading' => NULL,
          'footer_links_col_2_heading' => NULL,
          'footer_links_col_1' => [],
          'footer_links_col_2' => [],
        ],
      ],
    ];
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help', order: Order::First)]
  public function help($route_name, RouteMatchInterface $route_match) {
    // Overrides help description.
    // This is "temporary" until core adds this functionality.
    // Uses CSS to hide the core description.
    // @see https://drupal.stackexchange.com/questions/242572/is-it-possible-to-modify-help-text-on-a-vocabulary-page
    // @see https://www.drupal.org/project/drupal/issues/487386
    switch ($route_name) {
      case 'entity.taxonomy_vocabulary.collection':

        $output = '<p class="replacement-taxonomy-help">' . $this->t('Taxonomy is used to classify website content into groups called vocabularies. Each vocabulary contains a set of terms used to categorize content. For example, an "Event Type" vocabulary contains terms like "Online" and "In-Person". This allows for easy categorization and organization of content on a website.') . '</p>';
        return $output;

      case 'entity.block_content.collection':

        $output = '<p class="replacement-block-help">' . $this->t("Reuse your content with Reusable Blocks. Once created, Reusable Blocks will be available in the Block Picker and can be added when editing content in Layout Builder. Changes made to a Reusable Block's content are reflected anywhere the Block is used.") . '</p>';
        return $output;
    }
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$page) {
    // Add Siteimprove Javascript only on production and front-facing pages.
    $config = $this->configFactory->get('config_split.config_split.production_config');
    if ($config->get('status') && SiteimproveRouteChecker::shouldLoad(
      $this->routeMatch->getRouteName(),
      $this->currentPath->getPath()
    )) {
      $page['#attached']['library'][] = 'ys_core/siteimprove';
    }
  }

  /**
   * Implements hook_page_attachments_alter().
   */
  #[Hook('page_attachments_alter')]
  public function pageAttachmentsAlter(array &$attachments) {
    // The Editoria11y accessibility checker attaches its library on every page
    // (including authoring forms), where its overlay adds no value. Remove it
    // on admin/authoring routes so it only runs on front-facing content and on
    // Editoria11y's own pages. Done in the alter so it runs after Editoria11y's
    // own hook_page_attachments().
    $libraries = $attachments['#attached']['library'] ?? [];
    if (!in_array('editoria11y/editoria11y', $libraries, TRUE)) {
      return;
    }

    $route_name = $this->routeMatch->getRouteName();
    $is_admin_route = $this->adminContext->isAdminRoute();
    if (Editoria11yRouteSuppressor::shouldSuppress($route_name, $is_admin_route)) {
      $attachments['#attached']['library'] = array_values(array_diff($libraries, [
        'editoria11y/editoria11y',
        'editoria11y/editoria11y-dashboard',
      ]));
    }
  }

  /**
   * Implements hook_page_top().
   *
   * Override environment indicator display based on ys_core.site configuration.
   */
  #[Hook('page_top', order: new OrderAfter(modules: ['environment_indicator']))]
  public function pageTop(array &$page_top) {
    // Check if environment indicator should be shown.
    $config = $this->configFactory->get('ys_core.site');
    $show_indicator = $config->get(EnvironmentIndicatorPlatformAdminSetting::CONFIG_KEY) ?? EnvironmentIndicatorPlatformAdminSetting::DISPLAY_DEFAULT;

    // If disabled, remove the environment indicator from page_top.
    if (!$show_indicator && isset($page_top['indicator'])) {
      unset($page_top['indicator']);
    }
  }

  /**
   * Implements hook_yale_cas_app_parameter_alter().
   */
  #[Hook('yale_cas_app_parameter_alter')]
  public function yaleCasAppParameterAlter(&$app_value, $event) {
    // Retrieve the ys_core config.
    $config = $this->configFactory->get('ys_core.site');
    $app_value = $config->get('cas_app_name') ?: 'yalesites';
  }

}
