<?php

namespace Drupal\ys_layouts\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\EntityContextDefinition;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\layout_builder\SectionStorage\SectionStorageManagerInterface;
use Drupal\ys_layouts\Theme\ExposedFormSuggestions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Preprocess hooks for blocks, layouts and form elements.
 */
class PreprocessHooks {

  /**
   * Constructs a PreprocessHooks object.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $routeMatch
   *   The current route match.
   * @param \Drupal\layout_builder\SectionStorage\SectionStorageManagerInterface $sectionStorageManager
   *   The section storage manager.
   */
  public function __construct(
    #[Autowire(service: 'current_route_match')] protected RouteMatchInterface $routeMatch,
    #[Autowire(service: 'plugin.manager.layout_builder.section_storage')] protected SectionStorageManagerInterface $sectionStorageManager,
  ) {}

  /**
   * Implements hook_preprocess_block().
   */
  #[Hook('preprocess_block')]
  public function preprocessBlock(&$variables) {
    // Sets variable if block is reusable for layout builder preview for
    // styling.
    if ($variables['in_preview'] && isset($variables['content']['#block_content'])) {
      if ($variables['content']['#block_content']->isReusable()) {
        $variables['is_reusable'] = TRUE;
      }
    }

    // Add layout_section variable for styling (Layout Builder context only).
    if (!empty($variables['elements']['#configuration']['provider']) && $variables['elements']['#configuration']['provider'] === 'layout_builder') {
      $this->addLayoutSection($variables);

      // Add block padding options from the field.
      if (isset($variables['content']['#block_content'])) {
        $block_content = $variables['content']['#block_content'];
        if ($block_content->hasField('field_padding_options') && !$block_content->get('field_padding_options')->isEmpty()) {
          $padding_value = $block_content->get('field_padding_options')->value;
          if ($padding_value) {
            // Replace underscores with hyphens for CSS classes.
            $variables['padding_options'] = str_replace('_', '-', $padding_value);
          }
        }

        // Add line treatment value for link_grid blocks.
        if ($block_content->bundle() === 'link_grid' && $block_content->hasField('field_line_treatment') && !$block_content->get('field_line_treatment')->isEmpty()) {
          $variables['link_grid__line_treatment'] = $block_content->get('field_line_treatment')->value;
        }
      }
    }

    // Add block padding options from the field.
    if (isset($variables['content']['#block_content'])) {
      $block_content = $variables['content']['#block_content'];
      $block_type = $block_content->bundle();

      // Add line treatment value for link_grid blocks.
      if ($block_type === 'link_grid' && $block_content->hasField('field_line_treatment') && !$block_content->get('field_line_treatment')->isEmpty()) {
        $variables['link_grid__line_treatment'] = $block_content->get('field_line_treatment')->value;
      }

      // Set default padding based on block type.
      $default_padding = 'default';
      $no_padding_blocks = [
        'text',
        'wrapped_text_callout',
        'grand_hero',
        'image_banner',
        'cta_banner',
        'video_banner',
        'image',
      ];

      if (in_array($block_type, $no_padding_blocks)) {
        $default_padding = 'no-padding';
      }

      if ($block_content->hasField('field_padding_options') && !$block_content->get('field_padding_options')->isEmpty()) {
        $padding_value = $block_content->get('field_padding_options')->value;
        if ($padding_value) {
          // Replace underscores with hyphens for CSS classes.
          $variables['padding_options'] = str_replace('_', '-', $padding_value);
        }
      }
      else {
        // Use block-specific default if no padding options set.
        $variables['padding_options'] = $default_padding;
      }
    }

    // Handle padding options for plugin blocks (non-content entity blocks).
    if (!isset($variables['padding_options']) && isset($variables['elements']['#configuration']['padding_options'])) {
      $padding_value = $variables['elements']['#configuration']['padding_options'];
      if ($padding_value) {
        // Replace underscores with hyphens for CSS classes.
        $variables['padding_options'] = str_replace('_', '-', $padding_value);
      }
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for text_format_wrapper__gin_lb.
   *
   * Styles a rich-text field's help text like every other field's in the Layout
   * Builder sidebar. Gin_lb's template prints these attributes on the
   * description div, but they carry the text field's own classes and no
   * description class, so the help text rendered as full-size body text. The
   * classes match what gin_lb's form-element template gives other descriptions;
   * the library closes the gap above the help text.
   */
  #[Hook('preprocess_text_format_wrapper__gin_lb')]
  public function preprocessTextFormatWrapperGinLb(array &$variables) {
    $variables['attributes']['class'][] = 'description';
    $variables['attributes']['class'][] = 'form-item__description';
    $variables['#attached']['library'][] = 'ys_layouts/gin_lb_text_format';
  }

  /**
   * Implements hook_preprocess_form_element().
   *
   * Carries the filter form marker onto the label so the label template also
   * loses its __gin_lb suggestion (#2310).
   */
  #[Hook('preprocess_form_element')]
  public function preprocessFormElement(array &$variables): void {
    ExposedFormSuggestions::markLabel($variables);
  }

  /**
   * Implements hook_preprocess_HOOK().
   */
  #[Hook('preprocess_layout')]
  public function preprocessLayout(&$variables) {
    // Add the Layout Builder section configuration to the $variables.
    if (isset($variables['settings']['ys_layouts_sections_config'])) {
      $config = $variables['settings']['ys_layouts_sections_config'];

      if (isset($config['padding_options']) && $config['padding_options']) {
        // Replace underscores with hyphens.
        $padding_options = str_replace('_', '-', $config['padding_options']);
        $variables['settings']['padding'] = $padding_options;
      }
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for the page_meta layout.
   *
   * Reads the breadcrumb visibility setting from the Page Meta block and
   * exposes it to the layout template, which renders the breadcrumb block at
   * the layout level rather than inside the block itself. Breadcrumbs default
   * to visible so existing pages are unaffected.
   */
  #[Hook('preprocess_layout__page_meta')]
  public function preprocessLayoutPageMeta(&$variables) {
    $variables['show_breadcrumbs'] = TRUE;

    // The section color is stored on the Page Meta block. Core hands each
    // rendered block's configuration to the render array, which also works for
    // default displays and Layout Builder previews.
    $variables['section_theme'] = 'default';
    foreach ($variables['content']['page_meta'] ?? [] as $block) {
      if (is_array($block) && isset($block['#configuration']['section_theme'])) {
        $variables['section_theme'] = $block['#configuration']['section_theme'];
      }
    }

    $entity = $variables['content']['#entity'] ?? NULL;
    if ($entity instanceof FieldableEntityInterface && $entity->hasField('layout_builder__layout')) {
      foreach ($entity->get('layout_builder__layout')->getSections() as $section) {
        foreach ($section->getComponents() as $component) {
          $configuration = $component->get('configuration');
          if (($configuration['id'] ?? '') === 'page_meta_block' && ($configuration['breadcrumb_display'] ?? 'visible') === 'hidden') {
            $variables['show_breadcrumbs'] = FALSE;
          }
        }
      }
    }
  }

  /**
   * To aids in styling per section, set layout_section if using layout builder.
   *
   * For now this is only used with the link grid component:
   * atomic/templates/block/layout-builder/block--inline-block--link-grid.html.twig.
   */
  protected function addLayoutSection(&$variables) {
    $variables['layout_section'] = NULL;
    $block_id = NULL;

    // Different methods for in layout builder vs not.
    if ($variables['in_preview']) {
      if (isset($variables['elements']['#contextual_links'])) {
        $delta = $variables['elements']['#contextual_links']['layout_builder_block']['route_parameters']['delta'];
        $section_storage = $this->routeMatch->getParameter('section_storage');
        $section = $section_storage->getSection($delta);
        $variables['layout_section'] = $section->getLayoutId();
        return;
      }
    }
    else {
      if (isset($variables['elements']['content']['#block_content'])) {
        $block_id = $variables['configuration']['block_id'];
      }
      // Because we can't seem to get layout builder section info via the block.
      $entity = $this->routeMatch->getParameter('node') ?? $this->routeMatch->getParameter('entity');

      // Prevents errors during build.
      if (!$entity || !$entity instanceof EntityInterface) {
        return;
      }

      $context = new Context(new EntityContextDefinition($entity->getEntityTypeId()), $entity);
      $section_storage = $this->sectionStorageManager->createInstance('overrides');
      $section_storage->setContext('entity', $context);

      if ($section_storage && $block_id) {
        foreach ($section_storage->getSections() as $delta => $section) {
          foreach ($section->getComponents() as $component) {
            if (isset($component->get('configuration')['block_id']) && $component->get('configuration')['block_id'] === $block_id) {
              $variables['layout_section'] = $section->getLayoutId();
              break 2;
            }
          }
        }
      }
    }
  }

}
