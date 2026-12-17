<?php

namespace Drupal\Tests\ys_layouts\Unit;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Form\FormBuilder;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Form\FormCacheInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Form\FormSubmitterInterface;
use Drupal\Core\Form\FormValidatorInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\Render\ElementInfoManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\Core\Url;
use Drupal\Core\Utility\CallableResolver;
use Drupal\layout_builder\Form\AddBlockForm;
use Drupal\layout_builder\SectionComponent;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_layouts\BlockRegionRestriction;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Tests the block create/configure form heading, labels and field order.
 *
 * Covers issue #1642. Three behaviours of the same form:
 *
 * - The heading names the block, and says whether the block is being created
 *   (the add modal) or configured (the off-canvas sidebar).
 * - The redundant "Block description" item is removed.
 * - The block's guidance renders before the Administrative label.
 *
 * The guidance is exercised through the form's #after_build rather than the
 * alter itself; see ys_layouts_lift_block_instructions() for why it cannot be
 * done in the alter, and for the surface-to-form-ID mapping the headings rely
 * on.
 *
 * Follows the procedural-alter pattern of ys_ai's
 * IntegrationSettingsFormAlterTest: the hook is a plain function, so the module
 * file is loaded and the function called against a form array shaped like the
 * real one.
 *
 * @group ys_layouts
 * @group yalesites
 */
class BlockConfigureFormTest extends UnitTestCase {

  /**
   * The guidance copy configured on the Accordion block type.
   */
  const INSTRUCTIONS = 'Accordions are used to hide and display on-page information.';

  /**
   * The id FormBuilder assigns the Administrative label field.
   */
  const LABEL_ID = 'edit-settings-label';

  /**
   * The id FormBuilder assigns the guidance field's wrapper.
   *
   * WidgetBase::form() gives the wrapper #parents ending in
   * "<field name>_wrapper", so the generated id carries that suffix.
   */
  const INSTRUCTIONS_ID = 'edit-settings-block-form-field-instructions-wrapper';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/ys_layouts.module';

    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    // ys_layouts_form_alter() first asks whether the add form's block is
    // refused in its region. Without a restriction manager there are no rules,
    // so every form here goes on to the alterations under test; the refusal
    // itself is covered by the BlockRegionRestrictionTest kernel test.
    $container->set('ys_layouts.block_region_restriction', new BlockRegionRestriction(
      $this->createMock(BlockManagerInterface::class),
    ));
    \Drupal::setContainer($container);
  }

  /**
   * Builds a form array shaped like the real configure-block form.
   *
   * Mirrors the state hook_form_alter() actually sees: BlockPluginTrait has
   * supplied the admin_label item and the label textfield, and block_form is
   * still an unprocessed container.
   *
   * @param string $admin_label
   *   The block's human-readable name, as BlockPluginTrait resolves it from
   *   the plugin definition.
   *
   * @return array
   *   The form array.
   */
  protected function blockForm(string $admin_label = 'Accordion'): array {
    return [
      'settings' => [
        'admin_label' => [
          '#type' => 'item',
          '#title' => 'Block description',
          '#plain_text' => $admin_label,
        ],
        'label' => [
          '#type' => 'textfield',
          '#title' => 'Administrative label',
          '#default_value' => $admin_label,
          // FormBuilder::doBuildForm() has already assigned the unique id, and
          // pointed the control at the description this field carries.
          '#id' => self::LABEL_ID,
          '#attributes' => ['aria-describedby' => self::LABEL_ID . '--description'],
        ],
        'label_display' => [
          '#type' => 'checkbox',
          '#title' => 'Display title',
        ],
        'block_form' => [
          '#type' => 'container',
          '#process' => [['Drupal\layout_builder\Plugin\Block\InlineBlock', 'processBlockForm']],
        ],
      ],
    ];
  }

  /**
   * Returns the guidance element the entity form display builds in #process.
   *
   * @return array
   *   A field_instructions render element.
   */
  protected function instructionsElement(): array {
    return [
      '#type' => 'container',
      // WidgetBase::form() wraps every field in a container, and
      // FormBuilder::doBuildForm() gives that container a unique id which
      // template_preprocess_container() renders onto the div.
      '#id' => self::INSTRUCTIONS_ID,
      '#array_parents' => ['settings', 'block_form', 'field_instructions'],
      // WidgetBase::form() has already put its classes here, so the reference
      // has to merge into an existing #attributes rather than create one.
      '#attributes' => [
        'class' => [
          'field--type-markup',
          'field--name-field-instructions',
          'field--widget-markup',
        ],
      ],
      'widget' => [
        0 => [
          'markup' => [
            '#type' => 'processed_text',
            '#text' => self::INSTRUCTIONS,
            '#format' => 'basic_html',
          ],
        ],
      ],
    ];
  }

  /**
   * Runs the alter hook over a form.
   *
   * @param array $form
   *   The form array.
   * @param string $form_id
   *   The form ID.
   *
   * @return array
   *   The altered form.
   */
  protected function alter(array $form, string $form_id): array {
    $form_state = $this->createMock(FormStateInterface::class);
    ys_layouts_form_alter($form, $form_state, $form_id);
    return $form;
  }

  /**
   * Runs the #after_build callbacks the alter registered.
   *
   * @param array $form
   *   The altered form.
   *
   * @return array
   *   The built form.
   */
  protected function afterBuild(array $form): array {
    $form_state = $this->createMock(FormStateInterface::class);
    foreach ($form['#after_build'] ?? [] as $callback) {
      $form = call_user_func($callback, $form, $form_state);
    }
    return $form;
  }

  /**
   * Returns the children of an element ordered the way it will render.
   *
   * @param array $element
   *   The render element.
   *
   * @return array
   *   The child keys, in weight order.
   */
  protected function renderOrder(array $element): array {
    return Element::children($element, TRUE);
  }

  /**
   * The modal used to create a block is headed "Create [Block Name]".
   */
  public function testAddBlockFormIsHeadedCreateAndNamesTheBlock(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');

    $this->assertSame(
      'Create Accordion',
      (string) $form['#title'],
      'The modal creates a new block, so its heading must say Create and name the block.'
    );

    // A second name, so the block cannot be hardcoded into the heading.
    $form = $this->alter($this->blockForm('Views: Recent posts'), 'layout_builder_add_block');
    $this->assertSame('Create Views: Recent posts', (string) $form['#title']);
  }

  /**
   * Placing an existing reusable block is headed "Place [Block Name]".
   */
  public function testAddFormForExistingReusableBlockIsHeadedPlace(): void {
    $component = $this->createMock(SectionComponent::class);
    $component->method('getPluginId')->willReturn('block_content:4f1c0e6a-0000-4000-8000-000000000000');
    $form_state = $this->createMock(FormStateInterface::class);
    $form_state->method('get')->with('layout_builder__component')->willReturn($component);

    $form = $this->blockForm('Taxonomy Display Block');
    ys_layouts_form_alter($form, $form_state, 'layout_builder_add_block');

    $this->assertSame('Place Taxonomy Display Block', (string) $form['#title']);
  }

  /**
   * Runs the alter against a request carrying the given wrapper format.
   *
   * @param string|null $wrapper_format
   *   The _wrapper_format query value, or NULL for a plain page load.
   * @param string $route_name
   *   The route the request is for. Defaults to the add form's own route.
   * @param array $build_args
   *   The form's build info args, as FormBuilder::getForm() records them.
   * @param string $form_id
   *   The form ID to alter.
   *
   * @return array
   *   The altered form, whose submit button had its #ajax stripped first, as
   *   layout_builder_browser_form_alter() does.
   */
  protected function alteredSubmitFor(?string $wrapper_format, string $route_name = 'layout_builder.add_block', array $build_args = [], string $form_id = 'layout_builder_add_block'): array {
    $stack = new RequestStack();
    $stack->push(new Request($wrapper_format === NULL ? [] : ['_wrapper_format' => $wrapper_format]));
    \Drupal::getContainer()->set('request_stack', $stack);
    $route_match = $this->createMock(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturn($route_name);
    \Drupal::getContainer()->set('current_route_match', $route_match);

    $form = $this->blockForm('Tiles');
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => 'Add block'];
    $form_state = (new FormState())->addBuildInfo('args', $build_args);
    ys_layouts_form_alter($form, $form_state, $form_id);
    return $form['actions']['submit'];
  }

  /**
   * Build info args for a block form placed in node 1's section 2, content.
   *
   * @param string $last
   *   The plugin ID (add form) or component UUID (update form).
   *
   * @return array
   *   The args, in the order the add and update forms take them.
   */
  protected function buildArgs(string $last): array {
    $section_storage = $this->createMock(SectionStorageInterface::class);
    $section_storage->method('getStorageType')->willReturn('overrides');
    $section_storage->method('getStorageId')->willReturn('node.1');
    return [$section_storage, 2, 'content', $last];
  }

  /**
   * On its own route the add form leaves the Ajax URL to core.
   */
  public function testOwnRouteLeavesTheAjaxUrlToCore(): void {
    $submit = $this->alteredSubmitFor('drupal_modal', 'layout_builder.add_block', $this->buildArgs('inline_block:post_card'));
    $this->assertSame('ys_layouts_block_form_ajax_submit', $submit['#ajax']['callback']);
    $this->assertArrayNotHasKey('url', $submit['#ajax']);
  }

  /**
   * An add form built by another route posts to the add-block route.
   *
   * The Views wizard builds the add form inside its own Ajax request. Core
   * points a missing #ajax URL at the current route, so Add block posted back
   * to the wizard, got a full HTML page, and threw a parsererror
   * (YaleSites-Internal#2390).
   */
  public function testAddFormBuiltElsewherePostsToTheAddBlockRoute(): void {
    $submit = $this->alteredSubmitFor('drupal_ajax', 'ys_views_wizard.choose', $this->buildArgs('inline_block:post_card'));
    $url = $submit['#ajax']['url'];
    $this->assertInstanceOf(Url::class, $url);
    $this->assertSame('layout_builder.add_block', $url->getRouteName());
    $this->assertSame([
      'section_storage_type' => 'overrides',
      'section_storage' => 'node.1',
      'delta' => 2,
      'region' => 'content',
      'plugin_id' => 'inline_block:post_card',
    ], $url->getRouteParameters());
    $this->assertTrue($submit['#ajax']['options']['query'][FormBuilderInterface::AJAX_FORM_REQUEST]);
  }

  /**
   * An update form built by another route posts to the update-block route.
   */
  public function testUpdateFormBuiltElsewherePostsToTheUpdateBlockRoute(): void {
    $submit = $this->alteredSubmitFor('drupal_ajax', 'some.other_route', $this->buildArgs('abc-uuid'), 'layout_builder_update_block');
    $url = $submit['#ajax']['url'];
    $this->assertSame('layout_builder.update_block', $url->getRouteName());
    $this->assertSame('abc-uuid', $url->getRouteParameters()['uuid']);
  }

  /**
   * Built elsewhere with no section storage, the submit stays a plain POST.
   *
   * Without the form's own route there is no URL to point the Ajax at, and the
   * current route's URL is the bug. A plain POST to the form's #action works.
   */
  public function testFormBuiltElsewhereWithoutStorageGetsNoAjax(): void {
    $submit = $this->alteredSubmitFor('drupal_ajax', 'ys_views_wizard.choose');
    $this->assertArrayNotHasKey('#ajax', $submit);
  }

  /**
   * A modal request gets its Ajax submit back, so errors stay in the dialog.
   *
   * @dataProvider ajaxWrapperFormatProvider
   */
  public function testAjaxSubmitIsRestoredForDialogRequests(string $format): void {
    $submit = $this->alteredSubmitFor($format);
    $this->assertSame('ys_layouts_block_form_ajax_submit', $submit['#ajax']['callback']);
  }

  /**
   * Builds a form state whose form object's ajaxSubmit returns a response.
   */
  protected function ajaxFormState(): FormState {
    $form_object = $this->createMock(AddBlockForm::class);
    $form_object->method('ajaxSubmit')->willReturn(new AjaxResponse());
    return (new FormState())->setFormObject($form_object);
  }

  /**
   * Returns the selectors of the dialogs a response closes.
   */
  protected function closedDialogs(AjaxResponse $response): array {
    $selectors = [];
    foreach ($response->getCommands() as $command) {
      if ($command['command'] === 'closeDialog') {
        $selectors[] = $command['selector'];
      }
    }
    return $selectors;
  }

  /**
   * A successful submit also closes the centered block browser dialog.
   *
   * Core's ajaxSubmit() only closes the off-canvas tray, so without this the
   * Add block dialog stayed open and a second click placed a duplicate.
   */
  public function testSuccessfulAjaxSubmitClosesTheBlockDialog(): void {
    $form_state = $this->ajaxFormState();
    $form_state->clearErrors();
    $form = [];
    $response = ys_layouts_block_form_ajax_submit($form, $form_state);
    $this->assertSame(['#layout-builder-modal'], $this->closedDialogs($response));
  }

  /**
   * A submit with validation errors keeps the dialog open to show them.
   */
  public function testFailedAjaxSubmitKeepsTheBlockDialogOpen(): void {
    $form_state = $this->ajaxFormState();
    $form_state->setErrorByName('label', 'Required.');
    $form = [];
    try {
      $response = ys_layouts_block_form_ajax_submit($form, $form_state);
    }
    finally {
      $form_state->clearErrors();
    }
    $this->assertSame([], $this->closedDialogs($response));
  }

  /**
   * Wrapper formats core treats as Ajax.
   */
  public static function ajaxWrapperFormatProvider(): array {
    return [
      'modal' => ['drupal_modal'],
      'ajax' => ['drupal_ajax'],
      'off canvas' => ['drupal_dialog.off_canvas'],
    ];
  }

  /**
   * A plain page load keeps its submit free of Ajax.
   */
  public function testNoAjaxSubmitOnPlainPageLoad(): void {
    $this->assertArrayNotHasKey('#ajax', $this->alteredSubmitFor(NULL));
    $this->assertArrayNotHasKey('#ajax', $this->alteredSubmitFor('html'));
  }

  /**
   * An existing Ajax binding is left alone.
   */
  public function testExistingAjaxBindingIsKept(): void {
    $stack = new RequestStack();
    $stack->push(new Request(['_wrapper_format' => 'drupal_modal']));
    \Drupal::getContainer()->set('request_stack', $stack);
    $form = $this->blockForm('Tiles');
    $form['actions']['submit'] = ['#type' => 'submit', '#ajax' => ['callback' => '::other']];
    ys_layouts_form_alter($form, $this->createMock(FormStateInterface::class), 'layout_builder_add_block');
    $this->assertSame('::other', $form['actions']['submit']['#ajax']['callback']);
  }

  /**
   * The off-canvas sidebar for an existing block is headed "Configure [Name]".
   */
  public function testUpdateBlockFormIsHeadedConfigureAndNamesTheBlock(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_update_block');

    $this->assertSame(
      'Configure Accordion',
      (string) $form['#title'],
      'The sidebar configures a block that already exists, so its heading must say Configure.'
    );
  }

  /**
   * The heading copes with an admin_label that is not a plain string.
   *
   * BlockPluginTrait copies $definition['admin_label'] into #plain_text
   * verbatim, and for an annotated or attributed plugin that is a
   * TranslatableMarkup rather than a string - so both the emptiness check and
   * the placeholder substitution have to be object-safe.
   */
  public function testHeadingAcceptsTranslatableAdminLabel(): void {
    $form = $this->blockForm();
    $form['settings']['admin_label']['#plain_text'] = new TranslatableMarkup(
      'Page Meta Block',
      [],
      [],
      $this->getStringTranslationStub()
    );

    $form = $this->alter($form, 'layout_builder_update_block');

    $this->assertSame('Configure Page Meta Block', (string) $form['#title']);
  }

  /**
   * An admin_label that renders empty keeps core's generic heading too.
   *
   * BlockPluginTrait copies the definition in verbatim, so #plain_text is
   * normally an object - and an object is never identical to '', so the guard
   * only works on the rendered name.
   */
  public function testAnAdminLabelThatRendersEmptyLeavesTheTitleAlone(): void {
    $form = $this->blockForm();
    $form['settings']['admin_label']['#plain_text'] = new FormattableMarkup('@name', ['@name' => '']);

    $form = $this->alter($form, 'layout_builder_add_block');

    $this->assertArrayNotHasKey('#title', $form, 'A heading reading "Create " names nothing.');
    $this->assertArrayHasKey(
      'admin_label',
      $form['settings'],
      'The item is only redundant once the heading names the block.'
    );
  }

  /**
   * A block with no resolvable name keeps core's generic heading.
   */
  public function testMissingAdminLabelLeavesTheTitleAlone(): void {
    $form = $this->blockForm();
    unset($form['settings']['admin_label']);

    $form = $this->alter($form, 'layout_builder_add_block');

    $this->assertArrayNotHasKey(
      '#title',
      $form,
      'With no name to substitute, the route title must stand rather than a half-built heading.'
    );
  }

  /**
   * The redundant "Block description" item is gone from both forms.
   */
  public function testRedundantBlockDescriptionItemIsRemoved(): void {
    foreach (['layout_builder_add_block', 'layout_builder_update_block'] as $form_id) {
      $form = $this->alter($this->blockForm(), $form_id);

      $this->assertArrayNotHasKey(
        'admin_label',
        $form['settings'],
        "The item only restates the name the heading now carries ($form_id)."
      );
    }
  }

  /**
   * The dialog stylesheet is attached, and scoped to these forms by a class.
   *
   * The stylesheet matches on :has(.ys-block-dialog), so dropping the class
   * would not fail visibly here - it would silently widen the stylesheet back
   * out to every dialog on the page. Asserting the two together keeps the
   * selector's hook and the attachment from drifting apart.
   */
  public function testTheDialogStylesheetIsAttachedAndScoped(): void {
    foreach (['layout_builder_add_block', 'layout_builder_update_block'] as $form_id) {
      $form = $this->alter($this->blockForm(), $form_id);

      $this->assertContains(
        'ys_layouts/block_dialog',
        $form['#attached']['library'] ?? [],
        "The dialog stylesheet is what centres the heading ($form_id)."
      );
      $this->assertContains(
        'ys_layouts/block_dialog_paragraphs',
        $form['#attached']['library'] ?? [],
        "Without it, Tabs and Accordion item rows shrink to a letter in the sidebar ($form_id)."
      );
      $this->assertContains(
        'ys-block-dialog',
        $form['#attributes']['class'] ?? [],
        "Without this class the stylesheet restyles every dialog ($form_id)."
      );
    }
  }

  /**
   * An unrelated form gets neither the stylesheet nor the scoping class.
   */
  public function testUnrelatedFormGetsNoDialogStyling(): void {
    $form = $this->alter($this->blockForm(), 'some_other_form');

    $this->assertArrayNotHasKey('#attached', $form);
    $this->assertArrayNotHasKey('#attributes', $form);
  }

  /**
   * Guidance renders before the Administrative label it introduces.
   */
  public function testInstructionsRenderBeforeTheAdministrativeLabel(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');

    // Only now does the entity form display exist, as it does in a real build.
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();
    $this->assertNotContains(
      'field_instructions',
      $this->renderOrder($form['settings']),
      'The fixture must start with the guidance buried in the embedded entity form.'
    );

    $form = $this->afterBuild($form);

    $order = $this->renderOrder($form['settings']);
    $this->assertContains('field_instructions', $order, 'The guidance must be lifted into the settings form.');
    $this->assertLessThan(
      array_search('label', $order, TRUE),
      array_search('field_instructions', $order, TRUE),
      'Guidance is only guidance if it comes before the fields it describes.'
    );

    $this->assertArrayNotHasKey(
      'field_instructions',
      $form['settings']['block_form'],
      'The guidance must be moved, not copied - two copies would render it twice.'
    );
    $this->assertSame(
      self::INSTRUCTIONS,
      $form['settings']['field_instructions']['widget'][0]['markup']['#text'],
      'The moved element must be the real one, with its configured copy intact.'
    );
  }

  /**
   * The lift survives the sorting that already happened during #process.
   *
   * Element::children() refuses to re-sort an element flagged #sorted, so a
   * weight set afterwards would be silently ignored.
   */
  public function testLiftSurvivesAlreadySortedSettings(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();
    $form['settings']['#sorted'] = TRUE;

    $form = $this->afterBuild($form);

    $order = $this->renderOrder($form['settings']);
    $this->assertLessThan(
      array_search('label', $order, TRUE),
      array_search('field_instructions', $order, TRUE),
      'A stale #sorted flag must not strand the guidance at the bottom.'
    );
  }

  /**
   * Running the callback twice does not move the guidance twice.
   *
   * Core guards #after_build with #after_build_done, so this should not happen
   * in practice - but the callback is cheap to make idempotent and a stray
   * second run would otherwise be free to corrupt the form.
   */
  public function testLiftIsIdempotent(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();

    $once = $this->afterBuild($form);
    $twice = $this->afterBuild($once);

    $this->assertSame($once, $twice, 'A second run must be a no-op.');
  }

  /**
   * Returns the ids the Administrative label points a screen reader at.
   *
   * @param array $form
   *   The built form.
   *
   * @return array
   *   The aria-describedby ids, in the order they are announced.
   */
  protected function describedBy(array $form): array {
    $value = $form['settings']['label']['#attributes']['aria-describedby'] ?? '';
    return array_values(array_filter(explode(' ', $value)));
  }

  /**
   * The guidance is announced to someone who tabs straight to the field.
   *
   * The guidance is visible copy introducing the whole form, but focus lands on
   * the Administrative label, and a control only announces a description it
   * actually references - so reading the form linearly was the only way to hear
   * it.
   */
  public function testGuidanceIsAnnouncedWithTheAdministrativeLabel(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();

    $form = $this->afterBuild($form);

    $this->assertSame(
      [self::INSTRUCTIONS_ID, self::LABEL_ID . '--description'],
      $this->describedBy($form),
      'The guidance must be referenced, and must not displace the description core already wired up.'
    );
  }

  /**
   * The reference points at an element that will actually exist.
   *
   * An aria-describedby pointing at a missing id is worse than none at all: the
   * description is silently dropped rather than announced.
   */
  public function testTheReferencedGuidanceIdIsRendered(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();

    $form = $this->afterBuild($form);

    $this->assertSame(
      self::INSTRUCTIONS_ID,
      $form['settings']['field_instructions']['#attributes']['id'],
      'The wrapper must carry the id as an attribute, so the div renders it.'
    );
    $this->assertContains(self::INSTRUCTIONS_ID, $this->describedBy($form));
  }

  /**
   * A field with no description of its own still gets the guidance.
   */
  public function testGuidanceWiringWhenTheFieldHasNoDescriptionOfItsOwn(): void {
    $form = $this->blockForm();
    unset($form['settings']['label']['#attributes']);
    $form = $this->alter($form, 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();

    $form = $this->afterBuild($form);

    $this->assertSame([self::INSTRUCTIONS_ID], $this->describedBy($form));
  }

  /**
   * An id something else already referenced is not added a second time.
   *
   * Core only ever writes "<id>--description" here, so the collision has to be
   * seeded: another module's alter is the way this would arise.
   */
  public function testAnAlreadyReferencedGuidanceIdIsNotDuplicated(): void {
    $form = $this->blockForm();
    $form['settings']['label']['#attributes']['aria-describedby'] = self::INSTRUCTIONS_ID;
    $form = $this->alter($form, 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();

    $form = $this->afterBuild($form);

    $this->assertSame([self::INSTRUCTIONS_ID], $this->describedBy($form));
  }

  /**
   * Referencing the guidance leaves the wrapper's own attributes intact.
   */
  public function testWiringKeepsTheWrappersExistingAttributes(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');
    $form['settings']['block_form']['field_instructions'] = $this->instructionsElement();

    $form = $this->afterBuild($form);

    $this->assertContains(
      'field--name-field-instructions',
      $form['settings']['field_instructions']['#attributes']['class'],
      'The id must be merged into the widget classes, not written over them.'
    );
  }

  /**
   * A block type with no guidance leaves the existing description alone.
   */
  public function testNoGuidanceLeavesTheDescribedbyUntouched(): void {
    $form = $this->afterBuild($this->alter($this->blockForm(), 'layout_builder_add_block'));

    $this->assertSame([self::LABEL_ID . '--description'], $this->describedBy($form));
  }

  /**
   * Guidance with no id is not referenced at all.
   *
   * Better to leave the field describing only itself than to point at nothing.
   */
  public function testGuidanceWithoutAnIdIsNotReferenced(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_add_block');
    $instructions = $this->instructionsElement();
    unset($instructions['#id']);
    $form['settings']['block_form']['field_instructions'] = $instructions;

    $form = $this->afterBuild($form);

    $this->assertSame([self::LABEL_ID . '--description'], $this->describedBy($form));
    $this->assertArrayHasKey(
      'field_instructions',
      $form['settings'],
      'The guidance is still lifted; only the reference is skipped.'
    );
  }

  /**
   * Guidance the editor cannot see is not referenced.
   *
   * On a reusable placement core gates block_form on "create and edit custom
   * blocks" and FormBuilder stamps that #access onto every child, so for an
   * editor without the permission the guidance is lifted but never rendered.
   */
  public function testInaccessibleGuidanceIsNotReferenced(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_update_block');
    $instructions = $this->instructionsElement();
    $instructions['#access'] = FALSE;
    $form['settings']['block_form']['field_instructions'] = $instructions;

    $form = $this->afterBuild($form);

    $this->assertSame(
      [self::LABEL_ID . '--description'],
      $this->describedBy($form),
      'Pointing at an element that will not render drops the description silently.'
    );
    $this->assertArrayHasKey(
      'field_instructions',
      $form['settings'],
      'The lift itself is unaffected; only the reference is skipped.'
    );
  }

  /**
   * A block type with no guidance field is left alone.
   */
  public function testBlockTypeWithoutInstructionsIsUnchanged(): void {
    $form = $this->afterBuild($this->alter($this->blockForm(), 'layout_builder_add_block'));

    $this->assertArrayNotHasKey('field_instructions', $form['settings']);
  }

  /**
   * A reusable placement keeps its guidance lifted too.
   *
   * Reusable block_content placements build the entity subform at the top
   * level rather than under settings.
   */
  public function testReusablePlacementGuidanceIsAlsoLifted(): void {
    $form = $this->alter($this->blockForm(), 'layout_builder_update_block');
    unset($form['settings']['block_form']);
    $form['block_form']['field_instructions'] = $this->instructionsElement();

    $form = $this->afterBuild($form);

    $order = $this->renderOrder($form['settings']);
    $this->assertLessThan(
      array_search('label', $order, TRUE),
      array_search('field_instructions', $order, TRUE)
    );
    $this->assertArrayNotHasKey('field_instructions', $form['block_form']);
  }

  /**
   * The existing reusable-block relabeling still applies.
   *
   * Regression guard for the behaviour ys_layouts_form_alter() already had.
   */
  public function testReusableBlockRelabelingIsUnaffected(): void {
    $form = $this->blockForm();
    $form['reusable'] = ['#type' => 'checkbox', '#title' => 'Reusable'];
    $form['info'] = ['#type' => 'textfield', '#title' => 'Block description'];

    $form = $this->alter($form, 'layout_builder_update_block');

    $row = $form['reusable_toggle'];
    $this->assertSame('Reusable Block', (string) $row['reusable']['#title']);
    $this->assertSame('Reusable Block title', (string) $row['body']['info']['#title']);
    $this->assertSame('Configure Accordion', (string) $form['#title']);
  }

  /**
   * The reusable toggle row is a real container around both fields.
   *
   * Replaces a wrapper opened in one field's #prefix and closed in the
   * other's #suffix, which only produced valid markup while the two rendered
   * adjacently. The fields keep top-level #parents, so their submitted
   * values and input names do not change (see
   * testReusableToggleRowKeepsValuesAtFormRoot()).
   */
  public function testReusableToggleRowWrapsBothFields(): void {
    $form = $this->blockForm();
    $form['reusable'] = ['#type' => 'checkbox', '#title' => 'Reusable', '#access' => TRUE];
    $form['info'] = ['#type' => 'textfield', '#title' => 'Block description'];
    $form['actions'] = ['#type' => 'actions'];

    $form = $this->alter($form, 'layout_builder_add_block');

    $this->assertArrayNotHasKey('reusable', $form);
    $this->assertArrayNotHasKey('info', $form);
    $this->assertSame(
      ['settings', 'reusable_toggle', 'actions'],
      array_values(array_filter(array_keys($form), fn ($key) => $key[0] !== '#')),
      'The row takes the place of the two fields, ahead of the actions.'
    );

    $row = $form['reusable_toggle'];
    $this->assertSame('container', $row['#type']);
    $this->assertSame(['ys-toggle-row', 'ys-toggle-row--has-settings'], $row['#attributes']['class']);
    $this->assertFalse($row['#tree']);
    $this->assertSame(['reusable'], $row['reusable']['#parents']);
    $this->assertSame(['info'], $row['body']['info']['#parents']);
    $this->assertArrayNotHasKey('#prefix', $row['reusable']);
    $this->assertSame('container', $row['body']['#type']);
    $this->assertSame(['ys-toggle-row__body'], $row['body']['#attributes']['class']);
    $this->assertArrayNotHasKey('#prefix', $row['body']['info']);
    $this->assertArrayNotHasKey('#suffix', $row['body']['info']);
    $this->assertSame(
      ['disabled' => [':input[name="reusable"]' => ['checked' => FALSE]]],
      $row['body']['info']['#states']
    );
  }

  /**
   * Built under a #tree root, the wrapped fields submit at the form root.
   *
   * ConfigureBlockFormBase sets #tree on the configure-block form and its
   * submitForm() reads getValue('reusable') and getValue('info'). Runs the
   * altered form through FormBuilder::doBuildForm() as a programmed
   * submission and checks the input names and values it assigns.
   */
  public function testReusableToggleRowKeepsValuesAtFormRoot(): void {
    $form = $this->blockForm();
    $form['#tree'] = TRUE;
    $form['reusable'] = ['#type' => 'checkbox', '#title' => 'Reusable', '#access' => TRUE];
    $form['info'] = ['#type' => 'textfield', '#title' => 'Block description', '#access' => TRUE];
    $form = $this->alter($form, 'layout_builder_add_block');
    // Only the toggle row is under test; the rest needs real services.
    unset($form['settings'], $form['#after_build']);
    $form['#type'] = 'form';
    $form['#parents'] = [];
    $form['#action'] = '/layout_builder/add';

    $element_info = $this->createMock(ElementInfoManagerInterface::class);
    $element_info->method('getInfo')->willReturnCallback(
      fn ($type) => in_array($type, ['checkbox', 'textfield'], TRUE) ? ['#input' => TRUE] : []
    );
    $form_builder = new FormBuilder(
      $this->createMock(FormValidatorInterface::class),
      $this->createMock(FormSubmitterInterface::class),
      $this->createMock(FormCacheInterface::class),
      $this->createMock(ModuleHandlerInterface::class),
      $this->createMock(EventDispatcherInterface::class),
      new RequestStack(),
      $this->createMock(ClassResolverInterface::class),
      $element_info,
      $this->createMock(ThemeManagerInterface::class),
      $this->createMock(CsrfTokenGenerator::class),
      $this->createStub(CallableResolver::class),
    );
    $form_state = (new FormState())
      ->setProgrammed()
      ->setUserInput(['reusable' => 1, 'info' => 'Shared promo']);

    $form_builder->doBuildForm('layout_builder_add_block', $form, $form_state);

    $this->assertSame(1, $form_state->getValue('reusable'));
    $this->assertSame('Shared promo', $form_state->getValue('info'));
    $this->assertFalse($form_state->hasValue('reusable_toggle'));
    $this->assertSame('reusable', $form['reusable_toggle']['reusable']['#name']);
    $this->assertSame('info', $form['reusable_toggle']['body']['info']['#name']);
  }

  /**
   * The row follows the checkbox's access, so it never renders empty.
   */
  public function testReusableToggleRowFollowsAccess(): void {
    $form = $this->blockForm();
    $form['reusable'] = ['#type' => 'checkbox', '#title' => 'Reusable', '#access' => FALSE];
    $form['info'] = ['#type' => 'textfield', '#title' => 'Block description', '#access' => FALSE];

    $form = $this->alter($form, 'layout_builder_add_block');

    $this->assertFalse($form['reusable_toggle']['#access']);
  }

  /**
   * A group already set on the fields moves to the row.
   *
   * Keeps the listing-block General tab grouping intact whichever form alter
   * runs first.
   */
  public function testReusableToggleRowInheritsFieldGroup(): void {
    $form = $this->blockForm();
    $form['reusable'] = ['#type' => 'checkbox', '#group' => 'group_listing_general', '#weight' => 20];
    $form['info'] = ['#type' => 'textfield', '#group' => 'group_listing_general', '#weight' => 21];

    $form = $this->alter($form, 'layout_builder_update_block');

    $row = $form['reusable_toggle'];
    $this->assertSame('group_listing_general', $row['#group']);
    $this->assertSame(20, $row['#weight']);
    $this->assertArrayNotHasKey('#group', $row['reusable']);
    $this->assertArrayNotHasKey('#group', $row['body']['info']);
  }

  /**
   * Unrelated forms are not touched.
   */
  public function testUnrelatedFormIsNotAltered(): void {
    $form = $this->blockForm();

    $this->assertSame(
      $form,
      $this->alter($form, 'node_page_edit_form'),
      'Only the two configure-block forms are in scope.'
    );
  }

}
