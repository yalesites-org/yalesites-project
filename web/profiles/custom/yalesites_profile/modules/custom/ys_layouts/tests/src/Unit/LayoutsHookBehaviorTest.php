<?php

namespace Drupal\Tests\ys_layouts\Unit;

use Drupal\block_content\BlockContentInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Layout\LayoutDefault;
use Drupal\Core\Layout\LayoutDefinition;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\gin_lb\Service\ContextValidatorInterface;
use Drupal\layout_builder\Form\ConfigureSectionForm;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionStorage\SectionStorageManagerInterface;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_layouts\Hook\FormHooks;
use Drupal\ys_layouts\Hook\PreprocessHooks;
use Drupal\ys_layouts\Hook\ThemeHooks;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests what the ys_layouts hooks do that no other test runs.
 *
 * @group yalesites
 * @group ys_layouts
 */
class LayoutsHookBehaviorTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Builds the form hooks, with gin_lb's validator if one is given.
   */
  private function formHooks(?object $context_validator = NULL): FormHooks {
    return new FormHooks(new RequestStack(), $this->createMock(RouteMatchInterface::class), $context_validator);
  }

  /**
   * Builds the preprocess hooks.
   */
  private function preprocessHooks(?RouteMatchInterface $route_match = NULL): PreprocessHooks {
    return new PreprocessHooks(
      $route_match ?? $this->createMock(RouteMatchInterface::class),
      $this->createMock(SectionStorageManagerInterface::class),
    );
  }

  /**
   * A plugin block gets its padding class from its configuration.
   */
  public function testPluginBlockPadding(): void {
    $variables = [
      'in_preview' => FALSE,
      'content' => [],
      'elements' => ['#configuration' => ['padding_options' => 'no_top']],
    ];

    $this->preprocessHooks()->preprocessBlock($variables);

    $this->assertSame('no-top', $variables['padding_options']);
  }

  /**
   * In the Layout Builder preview a block learns which section it is in.
   */
  public function testPreviewBlockGetsItsSectionLayout(): void {
    $section_storage = $this->createMock(SectionStorageInterface::class);
    $section_storage->method('getSection')->with(1)->willReturn(new Section('layout_onecol'));
    $route_match = $this->createMock(RouteMatchInterface::class);
    $route_match->method('getParameter')->with('section_storage')->willReturn($section_storage);
    $variables = [
      'in_preview' => TRUE,
      'content' => [],
      'elements' => [
        '#configuration' => ['provider' => 'layout_builder'],
        '#contextual_links' => ['layout_builder_block' => ['route_parameters' => ['delta' => 1]]],
      ],
    ];

    $this->preprocessHooks($route_match)->preprocessBlock($variables);

    $this->assertSame('layout_onecol', $variables['layout_section']);
  }

  /**
   * Section padding and the page meta defaults reach the layout templates.
   */
  public function testLayoutVariables(): void {
    $variables = [
      'settings' => ['ys_layouts_sections_config' => ['padding_options' => 'no_bottom']],
      'content' => [],
    ];

    $hooks = $this->preprocessHooks();
    $hooks->preprocessLayout($variables);
    $hooks->preprocessLayoutPageMeta($variables);

    $this->assertSame('no-bottom', $variables['settings']['padding']);
    $this->assertTrue($variables['show_breadcrumbs']);
    $this->assertSame('default', $variables['section_theme']);
  }

  /**
   * A reusable block is themed like an inline block of its bundle.
   */
  public function testReusableBlockTemplateSuggestion(): void {
    $block_content = $this->createMock(BlockContentInterface::class);
    $block_content->method('bundle')->willReturn('accordion');
    $variables = ['elements' => ['content' => ['#block_content' => $block_content]]];

    $suggestions = (new ThemeHooks())->themeSuggestionsBlock($variables);

    $this->assertSame(['block__inline_block__accordion'], $suggestions);
  }

  /**
   * The section form gets the padding select and saves what was picked.
   */
  public function testSectionPaddingFormAndSubmit(): void {
    $layout = new LayoutDefault([], 'layout_onecol', new LayoutDefinition([]));
    $form_object = $this->createMock(ConfigureSectionForm::class);
    $form_object->method('getCurrentLayout')->willReturn($layout);
    $form_state = (new FormState())->setFormObject($form_object);
    $form = ['#submit' => ['::submitForm']];

    $this->formHooks()->formLayoutBuilderConfigureSectionAlter($form, $form_state, 'layout_builder_configure_section');
    $this->assertSame('default', $form['padding_options']['#default_value']);
    $this->assertSame([FormHooks::class, 'sectionsConfigSubmit'], $form['#submit'][0]);

    $form_state->setValue('padding_options', 'no_top');
    call_user_func($form['#submit'][0], $form, $form_state);

    $this->assertSame(
      ['padding_options' => 'no_top'],
      $layout->getConfiguration()['ys_layouts_sections_config'],
    );
  }

  /**
   * The detach confirm form is themed by gin_lb only where gin_lb applies.
   */
  public function testDetachFormTakesGinLbTheming(): void {
    $context_validator = $this->createMock(ContextValidatorInterface::class);
    $context_validator->method('isValidTheme')->willReturn(TRUE);
    $form = ['description' => ['#markup' => 'Sure?'], 'actions' => []];
    $form_state = new FormState();

    $themed = $form;
    $this->formHooks($context_validator)->formDetachReusableBlockAlter($themed, $form_state, 'ys_layouts_detach_reusable_block');
    $this->assertSame(['glb-form', 'canvas-form'], $themed['#attributes']['class']);
    $this->assertSame(['ys_layouts/detach_reusable_block'], $themed['#attached']['library']);

    $untouched = $form;
    $this->formHooks()->formDetachReusableBlockAlter($untouched, $form_state, 'ys_layouts_detach_reusable_block');
    $this->assertSame($form, $untouched);
  }

}
