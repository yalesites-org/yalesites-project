<?php

namespace Drupal\ys_layouts\Hook;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseDialogCommand;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Element;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\ys_layouts\Theme\ExposedFormSuggestions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Form alters and their callbacks for the Layout Builder forms.
 */
class FormHooks {
  use StringTranslationTrait;

  /**
   * Constructs a FormHooks object.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param object|null $ginLbContextValidator
   *   Gin_lb's context validator, NULL where gin_lb is not installed.
   */
  public function __construct(
    #[Autowire(service: 'request_stack')] protected RequestStack $requestStack,
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'gin_lb.context_validator')] protected ?object $ginLbContextValidator = NULL,
  ) {}

  /**
   * Implements hook_form_alter().
   */
  #[Hook('form_alter')]
  public function formAlter(&$form, $form_state, $form_id) {

    // Updates the title and help text of reusable blocks.
    if ($form_id == 'layout_builder_update_block' || $form_id == 'layout_builder_add_block') {
      $this->restoreBlockFormAjax($form, $form_state, $form_id);

      if (isset($form['reusable'])) {
        $form['reusable']['#title'] = $this->t('Reusable Block');
        $form['reusable']['#description'] = $this->t("Create reusable content with Reusable Blocks. Changes made to a Reusable Block's content are reflected anywhere the Block is used.");

        // "Make block reusable" + its dependent "Reusable Block title" field
        // (#1481) get the same toggle/disclosure row treatment as "Show
        // Category" and the other exposed filters on the listing-block form
        // (ys_views_basic's buildExposedFilterAccordion()) — the same
        // "checkbox turns on, dependent field appears" shape, generalized to
        // every block type via a shared component (assets/css/reusable-
        // toggle.css) rather than copied. The row is a real container
        // (wrapReusableToggle()) holding both fields, so its
        // markup is well formed whatever else on the form is weighted or
        // reordered. ys_views_basic_form_alter() runs after this hook and
        // groups that container, not the two fields, into the listing-block
        // General tab.
        $form['info']['#title'] = $this->t('Reusable Block title');
        $form['info']['#description'] = $this->t('Add a short, descriptive title to easily find and reuse the Reusable Block. Defaults to Administrative label if no title is provided.');
        // Disabled (not hidden) while unchecked, matching the same pattern as
        // category_filter_label/pin_label: the row's CSS collapses the body
        // via :has() off the checkbox, so 'disabled' is what stops a collapsed
        // row from still submitting a value.
        $form['info']['#states'] = [
          'disabled' => [':input[name="reusable"]' => ['checked' => FALSE]],
        ];

        $this->wrapReusableToggle($form);

        $form['#attached']['library'][] = 'ys_layouts/reusable_toggle';
      }

      // Name the block in the heading; both surfaces otherwise open as the
      // route title "Configure block". DialogRenderer::getTitleAsStringable()
      // prefers the render array's #title over the route's, which is what makes
      // one assignment reach the modal, the off-canvas sidebar and the dialog's
      // accessible name alike.
      //
      // The add form is the modal where a block is created and the update form
      // is the sidebar where an existing one is configured:
      // layout_builder_browser runs with use_modal and rewrites
      // layout_builder.add_block to a modal, leaving
      // layout_builder.update_block on the off_canvas renderer.
      //
      // BlockPluginTrait::buildConfigurationForm() has already resolved the
      // block's human-readable name into the admin_label item, so reading it
      // here covers inline, reusable and plugin blocks alike without touching
      // the plugin.
      //
      // Cast first: BlockPluginTrait copies the plugin definition's
      // admin_label in verbatim, so this is usually a TranslatableMarkup and
      // an object is never identical to '' - the guard below would pass a name
      // that renders empty straight into the heading.
      $block_name = (string) ($form['settings']['admin_label']['#plain_text'] ?? '');
      if ($block_name !== '') {
        // Placing a block that already exists in the library (a block_content
        // plugin) creates nothing, so that modal says Place, not Create.
        $component = $form_id == 'layout_builder_add_block' ? $form_state->get('layout_builder__component') : NULL;
        $places_existing = $component && str_starts_with((string) $component->getPluginId(), 'block_content:');
        if ($form_id != 'layout_builder_add_block') {
          $form['#title'] = $this->t('Configure @block', ['@block' => $block_name]);
        }
        else {
          $form['#title'] = $places_existing
            ? $this->t('Place @block', ['@block' => $block_name])
            : $this->t('Create @block', ['@block' => $block_name]);
        }

        // That item now only restates the heading, so it can go, freeing the
        // slot the guidance moves into below. Nothing reads its value -
        // BlockPluginTrait::validateConfigurationForm() unsets it precisely so
        // it does not persist.
        //
        // Deliberately inside this branch, not beside it: the item is redundant
        // only *because* the heading took over naming the block. If no name
        // could be resolved the heading stays generic, and removing this too
        // would leave the editor with the block's name nowhere on the form.
        unset($form['settings']['admin_label']);
      }

      // Centre that heading against the dialog's close icon; see
      // css/block-dialog.css for what gin_lb leaves misaligned and why.
      //
      // The class is what keeps that stylesheet off every other dialog. An Ajax
      // dialog's #attached CSS is injected into the parent document and stays
      // there for the rest of the page session, so once this form has opened
      // once, an unscoped `.ui-dialog` rule would also restyle the section
      // configure tray, the remove-block confirm and the media library modal.
      // The titlebar is a sibling of the content this class lands in, so the
      // stylesheet reaches it with :has() on the dialog.
      $form['#attributes']['class'][] = 'ys-block-dialog';
      $form['#attached']['library'][] = 'ys_layouts/block_dialog';

      $form['#after_build'][] = [static::class, 'liftBlockInstructions'];
    }
  }

  /**
   * Puts the Ajax submit back on the Layout Builder block add/configure forms.
   *
   * The layout_builder_browser_form_alter() hook strips #ajax from the submit
   * button of both forms, to avoid a cached Ajax binding firing on a later
   * non-Ajax request. The cost is that every validation error then comes back
   * as a full page load of the add-block route: the editor lands on a bare form
   * outside Layout Builder, for instance when a copied reusable Tiles block
   * links to a page that was deleted (YaleSites-Internal#2209).
   *
   * ConfigureBlockFormBase only sets the binding when the request itself is an
   * Ajax or dialog request, so restoring it under the same condition cannot
   * leave a stale binding on a plain page load. Core's ::ajaxSubmit(), through
   * blockFormAjaxSubmit(), then re-renders the form with its errors inside the
   * dialog.
   *
   * Relies on running after layout_builder_browser_form_alter(), which holds as
   * long as this module does not sort ahead of it.
   *
   * @param array $form
   *   The configure-block form, passed by reference.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   Either layout_builder_add_block or layout_builder_update_block.
   */
  protected function restoreBlockFormAjax(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!isset($form['actions']['submit']) || !empty($form['actions']['submit']['#ajax'])) {
      return;
    }
    $wrapper_format = (string) $this->requestStack->getCurrentRequest()->query->get('_wrapper_format', '');
    foreach (['drupal_ajax', 'drupal_modal', 'drupal_dialog'] as $ajax_format) {
      if (str_contains($wrapper_format, $ajax_format)) {
        $ajax = $this->blockFormAjaxSettings($form_state, $form_id);
        if ($ajax !== NULL) {
          $form['actions']['submit']['#ajax'] = $ajax;
        }
        return;
      }
    }
  }

  /**
   * Builds the #ajax settings for a block form's submit on its own route.
   *
   * Core aims an #ajax binding with no URL at the current route. That is right
   * when the form is served by its own route, but the Views wizard builds the
   * add form inside its own Ajax request
   * (ViewsWizardForm::openConfigureForm()). There Add block posted back to the
   * wizard route, which built the wizard form instead, returned a full HTML
   * page, and the dialog threw a parsererror (YaleSites-Internal#2390).
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   Either layout_builder_add_block or layout_builder_update_block.
   *
   * @return array|null
   *   The #ajax settings, or NULL when the form was built elsewhere and its own
   *   route cannot be resolved, in which case the submit must stay a plain POST
   *   to #action.
   */
  protected function blockFormAjaxSettings(FormStateInterface $form_state, string $form_id): ?array {
    $ajax = ['callback' => [static::class, 'blockFormAjaxSubmit']];
    [$route, $last_parameter] = $form_id === 'layout_builder_add_block'
      ? ['layout_builder.add_block', 'plugin_id']
      : ['layout_builder.update_block', 'uuid'];
    if ($this->routeMatch->getRouteName() === $route) {
      return $ajax;
    }
    // The add and update forms both take (section storage, delta, region,
    // plugin ID or UUID), and FormBuilder::getForm() records them in order.
    [$section_storage, $delta, $region, $last] = ($form_state->getBuildInfo()['args'] ?? []) + [NULL, NULL, NULL, NULL];
    if (!$section_storage instanceof SectionStorageInterface || $last === NULL) {
      return NULL;
    }
    $ajax['url'] = Url::fromRoute($route, [
      'section_storage_type' => $section_storage->getStorageType(),
      'section_storage' => $section_storage->getStorageId(),
      'delta' => $delta,
      'region' => $region,
      $last_parameter => $last,
    ]);
    // Core adds this itself only when it picks the URL. Without it FormBuilder
    // does not treat the POST as an Ajax form submit.
    $ajax['options']['query'][FormBuilderInterface::AJAX_FORM_REQUEST] = TRUE;
    return $ajax;
  }

  /**
   * Ajax submit for the Layout Builder block add/configure forms.
   *
   * Core's ::ajaxSubmit() re-renders the form with its errors, or on success
   * rebuilds the layout and closes the off-canvas tray. The add form opens in
   * layout_builder_browser's centered #layout-builder-modal dialog instead,
   * which core does not close, so a successful add left it open and a second
   * click placed a duplicate block. Close that dialog too on success; closing a
   * dialog that is not open is a no-op, so the configure tray is unaffected.
   *
   * @param array $form
   *   The configure-block form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   Core's response, plus the dialog close on success.
   */
  public static function blockFormAjaxSubmit(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = $form_state->getFormObject()->ajaxSubmit($form, $form_state);
    if (!$form_state->hasAnyErrors()) {
      $response->addCommand(new CloseDialogCommand('#layout-builder-modal'));
    }
    return $response;
  }

  /**
   * Wraps the reusable checkbox and its title field in a toggle row container.
   *
   * The row (reusable-toggle.css) needs one wrapper around both fields and an
   * inner body around the title field. Real containers replace an open tag in
   * one element's #prefix closed in another's #suffix, which only held while
   * the two rendered adjacently.
   *
   * ConfigureBlockFormBase sets #tree on the form root, so a plain container
   * would nest its children's #parents (reusable_toggle[reusable]) and core's
   * submitForm(), which reads the top-level "reusable" and "info" values, would
   * silently get NULL. Each field therefore gets an explicit #parents of just
   * its own key, and the containers are #tree FALSE as well: submitted values,
   * input names and the "reusable" #states selector are exactly as before. The
   * container takes the place of 'reusable' in the form's array order, which
   * with no #weight is the render order.
   *
   * @param array $form
   *   The configure-block form, passed by reference. Must contain 'reusable'.
   */
  protected function wrapReusableToggle(array &$form): void {
    $row = [
      '#type' => 'container',
      '#tree' => FALSE,
      '#attributes' => [
        'class' => ['ys-toggle-row', 'ys-toggle-row--has-settings'],
      ],
      // An empty row would still render its bordered wrapper.
      '#access' => $form['reusable']['#access'] ?? TRUE,
      'reusable' => ['#parents' => ['reusable']] + $form['reusable'],
    ];
    if (isset($form['info'])) {
      $row['body'] = [
        '#type' => 'container',
        '#tree' => FALSE,
        '#attributes' => ['class' => ['ys-toggle-row__body']],
        'info' => ['#parents' => ['info']] + $form['info'],
      ];
    }
    // A group or weight already put on the fields (another module's alter
    // running first) belongs to the row now: a #group left on a field would
    // pull it back out of the row at render time.
    foreach (['#group', '#weight'] as $property) {
      if (isset($row['reusable'][$property])) {
        $row[$property] = $row['reusable'][$property];
      }
      unset($row['reusable'][$property], $row['body']['info'][$property]);
    }

    $wrapped = [];
    foreach ($form as $key => $value) {
      if ($key === 'reusable') {
        $wrapped['reusable_toggle'] = $row;
      }
      elseif ($key !== 'info' || !isset($row['body'])) {
        $wrapped[$key] = $value;
      }
    }
    $form = $wrapped;
  }

  /**
   * Form #after_build callback: lifts block guidance above its fields.
   *
   * A block type's guidance is field_instructions, a markup field on the
   * block_content bundle, so it renders inside the embedded entity form and
   * lands after the Administrative label it is meant to introduce. Moving it up
   * puts it in the slot the redundant "Block description" item vacated, so
   * guidance comes before the fields it describes.
   *
   * This cannot be done in hook_form_alter(): InlineBlock::blockForm() declares
   * block_form as a bare container with a #process callback, so the entity form
   * display - and with it field_instructions - is only built during processing,
   * after the alter has run.
   *
   * Moving the element is safe because MarkupWidget::formElement() emits
   * nothing submittable: the copy lives in field settings, not storage, so
   * there are no values whose #parents have to be preserved.
   *
   * That safety is specific to this field, so do not copy the pattern to a
   * field with a real widget without more thought. The moved element keeps the
   * #array_parents it was built with, and WidgetBase::afterBuild() has already
   * recorded that now-stale path in the field state; WidgetBase::flagErrors()
   * resolves violations through it, so a validating widget would silently fail
   * to attach its errors. A markup field never validates, so this cannot fire
   * here.
   *
   * @param array $form
   *   The complete form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array
   *   The form, with the guidance lifted.
   */
  public static function liftBlockInstructions(array $form, FormStateInterface $form_state) {
    if (!isset($form['settings'])) {
      return $form;
    }

    // Inline blocks build the entity subform under settings.
    if (isset($form['settings']['block_form']['field_instructions'])) {
      $form['settings']['field_instructions'] = $form['settings']['block_form']['field_instructions'];
      unset($form['settings']['block_form']['field_instructions']);
    }
    // Reusable block_content placements build it at the top level.
    elseif (isset($form['block_form']['field_instructions'])) {
      $form['settings']['field_instructions'] = $form['block_form']['field_instructions'];
      unset($form['block_form']['field_instructions']);
    }
    // Nothing to lift. Note this is also how the lift degrades if a block
    // type's form display ever puts field_instructions inside a field group:
    // field_group relocates grouped children from a #process callback, which
    // runs before this one, so the field would no longer be where either branch
    // looks for it and the guidance would quietly stay put.
    else {
      return $form;
    }

    // Outrank the Administrative label and everything else the block plugin put
    // in settings. Any negative weight would do: FormBuilder::doBuildForm()
    // assigns unweighted children a small positive #weight ($count / 1000).
    // This orders within settings only, and so does not compete with the
    // status_messages element ys_core adds at the form root.
    $form['settings']['field_instructions']['#weight'] = -50;
    // FormBuilder::doBuildForm() asserts #sorted on every element it processes,
    // and Element::children() refuses to re-sort a subtree already flagged - so
    // without this the new weight is silently ignored.
    unset($form['settings']['#sorted']);

    // Now point the Administrative label at the guidance. Moving the copy up
    // the page only helps someone reading the form linearly: focus lands on
    // that input, and a control announces a description only if it references
    // one, so a screen reader user tabbing straight to the field never heard
    // the guidance at all.
    //
    // Reuse the id FormBuilder::doBuildForm() already gave the field wrapper
    // rather than minting a second one - it is unique by construction, and
    // template_preprocess_container() renders it onto the div. Copying it into
    // #attributes is belt-and-braces rather than a requirement: the preprocess
    // renders #id for any element with #array_parents, which a moved element
    // keeps. It states the contract where the reference is made, so a later
    // change of #type or theme suggestion cannot quietly leave the id
    // unrendered and the reference dangling.
    //
    // Appending is safe because doBuildForm() sets the field's own
    // aria-describedby while processing the element, and #after_build runs once
    // the whole form is built - so nothing overwrites this afterwards.
    // aria-describedby takes a space-separated list, and the guidance is listed
    // first because that is the order the two read in on screen.
    //
    // Only reference guidance that will actually be in the DOM. On a reusable
    // placement core gates the whole block_form on 'create and edit custom
    // blocks', and FormBuilder::doBuildForm() stamps that #access onto every
    // child - so for an editor without the permission the guidance is lifted
    // but never rendered, and referencing it would leave the field pointing at
    // a missing id, which is worse than describing only itself.
    $instructions_id = $form['settings']['field_instructions']['#id'] ?? NULL;
    if ($instructions_id && isset($form['settings']['label']) && Element::isVisibleElement($form['settings']['field_instructions'])) {
      $form['settings']['field_instructions']['#attributes']['id'] = $instructions_id;

      // Core always writes this as a string, but Attribute accepts an array
      // too, so normalise rather than assume and fatal on another module's
      // alter.
      $described_by = $form['settings']['label']['#attributes']['aria-describedby'] ?? '';
      $existing = is_array($described_by) ? $described_by : explode(' ', $described_by);
      $ids = array_merge([$instructions_id], array_filter($existing));
      $form['settings']['label']['#attributes']['aria-describedby'] = implode(' ', array_unique($ids));
    }

    return $form;
  }

  /**
   * Implements hook_form_FORM_ID_alter() for 'ys_layouts_detach_reusable_block'.
   *
   * Gin_lb only themes a hardcoded set of Layout Builder form IDs (see
   * \Drupal\gin_lb\Service\ContextValidator::$formIds); our custom "Make
   * non-reusable" confirm form is not in it, so its off-canvas dialog otherwise
   * falls back to the front-end (atomic) theme - rendering the primary button
   * as dark text on a blue background (a WCAG AA contrast failure) with cramped
   * spacing. Opt the form into gin_lb's theming so it matches core's
   * Remove/Move confirm dialogs, mirroring what gin_lb's own FormAlter does for
   * a recognized form.
   */
  #[Hook('form_ys_layouts_detach_reusable_block_alter')]
  public function formDetachReusableBlockAlter(&$form, FormStateInterface $form_state, $form_id) {
    // gin_lb only restyles when a non-Gin default theme is active (its whole
    // purpose is to bring Gin's look to the front-end-themed off-canvas).
    if ($this->ginLbContextValidator === NULL || !$this->ginLbContextValidator->isValidTheme()) {
      return;
    }
    $form['#gin_lb_form'] = TRUE;
    $form['#attributes']['class'][] = 'glb-form';
    // Propagate the flag to child elements after build so their theme hooks
    // pick up gin_lb's suggestions (e.g. the primary submit button gets
    // glb-button).
    $form['#after_build'][] = [
      'Drupal\gin_lb\HookHandler\FormAlter',
      'afterBuildAttachGinLbForm',
    ];
    // Give the confirm form the same off-canvas "canvas-form" layout gin_lb
    // applies to core's Remove/Move confirm dialogs (see FormAlter::alter,
    // layout_builder_remove_block branch): the canvas-form class spaces the
    // body below the header, and the description/actions containers align with
    // it - otherwise the description sits cramped against the header.
    $form['#attributes']['class'][] = 'canvas-form';
    if (isset($form['description'])) {
      $form['description']['#type'] = 'container';
      $form['description']['#attributes']['class'][] = 'canvas-form__settings';
    }
    if (isset($form['actions'])) {
      $form['actions']['#attributes']['class'][] = 'canvas-form__actions';
    }
    // gin_lb's confirm-dialog top spacing is keyed to core's own remove form
    // IDs, so extend the same padding to this form's off-canvas dialog.
    $form['#attached']['library'][] = 'ys_layouts/detach_reusable_block';
  }

  /**
   * Implements hook_form_FORM_ID_alter().
   */
  #[Hook('form_layout_builder_configure_section_alter')]
  public function formLayoutBuilderConfigureSectionAlter(&$form, FormStateInterface $form_state, $form_id) {

    // Add padding options to the section config form.
    $form_object = $form_state->getFormObject();
    $config = $form_object->getCurrentLayout()->getConfiguration();

    $form['padding_options'] = [
      '#type' => 'select',
      '#title' => $this->t('Section Padding Options'),
      '#options' => [
        'default' => $this->t('Padding on both top and bottom'),
        'no_top' => $this->t('No top padding'),
        'no_bottom' => $this->t('No bottom padding'),
        'no_padding' => $this->t('No padding (removes both top and bottom padding)'),
      ],
      '#default_value' => $config['ys_layouts_sections_config']['padding_options'] ?? 'default',
      '#description' => $this->t("To create connected sections, use 'No bottom padding' on the first section and 'No top padding' on the section below it. 'Padding on both top and bottom' maintains standard spacing for optimal readability."),
      '#weight' => 0,
      '#wrapper_attributes' => [
        'class' => ['glb-canvas-form__settings'],
      ],
    ];

    // Add our submit handler to the form.
    array_unshift($form['#submit'], [static::class, 'sectionsConfigSubmit']);

  }

  /**
   * Custom submit handler for submitting layout builder section config form.
   *
   * @param array $form
   *   The form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state object.
   */
  public static function sectionsConfigSubmit($form, FormStateInterface $form_state) {
    $form_object = $form_state->getFormObject();
    $config = $form_object->getCurrentLayout()->getConfiguration();
    if (!$config) {
      $config = [];
    }
    $config['ys_layouts_sections_config'] = [
      'padding_options' => $form_state->getValue('padding_options'),
    ];

    $form_object
      ->getCurrentLayout()
      ->setConfiguration($config);
  }

  /**
   * Implements hook_form_views_exposed_form_alter().
   *
   * Queues marking of site filter form fields so their label, input and select
   * templates also lose gin_lb's __gin_lb suggestions (#2310).
   */
  #[Hook('form_views_exposed_form_alter')]
  public function formViewsExposedFormAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (ExposedFormSuggestions::isSiteExposedForm($form)) {
      // Mark in #after_build so fields other modules swap in later are covered.
      $form['#after_build'][] = [ExposedFormSuggestions::class, 'afterBuild'];
    }
  }

}
