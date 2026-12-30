<?php

namespace Drupal\Tests\ys_layouts\Kernel;

use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Drupal\ys_layouts\Hook\AlterHooks;
use Drupal\ys_layouts\Hook\FormHooks;
use Drupal\ys_layouts\Hook\PreprocessHooks;
use Drupal\ys_layouts\Hook\ThemeHooks;

/**
 * Tests that Drupal runs every ys_layouts hook from its hook classes.
 *
 * @group yalesites
 * @group ys_layouts
 */
class LayoutsHooksTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'block',
    'block_content',
    'layout_discovery',
    'layout_builder',
    'quick_node_clone',
    'formdazzle',
    'ys_themes',
    'ys_layouts',
    'gin_lb',
  ];

  /**
   * Lists the ys_layouts implementations of a hook.
   *
   * @return string[]
   *   "Class::method" or function names.
   */
  private function implementations(string $hook): array {
    $implementations = [];
    $this->container->get('module_handler')->invokeAllWith($hook, function (callable $callable, string $module) use (&$implementations) {
      if ($module === 'ys_layouts') {
        $reflection = new \ReflectionFunction(\Closure::fromCallable($callable));
        $class = $reflection->getClosureScopeClass()?->getName();
        $implementations[] = $class ? $class . '::' . $reflection->getName() : $reflection->getName();
      }
    });
    return $implementations;
  }

  /**
   * Each hook ys_layouts implements is run by one of its hook classes.
   */
  public function testHooksAreRegisteredOnHookClasses(): void {
    $expected = [
      'theme' => ThemeHooks::class . '::theme',
      'theme_suggestions_block' => ThemeHooks::class . '::themeSuggestionsBlock',
      'theme_suggestions_text_format_wrapper_alter' => ThemeHooks::class . '::themeSuggestionsTextFormatWrapperAlter',
      'theme_suggestions_alter' => ThemeHooks::class . '::themeSuggestionsAlter',
      'preprocess_block' => PreprocessHooks::class . '::preprocessBlock',
      'preprocess_text_format_wrapper__gin_lb' => PreprocessHooks::class . '::preprocessTextFormatWrapperGinLb',
      'preprocess_form_element' => PreprocessHooks::class . '::preprocessFormElement',
      'preprocess_layout' => PreprocessHooks::class . '::preprocessLayout',
      'preprocess_layout__page_meta' => PreprocessHooks::class . '::preprocessLayoutPageMeta',
      'form_alter' => FormHooks::class . '::formAlter',
      'form_ys_layouts_detach_reusable_block_alter' => FormHooks::class . '::formDetachReusableBlockAlter',
      'form_layout_builder_configure_section_alter' => FormHooks::class . '::formLayoutBuilderConfigureSectionAlter',
      'form_views_exposed_form_alter' => FormHooks::class . '::formViewsExposedFormAlter',
      'element_info_alter' => AlterHooks::class . '::elementInfoAlter',
      'library_info_alter' => AlterHooks::class . '::libraryInfoAlter',
      'contextual_links_plugins_alter' => AlterHooks::class . '::contextualLinksPluginsAlter',
      'layout_alter' => AlterHooks::class . '::layoutAlter',
    ];

    foreach ($expected as $hook => $implementation) {
      $this->assertSame([$implementation], $this->implementations($hook), $hook);
    }
  }

  /**
   * The theme registry runs the preprocess hooks for their theme hooks.
   */
  public function testThemeRegistryRunsThePreprocessHooks(): void {
    $registry = $this->container->get('theme.registry')->get();
    $expected = [
      'block',
      'form_element',
      'layout__page_meta',
      'text_format_wrapper__gin_lb',
    ];

    foreach ($expected as $theme_hook) {
      // Core records a module's preprocess hook as module_preprocess_HOOK,
      // whether a function or a class implements it.
      $this->assertContains(
        'ys_layouts_preprocess_' . $theme_hook,
        $registry[$theme_hook]['preprocess functions'] ?? [],
        $theme_hook,
      );
    }
    $this->assertArrayHasKey('ys_event_meta_block', $registry);
  }

}
