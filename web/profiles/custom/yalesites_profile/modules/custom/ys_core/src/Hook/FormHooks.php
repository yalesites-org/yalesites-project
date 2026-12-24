<?php

namespace Drupal\ys_core\Hook;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\link\Plugin\Field\FieldWidget\LinkWidget;
use Drupal\node\NodeInterface;
use Drupal\smart_date\Plugin\Field\FieldWidget\SmartDateWidgetBase;
use Drupal\ys_core\FormErrorDescription;
use Drupal\ys_core\ItemCountErrorPlacement;
use Drupal\ys_core\Menu\MenuLinkDraftState;
use Drupal\ys_core\SiteMail;
use Drupal\ys_core\WebformContextualLinksSuppressor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Form, form element and field widget hooks, plus their form callbacks.
 */
class FormHooks {
  use StringTranslationTrait;

  /**
   * Constructs a FormHooks object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\ys_core\Menu\MenuLinkDraftState $menuLinkDraftState
   *   The pending menu link state.
   * @param object|null $delegatableRoles
   *   The role_delegation delegatable roles service, NULL where that module
   *   is not installed.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'current_user')] protected AccountProxyInterface $currentUser,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected RequestStack $requestStack,
    #[Autowire(service: 'ys_core.menu_link_draft_state')] protected MenuLinkDraftState $menuLinkDraftState,
    #[Autowire(service: 'delegatable_roles')] protected ?object $delegatableRoles = NULL,
  ) {}

  /**
   * Implements hook_element_info_alter().
   */
  #[Hook('element_info_alter')]
  public function elementInfoAlter(array &$info) {
    if (isset($info['linkit'])) {
      $info['linkit']['#process'][] = [static::class, 'linkitUriSelector'];
    }
    foreach (['datetime', 'datelist'] as $type) {
      if (isset($info[$type])) {
        $info[$type]['#pre_render'][] = [FormErrorDescription::class, 'preRenderDatetime'];
      }
    }
  }

  /**
   * Process callback: suffixes a linkit element's drupal selector with "-uri".
   *
   * Linkit's autocomplete JavaScript is written for the link field widget,
   * whose URI sub-element always gets a data-drupal-selector ending in "-uri";
   * it derives the sibling metadata inputs from that suffix and throws outright
   * when it is missing. A standalone "#type => linkit" element - which our
   * settings forms use - is named for its own config key instead, so selecting
   * a suggestion threw before the JavaScript ever wrote the chosen path into
   * the field. Suffixing the selector satisfies that check; the sibling inputs
   * it then looks for simply do not exist outside a link widget, which the
   * JavaScript handles without complaint.
   *
   * @param array $element
   *   The linkit element being processed.
   *
   * @return array
   *   The processed element.
   */
  public static function linkitUriSelector(array $element) {
    $selector = $element['#attributes']['data-drupal-selector'] ?? '';
    if ($selector && !str_ends_with($selector, '-uri')) {
      $element['#attributes']['data-drupal-selector'] = $selector . '-uri';
    }
    return $element;
  }

  /**
   * Implements hook_form_alter().
   *
   * This hook runs for every form on the site, so only two kinds of branch
   * belong here: those matching a form-ID *pattern*, and those keyed off the
   * form's structure rather than its ID. Anything targeting one specific form
   * ID lives in its own hook_form_FORM_ID_alter() below, which Drupal only
   * invokes for that form - except that a set of exact IDs sharing a one-line
   * body may stay as a membership test here, since a function each would be
   * more to read than it saves.
   */
  #[Hook('form_alter')]
  public function formAlter(&$form, FormStateInterface $form_state, $form_id) {
    FormErrorDescription::alterForm($form);
    ItemCountErrorPlacement::addValidateHandler($form);

    // Strip the Webform module's contextual "edit" links (Test, Results, Build,
    // Settings) from every Pre-Built Form submission form. Left in place, users
    // with "access contextual links" get an edit icon exposing submission data
    // on the rendered page (issue #929). The links are attached in the Webform
    // module's #after_build, so a #pre_render (a later phase) reliably removes
    // them before the contextual placeholder is built.
    if (str_starts_with($form_id, 'webform_submission')) {
      $form['#pre_render'][] = [WebformContextualLinksSuppressor::class, 'preRender'];
    }

    // Load custom library.
    if (str_ends_with($form_id, '_layout_builder_form')) {
      $form['#attached']['library'][] = 'ys_core/node_layout_form';
    }

    // Changes wording of sticky at top of lists.
    if (isset($form['sticky'])) {
      $form['sticky']['widget']['value']['#title'] = $this->t('Pin to the beginning of list');
    }

    // Hide the Relations fieldset (parent terms + weight) on all taxonomy term
    // forms. Add a vocabulary machine name to $allowRelations if a vocabulary
    // explicitly requires hierarchical parent term support.
    $allowRelations = [
      'affiliation',
      'audience',
      'custom_vocab',
      'event_audience',
      'event_groups',
      'event_place',
      'event_sources',
      'event_status',
      'event_topics',
      'event_type',
      'localist_event_type',
      'page_category',
    ];

    if (str_starts_with($form_id, 'taxonomy_term_') && str_ends_with($form_id, '_form')) {
      $vocab = substr($form_id, strlen('taxonomy_term_'), -strlen('_form'));
      if (!in_array($vocab, $allowRelations)) {
        $form['relations']['#access'] = FALSE;
      }
    }

    // A membership test rather than eight one-line hook_form_FORM_ID_alter()
    // implementations.
    $block_content_forms = [
      'block_content_tabs_form',
      'block_content_quick_links_form',
      'block_content_media_grid_form',
      'block_content_gallery_form',
      'block_content_tabs_edit_form',
      'block_content_quick_links_edit_form',
      'block_content_media_grid_edit_form',
      'block_content_gallery_edit_form',
    ];

    if (in_array($form_id, $block_content_forms)) {
      $form['#attached']['library'][] = 'ys_core/block_form';
    }

    // Layout Builder block dialogs render in the front-end theme, so the admin
    // theme's global library never loads there. Keep aria-expanded on
    // collapsible panels (for example Header links) in step with their open
    // state. The layout page form (node_<bundle>_layout_builder_form) holds the
    // Revision information panel, so it needs the library before any dialog
    // opens.
    $is_layout_page_form = str_starts_with($form_id, 'node_') && str_ends_with($form_id, '_layout_builder_form');
    if ($is_layout_page_form || in_array($form_id, ['layout_builder_add_block', 'layout_builder_update_block'], TRUE)) {
      $form['#attached']['library'][] = 'ys_admin_theme/details_aria_expanded';
    }

    static::disableEventFields($form, $form_state, $form_id);

    // Add JavaScript preview functionality to Facts and Figures icon fields.
    static::attachIconPreview($form, $form_state, $form_id);
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter().
   *
   * The base form ID layout_builder_configure_block belongs to both
   * layout_builder_add_block and layout_builder_update_block, the only two
   * subclasses of ConfigureBlockFormBase. Matching on it covers that pair in
   * one implementation, which is why the per-block-type and form-wide
   * alterations can share a single resolved block type here.
   */
  #[Hook('form_layout_builder_configure_block_alter')]
  public function formLayoutBuilderConfigureBlockAlter(&$form, FormStateInterface $form_state, $form_id) {
    $block_type = $this->getBlockType($form, $form_state);

    if ($block_type === 'webform') {
      // Submissions are sent From the site email, so a site email nobody can
      // receive at - or that the platform is not authorized to send from at
      // all - means this form silently delivers nothing. Warn where the editor
      // is placing the form, because nothing at submission time will tell them.
      // Tightening the Site email validation only guards the next save, so an
      // address stored before that still has to be surfaced here.
      // @see yalesites-org/YaleSites-Internal#1669
      $siteMail = (string) $this->configFactory->get('system.site')->get('mail');
      $warning = NULL;
      if ($siteMail === 'noreply@noreply.yale.edu') {
        $warning = $this->t('Form submissions will be sent to the default no-reply address and will not be received. <a href=":url">Update the site email in Site Settings</a> to receive submissions.', [':url' => Url::fromRoute('ys_core.admin_site_settings')->toString()]);
      }
      elseif (!SiteMail::isAuthorized($siteMail)) {
        $warning = $this->t('The site email %mail is not an address this platform is authorized to send from, so submissions to this form will never be delivered. <a href=":url">Update the site email in Site Settings</a> to an address at @domains.', [
          '%mail' => $siteMail,
          '@domains' => SiteMail::allowedDomainsLabel(),
          ':url' => Url::fromRoute('ys_core.admin_site_settings')->toString(),
        ]);
      }

      if ($warning !== NULL) {
        $form['settings']['block_form']['email_warning'] = [
          '#type' => 'container',
          '#attributes' => ['class' => ['messages', 'messages--warning']],
          '#weight' => -100,
          'message' => ['#markup' => $warning],
        ];
      }
    }

    // Only applies to inline block forms, where the entity subform lives at
    // settings.block_form. Reusable (Custom Block Library) placements expose
    // the subform at a different path, so these settings.block_form
    // assumptions (including the grandHeroValidate handler) must not
    // run for them; otherwise the validator reads empty values from the wrong
    // path and flags every required field as missing. See
    // yalesites-org/YaleSites-Internal#1381.
    if ($block_type === 'grand_hero' && isset($form['settings']['block_form'])) {

      // Get the block entity.
      $block = $form['settings']['block_form']['#block'];

      // Handle field_overlay_png.
      if ($block && $block->hasField('field_overlay_png')) {
        if (!isset($form['settings']['block_form']['field_overlay_png'])) {
          $form['settings']['block_form']['field_overlay_png'] = [
            '#type' => 'managed_file',
            '#title' => $this->t('Overlay Image'),
            '#default_value' => $block->get('field_overlay_png')->target_id,
            '#upload_location' => 'public://overlay-images/',
          ];
        }

        // Apply states to the field_overlay_png.
        $form['settings']['block_form']['field_overlay_png']['#states'] = [
          'visible' => [
            ':input[name="settings[block_form][field_display_mode]"]' => ['value' => 'image'],
          ],
          'required' => [
            ':input[name="settings[block_form][field_display_mode]"]' => ['value' => 'image'],
          ],
        ];
      }

      // Add JavaScript dependencies.
      $form['#attached']['library'][] = 'core/drupal';
      $form['#attached']['library'][] = 'core/drupal.states';
      $form['#attached']['library'][] = 'core/jquery';
      $form['#attached']['library'][] = 'core/once';

      // Add a wrapper div for AJAX updates.
      $form['settings']['block_form']['#prefix'] = '<div id="grand-hero-settings">';
      $form['settings']['block_form']['#suffix'] = '</div>';

      // Add validation handler.
      $form['#validate'][] = [static::class, 'grandHeroValidate'];

      // Add custom JavaScript to ensure states are properly initialized.
      $form['#attached']['library'][] = 'ys_core/grand_hero_form';
    }

    // Explain a rejected value where the editor is working. The configure-block
    // submit carries no #ajax, so a server-side validation failure leaves the
    // off-canvas dialog and re-renders this form as a standalone Layout Builder
    // page — and Gin's page--layout-builder.html.twig prints only pre_content
    // and content, never the highlighted region that holds the site's messages
    // block. The rejection therefore stayed queued and surfaced later on an
    // unrelated page, leaving the editor a red-outlined field with no text, and
    // screen reader users no error at all. This deliberately reuses the key
    // core's own Ajax error path assigns in AjaxFormHelperTrait::ajaxSubmit():
    // where that path does run it overwrites this element rather than adding a
    // second one, which would render the message twice and announce it twice.
    $form['status_messages'] = [
      '#type' => 'status_messages',
      '#weight' => -100,
    ];

    $limited_block_types = [
      'tabs',
      'quick_links',
      'media_grid',
      'gallery',
    ];
    if (in_array($block_type, $limited_block_types)) {
      $form['#attached']['library'][] = 'ys_core/block_form';
    }

    $emptyAdminLabel = $form['settings']['label']['#default_value'] ?? '';
    if (empty($emptyAdminLabel)) {
      // Add default admin label to layout builder blocks.
      $form_object = $form_state->getFormObject();
      $component = $form_object->getCurrentComponent();
      $plugin = $component->getPlugin();
      if (isset($plugin)) {
        // Get the default admin label from the block plugin label.
        $plugin_definition = $plugin->getPluginDefinition();
        $default_admin_label = $plugin_definition['admin_label'] ?? $plugin->getPluginId();
        // Add the plugin label as default value.
        $form['settings']['label']['#default_value'] = $default_admin_label;
      }
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_bulk_add_cas_users_alter')]
  public function formBulkAddCasUsersAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Ensure the CAS bulk add only allows roles that role_delegate will allow.
    $account = $this->currentUser;
    $delegatable_roles = $this->delegatableRoles;

    $delegatable_roles = $delegatable_roles->getAssignableRoles($account);
    $form['roles']['#options'] = $delegatable_roles;

    if (isset($form['cas_usernames'])) {
      $form['cas_usernames']['#title'] = $this->t('NetIDs');
      $form['cas_usernames']['#description'] = $this->t('Enter one NetID per line.');
    }

    // Hide the email field since CAS users get email from LDAP.
    if (isset($form['email_hostname'])) {
      $form['email_hostname']['#access'] = FALSE;
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_taxonomy_vocabulary_form_alter')]
  public function formTaxonomyVocabularyFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Increase length of taxonomy vocabulary description field.
    $form['description']['#maxlength'] = 256;
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_redirect_redirect_form_alter')]
  public function formRedirectRedirectFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Add help text to redirect form Path field.
    if (isset($form['redirect_source']['widget'][0]['path'])) {
      $form['redirect_source']['widget'][0]['path']['#description'] = $this->t('
          To add a redirect from an aliased path, the "from" page must be published. <br>
          To create a redirect from an unpublished page, use the node path, eg. /node/123.
        ');
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_taxonomy_overview_vocabularies_alter')]
  public function formTaxonomyOverviewVocabulariesAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Hide core taxonomy description.
    // @see ys_core_help()
    $form['#attached']['library'][] = 'ys_core/taxonomy_form';
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_taxonomy_overview_terms_alter')]
  public function formTaxonomyOverviewTermsAlter(&$form, FormStateInterface $form_state, $form_id) {
    // Add vocabulary description to the taxonomy overview form.
    $replacements['@description'] = $form_state->getBuildInfo()['args'][0]->getDescription();
    $form['help']['description'] = [
      '#type' => 'markup',
      '#markup' => "<p>" . $this->t('@description', $replacements) . "</p>",
    ];

    // On Drupal 11 the term list form is an entity form for the vocabulary, so
    // entity_redirect attaches its "Redirect after Entity Operations" settings
    // to it. Those settings belong on the vocabulary edit form only. Without
    // the fieldset, the builder would also overwrite the saved redirect
    // settings.
    unset($form['workflow']['entity_redirect']);
    if (empty($form['workflow'])) {
      unset($form['workflow']);
    }
    if (!empty($form['#entity_builders'])) {
      $form['#entity_builders'] = array_values(array_diff($form['#entity_builders'], ['entity_redirect_bundle_builder']));
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_user_login_form_alter')]
  public function formUserLoginFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    $form['#submit'][] = [static::class, 'userLoginFormSubmit'];
  }

  /**
   * Custom submit handler for the login form.
   */
  public static function userLoginFormSubmit($form, FormStateInterface $form_state) {
    $url = Url::fromRoute('<front>');
    $form_state->setRedirectUrl($url);
  }

  /**
   * Implements hook_form_FORM_ID_alter() for views_exposed_form.
   */
  #[Hook('form_views_exposed_form_alter')]
  public function formViewsExposedFormAlter(&$form, FormStateInterface $form_state) {
    /** @var \Drupal\views\ViewExecutable $view */
    $view = $form_state->get('view');

    $listing_views = [
      'views_basic_scaffold',
      'views_basic_scaffold_events',
      'views_basic_scaffold_resources',
      'content_resources',
    ];
    if (in_array($view->id(), $listing_views)) {
      // List of form elements to which Chosen should be applied.
      $chosen_filters = [
        'field_academic_years_target_id',
        'field_affiliation_target_id',
        'field_areas_of_study_target_id',
        'field_audience_target_id',
        'field_category_target_id',
        'field_category_target_id_1',
        'field_custom_vocab_target_id',
        'field_discipline_target_id',
        'field_geographic_areas_target_id',
        'field_localist_event_type_target_id',
        'post_year_filter',
        'resource_year_filter',
      ];
      // Loop through each specified field and apply Chosen settings if the
      // field exists.
      foreach ($chosen_filters as $filter_name) {
        if (isset($form[$filter_name])) {
          $form[$filter_name]['#chosen'] = TRUE;
        }
      }
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_user_register_form_alter')]
  public function formUserRegisterFormAlter(&$form, FormStateInterface $form_state, $form_id) {
    $form['ys_core_netid_alert_message'] = [
      '#type' => 'markup',
      '#markup' => $this->t('To add users with NetIDs go <a href=":url">here</a>.', [
        ':url' => Url::fromRoute('cas.bulk_add_cas_users')->toString(),
      ]),
      '#prefix' => '<div class="messages messages--warning">',
      '#suffix' => '</div>',
      '#weight' => -99,
    ];
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for menu_link_content_form.
   *
   * Hides fields that aren't relevant for YaleSites editors.
   */
  #[Hook('form_menu_link_content_form_alter')]
  public function formMenuLinkContentFormAlter(array &$form, FormStateInterface $form_state, $form_id) {
    foreach (['description', 'view_mode', 'revision_log_message', 'expanded'] as $key) {
      if (isset($form[$key])) {
        $form[$key]['#access'] = FALSE;
      }
    }
    // Claro (gin's base theme) creates 'menu_link_description' as a details
    // wrapper around 'description' in its own hook_form_alter, which runs after
    // all modules. Use #after_build so we can hide it after theme alters
    // finish.
    $form['#after_build'][] = [static::class, 'menuLinkContentFormAfterBuild'];
  }

  /**
   * After-build callback for menu_link_content_form.
   *
   * Hides the 'menu_link_description' details wrapper created by the Claro
   * theme.
   */
  public static function menuLinkContentFormAfterBuild(array $form, FormStateInterface $form_state) {
    if (isset($form['menu_link_description'])) {
      $form['menu_link_description']['#access'] = FALSE;
    }
    return $form;
  }

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for node_form.
   *
   * Adds "Hide from menu" to an existing menu link: it disables the link
   * instead of deleting it, so the page keeps its breadcrumb trail and nested
   * alias. Unchecking "Provide a menu link" still deletes the link, as in core.
   *
   * @see https://github.com/yalesites-org/YaleSites-Internal/issues/1406
   */
  #[Hook('form_node_form_alter')]
  public function formNodeFormAlter(array &$form, FormStateInterface $form_state) {
    if (!isset($form['menu']['enabled'])) {
      return;
    }
    $form['menu']['enabled']['#description'] = $this->t('Unchecking removes this page from the menu and takes it out of its section, which changes its breadcrumbs and web address.');
    // Shown below the box, not behind the admin theme's "?" toggle: editors
    // need to see these consequences before they save.
    // @see \Drupal\ys_admin_theme\Hook\PreprocessHooks::preprocessFormElement()
    $form['menu']['enabled']['#ys_description_inline'] = TRUE;
    $form['menu']['#attached']['library'][] = 'ys_core/menu_link_form';

    $link = $this->menuLinkDraftState->getActive($form['menu']['link']['entity_id']['#value'] ?? 0);
    $form_object = $form_state->getFormObject();
    $node = $form_object instanceof EntityFormInterface ? $form_object->getEntity() : NULL;
    if ($link && $node instanceof NodeInterface && !$node->isNew() && $this->nodeHasNoPendingDraft($node)) {
      // No node draft is pending, so a pending link revision is left over from
      // a draft that was dropped (reverted or bulk published). Show the live
      // link, and saving the form replaces the leftover.
      $link = $this->entityTypeManager->getStorage('menu_link_content')->load($link->id()) ?? $link;
    }
    if ($link) {
      // Inside core's link container, so it shares its visibility #states.
      $form['menu']['link']['hidden'] = [
        '#type' => 'checkbox',
        '#title' => $this->t('Hide from menu'),
        '#description' => $this->t("Hides this page from the navigation. It stays in its section, so its breadcrumbs and web address don't change."),
        '#default_value' => (int) !$link->isEnabled(),
        '#ys_description_inline' => TRUE,
        // Below the link fields, so it does not read as an undo of "Provide a
        // menu link" directly above it.
        '#weight' => 10,
      ];
    }

    foreach ($form['actions'] ?? [] as $action => $element) {
      if (!is_array($element)) {
        continue;
      }
      // Core before 11.4 registers a procedural function, 11.4+ a hook class
      // method string.
      foreach ($element['#submit'] ?? [] as $key => $callback) {
        if (in_array($callback, [
          'menu_ui_form_node_form_submit',
          'Drupal\\menu_ui\\Hook\\MenuUiHooks:formNodeFormSubmit',
        ], TRUE)) {
          $form['actions'][$action]['#submit'][$key] = [static::class, 'menuUiNodeFormSubmit'];
        }
      }
    }
  }

  /**
   * Submit handler replacing menu_ui_form_node_form_submit().
   *
   * Applies "Hide from menu" to an existing link, then lets core save it.
   * On a draft the link is saved as a pending revision, so the live link
   * changes only when the draft is published.
   *
   * Core (11.4+) loads the link itself with getActive(), so changes made here
   * to another copy of the link are lost. The wanted state is handed to
   * EntityHooks::menuLinkContentPresave() instead, which applies it to the copy
   * core saves.
   */
  public static function menuUiNodeFormSubmit(array $form, FormStateInterface $form_state) {
    $values = $form_state->getValue('menu');
    $id = NULL;
    if (!empty($values['enabled']) && !empty($values['entity_id'])) {
      $id = $values['entity_id'];
      \Drupal::service('ys_core.menu_link_draft_state')->setPendingEnabled($id, empty($values['hidden']));
    }
    try {
      // The procedural function is deprecated in 11.4 and removed in 12.
      // formNodeFormSubmit() exists only from 11.4; earlier 11.x has the class
      // without the method, so check the method, not just the class.
      if (method_exists('Drupal\\menu_ui\\Hook\\MenuUiHooks', 'formNodeFormSubmit')) {
        \Drupal::service('Drupal\\menu_ui\\Hook\\MenuUiHooks')->formNodeFormSubmit($form, $form_state);
      }
      else {
        menu_ui_form_node_form_submit($form, $form_state);
      }
      if ($id) {
        // Core 11.5+ saves an existing link only when a field or the revision
        // state changed, so a lone "Hide from menu" change never reaches the
        // presave hook. Save the link here when the state still differs.
        static::saveHiddenState($id, empty($values['hidden']), $form_state->getFormObject()->getEntity());
      }
    }
    finally {
      if ($id) {
        \Drupal::service('ys_core.menu_link_draft_state')->setPendingEnabled($id, NULL);
      }
    }
  }

  /**
   * Saves a menu link whose enabled state core's node save left unchanged.
   *
   * Mirrors core's revision handling: a draft node gets a pending link
   * revision, so the live link changes only when the draft is published.
   *
   * @param int|string $id
   *   The menu link content ID.
   * @param bool $enabled
   *   The wanted enabled state.
   * @param \Drupal\node\NodeInterface $node
   *   The node being saved.
   */
  protected static function saveHiddenState($id, bool $enabled, NodeInterface $node): void {
    $link = \Drupal::service('entity.repository')->getActive('menu_link_content', $id);
    if (!$link || $link->isEnabled() === $enabled) {
      return;
    }
    $link = $link->getUntranslated();
    $link->isDefaultRevision($node->isDefaultRevision());
    if (!$link->isDefaultRevision()) {
      $link->setNewRevision();
    }
    // The presave hook reads the wanted state while it is still registered.
    $link->save();
  }

  /**
   * Implements hook_form_FORM_ID_alter() for menu_edit_form.
   *
   * BigMenu adds a #theme => 'breadcrumb' element when editing children, but
   * the Gin admin theme renders breadcrumbs in its own toolbar region, so the
   * inline element is invisible. Replace it with a simple back link.
   */
  #[Hook('form_menu_edit_form_alter')]
  public function formMenuEditFormAlter(array &$form, FormStateInterface $form_state, $form_id) {
    $menu_link = $this->requestStack->getCurrentRequest()->query->get('menu_link');
    if (!$menu_link) {
      return;
    }

    $menu = $form_state->getFormObject()->getEntity();
    $form['breadcrumb'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to @label top level', ['@label' => $menu->label()]),
      '#url' => $menu->toUrl('edit-form'),
      '#attributes' => ['class' => ['button', 'button--small']],
      '#weight' => -100,
    ];
  }

  /**
   * Implements hook_field_widget_single_element_form_alter().
   *
   * Prevents invalid link values from ever being stored. When an editor types a
   * bare domain such as "google.com" (no scheme, no leading slash) the core
   * link widget rewrites it to "internal:google.com" — an invalid internal URI
   * because it lacks the leading slash. Building a Url object from that value
   * throws an InvalidArgumentException, which white-screens any consumer that
   * resolves the link (entity_usage, for example). We prepend a normalisation
   * handler that runs before the core handler and rewrites bare domains to an
   * explicit "https://" URL, matching the editor's intent.
   *
   * The same handler corrects two mistypings that Drupal accepts and stores but
   * cannot resolve, publishing a link that looks live and goes nowhere: a
   * protocol-relative "//example.com" (saved as "internal://example.com", which
   * renders with an empty href) and a single-slash "https:/example.com"
   * (rendered as a literal, broken href). It also corrects a scheme misspelt by
   * a single character, "htp://example.com", which core rejects outright.
   *
   * @see \Drupal\link\Plugin\Field\FieldWidget\LinkWidget::validateUriElement()
   * @see self::normalizeBareDomainUri()
   */
  #[Hook('field_widget_single_element_form_alter')]
  public function fieldWidgetSingleElementFormAlter(array &$element, FormStateInterface $form_state, array $context) {
    $widget = $context['widget'] ?? NULL;
    if (
      $widget instanceof LinkWidget &&
      isset($element['uri']['#element_validate']) &&
      is_array($element['uri']['#element_validate'])
    ) {
      array_unshift($element['uri']['#element_validate'], [static::class, 'normalizeLinkUri']);
    }

    // Drupal 11 enforces the datetime element's default year range (1902:2037)
    // on Smart Date inputs, rejecting Events dated after 2037. Widen it so far
    // future dates save as they do on Drupal 10.
    if (
      $widget instanceof SmartDateWidgetBase &&
      ($context['items']->getFieldDefinition()->getName() ?? '') === 'field_event_date'
    ) {
      // The inline widget nests the inputs under 'time_wrapper'; others do not.
      foreach (['value', 'end_value'] as $key) {
        if (isset($element[$key])) {
          $element[$key]['#date_year_range'] = '1902:2100';
        }
        if (isset($element['time_wrapper'][$key])) {
          $element['time_wrapper'][$key]['#date_year_range'] = '1902:2100';
        }
      }
    }
  }

  /**
   * Form element validation handler: normalises bare-domain link URIs.
   *
   * Runs before LinkWidget::validateUriElement() so the core handler receives a
   * scheme-qualified URL and no longer treats the value as an invalid internal
   * path.
   */
  public static function normalizeLinkUri(array &$element, FormStateInterface $form_state, array &$complete_form) {
    $value = $element['#value'] ?? '';
    if (!is_string($value)) {
      return;
    }

    $normalized = static::normalizeBareDomainUri($value);
    if ($normalized !== $value) {
      $element['#value'] = $normalized;
      $form_state->setValueForElement($element, $normalized);
    }
  }

  /**
   * Implements hook_field_widget_complete_form_alter().
   *
   * Attaches the Office Hours editor affordances (the Closed column and the
   * per-row operations menu) to the contrib office_hours widget.
   *
   * The assets live in this module rather than in ys_admin_theme. A theme's
   * `libraries:` entries are added by system_page_attachments(), which only
   * runs for a full HTML page render, and `libraries-extend` only applies while
   * that theme is the active one. Layout Builder renders in the front-end theme
   * and loads the block form over AJAX, so neither mechanism reaches the
   * "Configure block" modal. Attaching here travels with the widget's own
   * render array, so it works on the modal, the sidebar and the standalone
   * block form alike.
   *
   * Owning the library here also keeps the reference resolvable: a module
   * cannot declare a dependency on a theme, and core drops an undefined library
   * without an error or a log entry, so a rename on the far side would silently
   * remove the affordance.
   *
   * Also adds the marker the item count error is shown on for Tabs, Quick
   * Links, Link Grid, Gallery and Media Grid (see ItemCountErrorPlacement).
   */
  #[Hook('field_widget_complete_form_alter')]
  public function fieldWidgetCompleteFormAlter(array &$field_widget_complete_form, FormStateInterface $form_state, array $context) {
    ItemCountErrorPlacement::addMarker($field_widget_complete_form, $context);

    $field_type = $context['items']->getFieldDefinition()->getType();

    // Drupal 11.4 core adds a text "Remove" button to every row of an
    // unlimited-value widget, in a column of its own. Smart Date rows already
    // carry the multiple_fields_remove_button "X", so each Event date row
    // showed two remove controls and the extra column pushed the form past
    // 320px. Drop core's button and keep the "X", as on Drupal 10.
    if ($field_type === 'smartdate' && isset($field_widget_complete_form['widget'])) {
      foreach (Element::children($field_widget_complete_form['widget']) as $delta) {
        if (isset($field_widget_complete_form['widget'][$delta]['remove_button'])) {
          unset($field_widget_complete_form['widget'][$delta]['_actions']);
        }
      }
      return;
    }

    if ($field_type !== 'office_hours') {
      return;
    }

    $field_widget_complete_form['#attached']['library'][] = 'ys_core/office_hours_widget';
    static::officeHoursExceptionsEmptyText($field_widget_complete_form);
  }

  /**
   * Validation handler for Grand Hero block form.
   */
  public static function grandHeroValidate($form, FormStateInterface $form_state) {
    // Validate required fields that are configured in field definitions.
    // Using setErrorByName() to ensure errors are properly associated
    // with field names regardless of form structure.
    // Heading field validation.
    $heading_value = $form_state->getValue(['settings', 'block_form', 'field_heading', 0, 'value']);
    if (empty(trim($heading_value))) {
      $form_state->setErrorByName('settings][block_form][field_heading', new TranslatableMarkup('Heading field is required.'));
    }

    // Media field validation.
    $media_value = $form_state->getValue(['settings', 'block_form', 'field_media']);

    // Check if media has a value in any of the possible formats.
    $has_media = FALSE;
    if (!empty($media_value)) {
      // Media library widget can return selection array.
      if (isset($media_value['selection'])) {
        $has_media = !empty($media_value['selection']);
      }
      // Or standard target_id format.
      elseif (is_array($media_value) && isset($media_value[0]['target_id'])) {
        $has_media = !empty($media_value[0]['target_id']);
      }
      // Or just target_id directly.
      elseif (is_numeric($media_value)) {
        $has_media = TRUE;
      }
    }

    if (!$has_media) {
      $form_state->setErrorByName('settings][block_form][field_media', new TranslatableMarkup('Media field is required.'));
    }

    // Style fields validation.
    $style_color = $form_state->getValue(['settings', 'block_form', 'field_style_color']);
    if (empty($style_color) || (is_array($style_color) && empty($style_color[0]['value']))) {
      $form_state->setErrorByName('settings][block_form][field_style_color', new TranslatableMarkup('Style Color field is required.'));
    }

    $style_position = $form_state->getValue(['settings', 'block_form', 'field_style_position']);
    if (empty($style_position) || (is_array($style_position) && empty($style_position[0]['value']))) {
      $form_state->setErrorByName('settings][block_form][field_style_position', new TranslatableMarkup('Style Position field is required.'));
    }

    $style_variation = $form_state->getValue(['settings', 'block_form', 'field_style_variation']);
    if (empty($style_variation) || (is_array($style_variation) && empty($style_variation[0]['value']))) {
      $form_state->setErrorByName('settings][block_form][field_style_variation', new TranslatableMarkup('Media Size field is required.'));
    }

    $heading_level = $form_state->getValue(['settings', 'block_form', 'field_heading_level']);
    if (empty($heading_level) || (is_array($heading_level) && empty($heading_level[0]['value']))) {
      $form_state->setErrorByName('settings][block_form][field_heading_level', new TranslatableMarkup('Heading Level field is required.'));
    }
  }

  /**
   * Corrects a web address typed in a shape Drupal cannot resolve.
   *
   * Four shapes are rewritten to a valid absolute URL:
   * - a bare host, "google.com" or "www.example.org/path?x=1";
   * - a protocol-relative URL, "//example.com";
   * - an http(s) URL missing its authority delimiter, "https:/example.com";
   * - a misspelt http(s) scheme, "htp://example.com".
   *
   * Values that are empty, internal paths ("/", "#", "?"), route tokens
   * ("<front>", "<nolink>"), or already scheme-qualified ("https://",
   * "mailto:", "internal:", "entity:", …) are returned unchanged.
   */
  public static function normalizeBareDomainUri(string $uri): string {
    // Stray spaces around a link are never part of it. Core's link validator
    // refuses a spaced "https://…" with a generic message, and the Linkit
    // trim only runs after validation, so every return below is trimmed.
    $trimmed = trim($uri);
    $uri = $trimmed;
    if ($trimmed === '') {
      return $uri;
    }

    // A protocol-relative URL is rewritten by the core link widget to
    // "internal://example.com", which passes validation and saves, then renders
    // as an anchor with an empty href — a dead link styled exactly like a
    // working one. Supply the scheme the editor left off.
    if (preg_match('~^//[^/]~', $trimmed)) {
      return 'https:' . $trimmed;
    }

    // "https:/example.com" (and "https:example.com") already declare a scheme,
    // so they are stored verbatim and rendered as a literal, broken href.
    // Restore the authority delimiter that http and https always require. Other
    // schemes are left alone: "mailto:" and "tel:" take no authority, and
    // "internal:/" and "entity:" are correct with a single slash or none. The
    // scheme is lowercased because core compares it against its
    // allowed-protocol list with a case-sensitive in_array(), so "HTTPS://…" is
    // rejected as invalid.
    if (preg_match('~^(https?):/?([^/].*)$~i', $trimmed, $matches)) {
      return strtolower($matches[1]) . '://' . $matches[2];
    }

    // Internal paths, fragments, query strings, and route tokens are valid
    // as-is.
    if (in_array($trimmed[0], ['/', '#', '?', '<'], TRUE)) {
      return $uri;
    }

    // A mistyped scheme such as "htp://example.com" is a scheme core does not
    // allow, so the value is rejected wholesale with "The path '…' is invalid."
    // — which names the whole address rather than the one wrong character, and
    // leaves the editor to find it. Correct it to the scheme it is a single
    // keystroke away from.
    if (preg_match('~^([a-z][a-z0-9+.\-]*):/{0,2}([^/].*)$~i', $trimmed, $matches)) {
      $corrected = static::correctMistypedHttpScheme($matches[1]);
      if ($corrected !== NULL) {
        return $corrected . '://' . $matches[2];
      }
    }

    // Anything that already declares a scheme is left untouched.
    if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $trimmed)) {
      return $uri;
    }

    // A bare host (one or more dot-separated labels, optional port and path)
    // is what the editor meant as an external link; supply the missing scheme.
    if (preg_match('~^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?)+(?::\d+)?(?:[/?#].*)?$~i', $trimmed)) {
      return 'https://' . $trimmed;
    }

    return $uri;
  }

  /**
   * Resolves a misspelt web scheme to the one the editor meant.
   *
   * Only a scheme within a single edit of "http" or "https" is treated as a
   * typo. That bound is the safety property, not a heuristic: every protocol
   * Drupal allows here — ftp, news, nntp, tel, telnet, mailto, irc, ssh, sftp,
   * webcal, rtsp — is at least two edits from both, as are "javascript" and
   * "data", so no scheme an editor deliberately typed can be rewritten and no
   * executable scheme can be manufactured. LinkUriNormalizationTest pins this.
   *
   * @param string $scheme
   *   The scheme as typed, without the colon.
   *
   * @return string|null
   *   "http" or "https" when the scheme is a misspelling of one of them, or
   *   NULL when it must be left exactly as typed.
   */
  protected static function correctMistypedHttpScheme(string $scheme): ?string {
    $scheme = strtolower($scheme);
    // Both are already correct, and each is one edit from the other, so they
    // have to be excluded before the distance test rather than by it.
    if ($scheme === 'http' || $scheme === 'https') {
      return NULL;
    }

    $to_http = levenshtein($scheme, 'http');
    $to_https = levenshtein($scheme, 'https');
    if (min($to_http, $to_https) > 1) {
      return NULL;
    }

    // Ties resolve to https so a secure address is never downgraded.
    return $to_http < $to_https ? 'http' : 'https';
  }

  /**
   * Retrieves the block type from a form.
   *
   * @param array $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return string
   *   The block type name.
   */
  public function getBlockType(&$form, &$form_state) {
    $block_type_name = "";
    $inline_block_type_name = $form_state->getBuildInfo()['args'][3];

    // If adding a new element, arg 3 should be of the form:
    // inline_block:BLOCK_TYPE_NAME.
    if (strpos($inline_block_type_name, ':') !== FALSE) {
      $block_type_name = explode(':', $inline_block_type_name)[1];

      // While global block adds have this kind of inline block type name,
      // it's by UUID.
      if (strlen($block_type_name) == 36) {
        $block_content_manager = $this->entityTypeManager
          ->getStorage('block_content');
        $block_content = $block_content_manager->loadByProperties(['uuid' => $block_type_name]);
        $block_type_name = reset($block_content)->bundle();
      }
    }
    // Otherwise, attempt to get it the original way if it exists.
    elseif (isset($form['settings']['block_form']['#block'])) {
      $block_type_name = $form['settings']['block_form']['#block']->bundle();
    }
    // If we're using reusable blocks, this is how we can get the block type.
    elseif (isset($form['block_form']['#block'])) {
      $block_type_name = $form['block_form']['#block']->bundle();
    }
    // If we can't find it, make it something that will fail any future checks.
    else {
      $block_type_name = "unknown";
    }

    return $block_type_name;
  }

  /**
   * Disables event fields that an integration import overwrites.
   *
   * Yale Location and Room are always locked: only Localist sets them. Stream
   * URL and embed code are locked on Localist events only; editors fill them in
   * on other events (YaleSites-Internal#750).
   */
  public static function disableEventFields(array &$form, FormStateInterface $form_state, $form_id) {
    $formsToCheck = [
      'node_event_form',
      'node_event_edit_form',
      'node_event_quick_node_clone_form',
    ];
    if (!in_array($form_id, $formsToCheck)) {
      return;
    }

    $fieldsToDisable = [
      'field_localist_id',
      'field_event_status',
      'field_localist_event_url',
      'field_localist_event_image_url',
      'field_localist_event_image_alt',
      'field_localist_ics_url',
      'field_localist_register_enabled',
      'field_event_source',
      'field_event_id',
    ];
    foreach ($fieldsToDisable as $field) {
      $form[$field]['#disabled'] = TRUE;
    }

    // These editors used to fill in, so they also get a note saying why they
    // are locked. Each value is the input element's path inside the widget: the
    // note goes on the input so core links it with aria-describedby.
    $localistOwned = [
      'field_event_place' => [],
      'field_event_room' => [0, 'value'],
    ];
    if (!$form_state->getFormObject()->getEntity()->get('field_localist_id')->isEmpty()) {
      $localistOwned['field_stream_url'] = [0, 'uri'];
      $localistOwned['field_stream_embed_code'] = [0, 'value'];
    }
    foreach ($localistOwned as $field => $input) {
      if (!isset($form[$field]['widget'])) {
        continue;
      }
      $form[$field]['#disabled'] = TRUE;
      NestedArray::setValue($form[$field]['widget'], [...$input, '#description'], new TranslatableMarkup('Set by Localist. Changes made here are overwritten on the next import.'));
    }
  }

  /**
   * Tells whether a node's newest revision is its live one (no draft pending).
   *
   * Compares revision ids in storage, not the form entity's flags, which core
   * changes while it builds the edit form.
   */
  protected function nodeHasNoPendingDraft(NodeInterface $node): bool {
    $storage = $this->entityTypeManager->getStorage('node');
    $live = $storage->load($node->id());
    return $live && $storage->getLatestRevisionId($node->id()) == $live->getRevisionId();
  }

  /**
   * Helper function to attach the live icon preview to icon-picker forms.
   *
   * Adds the JavaScript preview to any icon field rendered on a paragraph or
   * Layout Builder block form (Facts and Figures, In-Line Message, ...). The
   * field options are handled by the allowed_values_function in field
   * configuration.
   *
   * @param array $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  protected static function attachIconPreview(&$form, FormStateInterface $form_state, $form_id) {
    // Only process paragraph forms and layout builder forms that might contain
    // paragraphs.
    $relevant_forms = [
      'paragraph_facts_item_form',
      'paragraph_facts_item_edit_form',
      'layout_builder_add_block',
      'layout_builder_update_block',
    ];

    $is_relevant_form = FALSE;
    foreach ($relevant_forms as $pattern) {
      if (strpos($form_id, $pattern) === 0) {
        $is_relevant_form = TRUE;
        break;
      }
    }

    // Also check for block content forms that contain facts paragraphs.
    if (strpos($form_id, 'block_content_facts') !== FALSE) {
      $is_relevant_form = TRUE;
    }

    if (!$is_relevant_form) {
      return;
    }

    // Always attach the library for forms that might contain icon fields.
    $form['#attached']['library'][] = 'ys_core/facts_icon_preview';

    // Add CSS class to icon fields if they exist and are visible.
    if (isset($form['field_icon'])) {
      if (isset($form['field_icon']['widget'][0]['value'])) {
        $form['field_icon']['widget'][0]['value']['#attributes']['class'][] = 'facts-icon-selector';
      }
    }
  }

  /**
   * Replaces contrib's empty exceptions text with plain wording.
   *
   * Contrib says "No exception day maintained, yet." under "0 exceptions".
   *
   * @param array $element
   *   The office_hours widget form, searched recursively for the exceptions
   *   table.
   */
  protected static function officeHoursExceptionsEmptyText(array &$element): void {
    if (($element['#field_type'] ?? NULL) === 'office_hours_exceptions') {
      $element['#empty'] = new TranslatableMarkup('No exceptions added yet.');
      return;
    }
    foreach (Element::children($element) as $key) {
      static::officeHoursExceptionsEmptyText($element[$key]);
    }
  }

}
