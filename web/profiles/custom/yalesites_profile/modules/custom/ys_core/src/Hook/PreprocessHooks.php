<?php

namespace Drupal\ys_core\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\TitleResolverInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Path\CurrentPathStack;
use Drupal\Core\Path\PathMatcherInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\node\Entity\Node;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\ys_core\FormErrorDescription;
use Drupal\ys_core\PlatformAdminCheckerInterface;
use Drupal\ys_core\Plugin\PlatformAdminSetting\EnvironmentIndicatorPlatformAdminSetting;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Preprocess hooks for blocks, regions, menus, pages and form elements.
 */
class PreprocessHooks {
  use StringTranslationTrait;

  /**
   * Constructs a PreprocessHooks object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Path\CurrentPathStack $currentPath
   *   The current path stack.
   * @param \Drupal\path_alias\AliasManagerInterface|null $aliasManager
   *   The path alias manager, NULL where path_alias is not installed.
   * @param \Drupal\Core\Path\PathMatcherInterface $pathMatcher
   *   The path matcher.
   * @param \Drupal\Core\Image\ImageFactory $imageFactory
   *   The image factory.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\Core\Controller\TitleResolverInterface $titleResolver
   *   The title resolver.
   * @param \Drupal\ys_core\PlatformAdminCheckerInterface $platformAdminChecker
   *   The platform admin checker.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected RendererInterface $renderer,
    protected EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'path.current')] protected CurrentPathStack $currentPath,
    #[Autowire(service: 'path_alias.manager')] protected ?AliasManagerInterface $aliasManager,
    protected PathMatcherInterface $pathMatcher,
    protected ImageFactory $imageFactory,
    protected RequestStack $requestStack,
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'title_resolver')] protected TitleResolverInterface $titleResolver,
    #[Autowire(service: 'ys_core.platform_admin_checker')] protected PlatformAdminCheckerInterface $platformAdminChecker,
    #[Autowire(service: 'current_user')] protected AccountProxyInterface $currentUser,
    protected MessengerInterface $messenger,
  ) {}

  /**
   * Implements hook_preprocess_block().
   */
  #[Hook('preprocess_block')]
  public function preprocessBlock(&$variables) {
    $config = $this->configFactory->get('ys_core.social_links');

    // Add the cache tag, so that the theme setting information is rebuilt
    // when the config is saved.
    // Via: https://drupal.stackexchange.com/questions/266379/how-to-clear-cache-for-config-entity-after-making-changes
    $this->renderer->addCacheableDependency($variables, $config);

    // Supports the post lead-in (field_teaser_lead_in) on reference cards.
    if ($variables['plugin_id'] == 'inline_block:reference_card') {

      if (!isset($variables['content']['field_show_teaser_lead_in']) && !isset($variables['content']['field_content_ref'])) {
        return;
      }

      $showEyebrow = 0;
      if (isset($variables['content']['field_show_teaser_lead_in'][0])) {
        $showEyebrow = $variables['content']['field_show_teaser_lead_in'][0]['#markup'];
      }

      $node = ($variables['content']['field_content_ref'][0]) ?? NULL;
      if ($node && $node['#node'] instanceof Node) {
        $node['#node']->show_eyebrow = $showEyebrow;
      }
    }

  }

  /**
   * Passes the config to enable/disable search form into templates.
   *
   * Implements hook_preprocess_region().
   */
  #[Hook('preprocess_region')]
  public function preprocessRegion(&$variables) {
    $config = $this->configFactory->get('ys_core.header_settings');
    if ($variables['elements']['#region'] == 'header') {
      $variables['utility_nav__search'] = ($config->get('search')) ? $config->get('search')['enable_search_form'] : NULL;
      $variables['utility_nav__link__content'] = $config->get('cta_content') ?? NULL;
      $variables['utility_nav__link__url'] = $config->get('cta_url') ?? NULL;
      // Responsive image render array for focus header image.
      if ($focusHeaderImageId = $config->get('focus_header_image')) {
        // There are cases where the id is really an array of images over one.
        // We ensure that there will be only one numeric ID.
        if (is_numeric($focusHeaderImageId)) {
          if ($focusHeaderImageMedia = $this->entityTypeManager->getStorage('media')->load($focusHeaderImageId)) {
            $fileEntity = $this->entityTypeManager->getStorage('file');
            $focusHeaderImageFileUri = $fileEntity->load($focusHeaderImageMedia->field_media_image->target_id)->getFileUri();
            $focusHeaderImageRender = [
              '#type' => 'responsive_image',
              '#responsive_image_style_id' => 'background_image_focus_header',
              '#uri' => $focusHeaderImageFileUri,
              '#attributes' => [
                'alt' => $focusHeaderImageMedia->get('field_media_image')->first()->get('alt')->getValue(),
              ],
            ];

            $path = $this->currentPath->getPath();
            $alias = $this->aliasManager?->getAliasByPath($path);
            $frontPage = $this->configFactory->get('system.site')->get('page.front');

            // See if the path is the front page.
            $isFrontPage = ($alias == $frontPage || $path == $frontPage || $this->pathMatcher->isFrontPage());
            $variables['site_header__background_image'] = $isFrontPage ? $focusHeaderImageRender : FALSE;
          }
          else {
            $this->clearFocusHeaderImageConfig('ys_core.header_settings');
          }
        }
        else {
          $this->clearFocusHeaderImageConfig('ys_core.header_settings');
        }
      }
    }
  }

  /**
   * Implements theme_preprocess_menu().
   */
  #[Hook('preprocess_menu')]
  public function preprocessMenu(&$variables) {
    if ($variables['menu_name'] === 'admin') {
      $this->attachDashboardBadge($variables);
    }
    if ($variables['menu_name'] == 'main') {
      // If submenu, add the top level link as the first link in the submenu.
      foreach ($variables['items'] as &$menuItem) {
        // Skip menu items that do not have subitems.
        if (empty($menuItem['below'])) {
          continue;
        }

        // Clone top level menu item.
        $clonedMenuItem = $menuItem;

        // We don't want any other subitems, just the top level.
        $clonedMenuItem['below'] = NULL;

        // Main menu items get the heading treatment.
        // @see component-library-twig/components/02-molecules/menu/_yds-menu-item.twig
        $clonedMenuItem['list__item__is_heading'] = TRUE;

        // Get the CTA text from menu item extras field. (for mega menu)
        $clonedMenuItem['heading_cta'] = $clonedMenuItem['entity']->get('field_menu_top_level_link_cta')->value ?: $this->t('Explore @title', ['@title' => $clonedMenuItem['title']]);

        // Default the node_title to the menu title.
        $clonedMenuItem['node_title'] = $clonedMenuItem['title'];

        // If the menu item is associated with a node, replace the node_title
        // with the node's title.
        if ($menuItem['url']->isRouted()) {
          $routeParameters = $menuItem['url']->getRouteParameters();

          if (array_key_exists('node', $routeParameters)) {
            $nodeId = $routeParameters['node'];

            if ($nodeId) {
              /** @var \Drupal\node\Entity\Node $node */
              $node = $this->entityTypeManager->getStorage('node')->load($nodeId);

              if ($node) {
                $clonedMenuItem['node_title'] = $node->getTitle();
              }
            }
          }
        }

        // Add cloned item to the beginning of the menu.
        array_unshift($menuItem['below'], $clonedMenuItem);
      }
    }
    // CAS bulk add menu item title change,
    // and remove Add user for non-platform admins.
    if (!empty($variables['items'])) {
      $has_platform_admin = $this->platformAdminChecker
        ->isPlatformAdmin();
      foreach ($variables['items'] as &$item) {
        // These are submenu items.
        if (!empty($item['below'])) {
          foreach ($item['below'] as $subkey => &$subitem) {
            if (isset($subitem['url']) && $subitem['url']->isRouted()) {
              $route_name = $subitem['url']->getRouteName();
              if ($route_name === 'cas.bulk_add_cas_users') {
                $subitem['title'] = $this->t('Add NetID User(s)');
              }
              if ($route_name === 'user.admin_create' && !$has_platform_admin) {
                unset($item['below'][$subkey]);
              }
            }
          }
        }
      }
    }

    // Replace menu item URLs with external source URLs where applicable. When a
    // menu item points to a node that has a populated field_external_source,
    // swap the routed (internal) Url for one built from the external URI. The
    // yds-text-link / getUrlType() cascade then classifies the link as external
    // and applies the with-icon class plus data-link-type="external" attribute
    // automatically.
    if (!empty($variables['items'])) {
      $this->applyExternalSourceToMenuItems($variables['items']);
    }
  }

  /**
   * Implements hook_preprocess_page().
   */
  #[Hook('preprocess_page')]
  public function preprocessPage(&$variables) {
    // Add the cache tag, so that the theme setting information is rebuilt
    // when the config is saved.
    // Via: https://drupal.stackexchange.com/questions/266379/how-to-clear-cache-for-config-entity-after-making-changes
    $config = $this->configFactory->get('ys_core.header_settings');
    $this->renderer->addCacheableDependency($variables, $config);
  }

  /**
   * Implements hook_preprocess_html().
   */
  #[Hook('preprocess_html', order: new OrderAfter(modules: ['environment_indicator']))]
  public function preprocessHtml(&$variables) {
    // Adds the content type in a class to support specific content type
    // styling.
    $variables['attributes']['class'][] = isset($variables['node_type']) ? "ys-content-type-{$variables['node_type']}" : NULL;

    // Add font pairing data attributes to body tag. Heading font and the two
    // numeral styles are independent choices - see ys_core_update_10021().
    $config = $this->configFactory->get('ys_core.site');
    $variables['attributes']['data-heading-font'] = $config->get('font_pairing.heading_font') ?? 'yalenew';
    $variables['attributes']['data-heading-numerals'] = $config->get('font_pairing.heading_numerals') ?? 'oldstyle';
    $variables['attributes']['data-body-numerals'] = $config->get('font_pairing.body_numerals') ?? 'oldstyle';

    // Remove environment indicator CSS class if the indicator is disabled.
    $show_indicator = $config->get(EnvironmentIndicatorPlatformAdminSetting::CONFIG_KEY) ?? EnvironmentIndicatorPlatformAdminSetting::DISPLAY_DEFAULT;
    if (!$show_indicator) {
      // Remove environment-indicator class if it exists.
      $classes = $variables['attributes']['class'] ?? [];
      $variables['attributes']['class'] = array_filter($classes, function ($class) {
        return $class !== 'environment-indicator';
      });
    }
  }

  /**
   * Implements hook_preprocess_image_widget() for SiteSettingsForm.php.
   */
  #[Hook('preprocess_image_widget')]
  public function preprocessImageWidget(&$variables) {
    /*
     * Used for previewing the managed file for favicons and others.
     * @see web/profiles/custom/yalesites_profile/modules/custom/ys_core/src/Form/SiteSettingsForm.php
     * @see
     * https://drupal.stackexchange.com/questions/212480/form-api-image-preview
     */
    $element = $variables['element'];

    if (isset($element['#use_preview'])) {

      $variables['attributes'] = [
        'class' => [
          'image-widget',
          'js-form-managed-file',
          'form-managed-file',
          'clearfix',
        ],
      ];

      $config = $this->configFactory->get('system.site');
      $variables['site_name'] = $config->get('name');

      if (!empty($element['fids']['#value'])) {
        $file = reset($element['#files']);
        $element['file_' . $file->id()]['filename']['#suffix'] = ' <span class="file-size">(' . ByteSizeMarkup::create($file->getSize()) . ')</span> ';
        $file_variables = [
          'style_name' => $element['#preview_image_style'],
          'uri' => $file->getFileUri(),
        ];

        // Determine image dimensions.
        if (isset($element['#value']['width']) && isset($element['#value']['height'])) {
          $file_variables['width'] = $element['#value']['width'];
          $file_variables['height'] = $element['#value']['height'];
        }
        else {
          $image = $this->imageFactory->get($file->getFileUri());
          if ($image->isValid()) {
            $file_variables['width'] = $image->getWidth();
            $file_variables['height'] = $image->getHeight();
          }
          else {
            $file_variables['width'] = $file_variables['height'] = NULL;
          }
        }

        $element['preview'] = [
          '#weight' => -10,
          '#theme' => 'image_style',
          '#width' => $file_variables['width'],
          '#height' => $file_variables['height'],
          '#style_name' => $file_variables['style_name'],
          '#uri' => $file_variables['uri'],
        ];

        // Store the dimensions in the form so the file doesn't have to be
        // accessed again. This is important for remote files.
        $element['width'] = [
          '#type' => 'hidden',
          '#value' => $file_variables['width'],
        ];
        $element['height'] = [
          '#type' => 'hidden',
          '#value' => $file_variables['height'],
        ];
      }
      else {
        $variables['fallback_image'] = TRUE;
      }

      // Sets a twig variable to use the favicon preview.
      // @see web/themes/custom/ys_admin_theme/templates/content-edit/image-widget.html.twig
      $variables['use_favicon_preview'] = $element['#use_favicon_preview'] ?? NULL;
      $variables['use_svg_preview'] = $element['#use_svg_preview'] ?? NULL;

      // After a refused upload the preview would sit between the field and its
      // error message, pushing the reason (for example "image is too small")
      // below the fold. The favicon template hides the preview while the field
      // has an error so the reason shows directly under the input.
      $variables['favicon_has_error'] = !empty($element['#errors']);

      $variables['data'] = [];
      foreach (Element::children($element) as $child) {
        $variables['data'][$child] = $element[$child];
      }
    }
  }

  /**
   * Implements preprocess_views_view_unformatted().
   */
  #[Hook('preprocess_views_view_unformatted')]
  public function preprocessViewsViewUnformatted(&$variables) {
    /* Added because taxonomy term view normally relies on a title block to get
     * the title on the page, we need the title inside a component.
     * @see views-view-unformatted--taxonomy-term.html.twig in
     * atomic/templates/views
     */
    $request = $this->requestStack->getCurrentRequest();
    if ($route = $request->attributes->get(RouteObjectInterface::ROUTE_OBJECT)) {
      $routeName = $this->routeMatch->getRouteName();
      if ($routeName == 'entity.taxonomy_term.canonical') {
        $title = $this->titleResolver->getTitle($request, $route);
        $variables['title'] = $title['#markup'] ?? NULL;
      }
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for form_element.
   */
  #[Hook('preprocess_form_element')]
  public function preprocessFormElement(&$variables) {
    FormErrorDescription::preprocessFormElement($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for datetime_wrapper.
   */
  #[Hook('preprocess_datetime_wrapper')]
  public function preprocessDatetimeWrapper(&$variables) {
    FormErrorDescription::preprocessFormElement($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for fieldset.
   */
  #[Hook('preprocess_fieldset')]
  public function preprocessFieldset(&$variables) {
    FormErrorDescription::preprocessGroup($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for media_library_element.
   */
  #[Hook('preprocess_media_library_element')]
  public function preprocessMediaLibraryElement(&$variables) {
    FormErrorDescription::preprocessMediaLibraryElement($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for input.
   */
  #[Hook('preprocess_input')]
  public function preprocessInput(&$variables) {
    FormErrorDescription::preprocessControl($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for select.
   */
  #[Hook('preprocess_select')]
  public function preprocessSelect(&$variables) {
    FormErrorDescription::preprocessControl($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for textarea.
   */
  #[Hook('preprocess_textarea')]
  public function preprocessTextarea(&$variables) {
    FormErrorDescription::preprocessControl($variables);
  }

  /**
   * Replaces menu item URLs with external source URLs where applicable.
   *
   * Recursively walks the menu tree. When an item points to a node whose
   * field_external_source field has a value, the item's Url is replaced with a
   * Url built from that external URI. This mirrors the behavior of the
   * canonical-page redirect in ExternalSourceRedirectSubscriber so menu links
   * resolve to the same destination as visiting the node directly.
   *
   * @param array $items
   *   The menu items render array (mutated by reference).
   */
  protected function applyExternalSourceToMenuItems(array &$items) {
    $node_storage = $this->entityTypeManager->getStorage('node');

    foreach ($items as &$item) {
      if (!empty($item['url'])
        && $item['url'] instanceof Url
        && $item['url']->isRouted()
        && $item['url']->getRouteName() === 'entity.node.canonical'
      ) {
        $route_parameters = $item['url']->getRouteParameters();
        if (!empty($route_parameters['node'])) {
          $node = $node_storage->load($route_parameters['node']);
          if ($node
            && $node->hasField('field_external_source')
            && !$node->get('field_external_source')->isEmpty()
          ) {
            $external_uri = $node->get('field_external_source')->first()->getValue()['uri'] ?? NULL;
            if (!empty($external_uri)) {
              try {
                $item['url'] = Url::fromUri($external_uri);
              }
              catch (\Exception $e) {
                // Invalid URI; leave the original (internal) Url in place.
              }
            }
          }
        }
      }
      if (!empty($item['below'])) {
        $this->applyExternalSourceToMenuItems($item['below']);
      }
    }
  }

  /**
   * Helper function to clear the focus header image config.
   *
   * @param string $configName
   *   The name of the config to clear the focus header on.
   */
  protected function clearFocusHeaderImageConfig($configName) {
    $config = $this->configFactory->getEditable($configName);
    $config->clear('focus_header_image')->save();

    $headerSettingsPath = Url::fromRoute('ys_core.admin_header_settings')->toString();
    $message = $this->t(
      'Note, the focus header image has been deleted.  You may set a new one in the <a href=":header_settings_path">header settings form<a>.',
      [
        ':header_settings_path' => $headerSettingsPath,
      ]
    );

    $this->messenger->addError($message);
  }

  /**
   * Attaches the unread-announcements badge to the Dashboard admin menu link.
   *
   * Wraps the link title in an inline template that includes a #lazy_builder
   * placeholder. This keeps the surrounding admin menu render cache shared
   * across users while the count is resolved per-user at render time.
   */
  public function attachDashboardBadge(array &$variables) {
    if ($this->currentUser->isAnonymous()) {
      return;
    }
    if (static::attachDashboardBadgeWalk($variables['items'])) {
      $variables['#attached']['library'][] = 'ys_core/dashboard_badge';
    }
  }

  /**
   * Recursively walks menu items looking for the Dashboard link to badge.
   *
   * The admin menu nests its real top-level entries under a root
   * `system.admin` wrapper, so we cannot assume the link is at depth 0.
   *
   * The #lazy_builder deliberately takes no arguments -- do not "helpfully"
   * pass the uid. The placeholder's parent is core's toolbar, render cached as
   * `keys: ['toolbar'], contexts: ['user.permissions']`, so a single entry is
   * shared by every user holding the same permissions, and a placeholder's own
   * cache metadata cannot make it vary per user (createPlaceholder() returns
   * only #markup and #attached). The token is a hash of the placeholder array,
   * arguments included, so a uid baked in here is one editor's uid frozen into
   * an entry everyone else reads: they would see that editor's count, and
   * clearing their own read state could not invalidate an entry tagged for
   * somebody else. Resolving the viewer inside the lazy builder keeps the
   * placeholder user-agnostic and correct for whoever it is replaced for.
   */
  protected static function attachDashboardBadgeWalk(array &$items): bool {
    $found = FALSE;
    foreach ($items as &$item) {
      $url = $item['url'] ?? NULL;
      if ($url instanceof Url && $url->isRouted() && $url->getRouteName() === 'ys_core.admin_dashboard') {
        $item['title'] = [
          '#type' => 'inline_template',
          '#template' => '{{ label }}{{ badge }}',
          '#context' => [
            'label' => $item['title'],
            'badge' => [
              '#lazy_builder' => [
                'ys_core.dashboard_toolbar_lazy_builders:renderBadge',
                [],
              ],
              '#create_placeholder' => TRUE,
            ],
          ],
        ];
        $found = TRUE;
      }
      if (!empty($item['below']) && is_array($item['below'])) {
        $found = static::attachDashboardBadgeWalk($item['below']) || $found;
      }
    }
    return $found;
  }

}
