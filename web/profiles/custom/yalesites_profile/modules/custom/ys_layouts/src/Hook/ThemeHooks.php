<?php

namespace Drupal\ys_layouts\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\ys_layouts\Theme\ExposedFormSuggestions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Theme registry and template suggestion hooks.
 */
class ThemeHooks {

  /**
   * Constructs a ThemeHooks object.
   *
   * @param object|null $ginLbContextValidator
   *   Gin_lb's context validator, NULL where gin_lb is not installed.
   */
  public function __construct(
    #[Autowire(service: 'gin_lb.context_validator')] protected ?object $ginLbContextValidator = NULL,
  ) {}

  /**
   * Add template files.
   *
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme($existing, $type, $theme, $path): array {
    return [
      'ys_event_meta_block' => [
        'variables' => [
          'event_title__heading' => NULL,
          'event_dates' => [],
          'ics_url' => NULL,
          'canonical_url' => NULL,
          'ticket_url' => NULL,
          'ticket_cost' => NULL,
          'place' => [],
          'room' => NULL,
          'location_details' => NULL,
          'event_types' => [],
          'event_audience' => [],
          'event_topics' => [],
          'description' => NULL,
          'event_meta__cta_primary__href' => NULL,
          'event_meta__cta_primary__content' => NULL,
          'event_experience' => NULL,
          'localist_image_url' => NULL,
          'localist_image_alt' => NULL,
          'teaser_media' => [],
          'has_register' => NULL,
          'cost_button_text' => 'Register',
          'localist_url' => NULL,
          'stream_url' => NULL,
          'stream_embed_code' => NULL,
          'event_source' => NULL,
          'event_id' => NULL,
          'event_featured_date' => NULL,
          'event_featured_index' => NULL,
        ],
      ],
      'ys_page_meta_block' => [
        'variables' => [
          'page_title' => NULL,
          'page_title_display' => 'visible',
        ],
      ],
      'ys_post_meta_block' => [
        'variables' => [
          'label' => NULL,
          'author' => NULL,
          'date_formatted' => NULL,
          'show_read_time' => NULL,
          'show_social_media_sharing_links' => NULL,
          'post_authors' => NULL,
        ],
      ],
      'ys_profile_meta_block' => [
        'variables' => [
          'profile_meta__heading' => NULL,
          'profile_meta__title_line' => NULL,
          'profile_meta__subtitle_line' => NULL,
          'profile_meta__department' => NULL,
          'profile_meta__pronouns' => NULL,
          'media_id' => NULL,
          'profile_meta__image_orientation' => NULL,
          'profile_meta__image_style' => NULL,
          'profile_meta__image_alignment' => NULL,
        ],
      ],
      'ys_profile_contact_block' => [
        'variables' => [
          'email' => NULL,
          'phone' => NULL,
          'address' => [],
          'padding_options' => 'default',
        ],
      ],
      'ys_resource_meta_block' => [
        'variables' => [
          'resource_meta__heading' => NULL,
          'resource_meta__category' => NULL,
          'resource_meta__publish_date' => NULL,
          'resource_meta__metadata' => [],
          'resource_meta__resource_type' => NULL,
          'resource_meta__download_url' => NULL,
          'resource_meta__download_label' => NULL,
          'resource_meta__download_aria_label' => NULL,
          'resource_meta__media_id' => NULL,
          'resource_meta__document_image' => NULL,
          'resource_meta__description' => NULL,
          'resource_meta__citation' => NULL,
          'resource_meta__abstract' => NULL,
          'resource_meta__journal_publication_name' => NULL,
          'resource_meta__journal_publication_issue' => NULL,
          'resource_meta__authors' => [],
          'resource_meta__external_source' => [],
        ],
      ],
      'ys_taxonomy_display_block' => [
        'variables' => [
          'items' => [],
          'theme_selection' => NULL,
        ],
      ],
      'ys_related_content_block' => [
        'variables' => [
          'related_content__heading' => NULL,
          'related_content__heading_id' => NULL,
          'related_content__view' => NULL,
        ],
      ],
    ];
  }

  /**
   * Allows reusable blocks to use the same template as inline blocks.
   *
   * Implements hook_theme_suggestions_block().
   */
  #[Hook('theme_suggestions_block')]
  public function themeSuggestionsBlock($variables) {
    if (isset($variables['elements']['content']['#block_content'])) {
      return [
        'block__inline_block__' . $variables['elements']['content']['#block_content']->bundle(),
      ];
    }
  }

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for text_format_wrapper.
   *
   * Gin_lb gives a variables-only theme hook like this one its __gin_lb
   * template only on a fixed list of routes, and Configure block
   * (layout_builder.update_block) is not on it. So a rich-text field's help
   * text was styled when adding a block but not when editing one. This extends
   * the suggestion to every route gin_lb treats as a Layout Builder route.
   */
  #[Hook('theme_suggestions_text_format_wrapper_alter')]
  public function themeSuggestionsTextFormatWrapperAlter(array &$suggestions, array $variables) {
    if ($this->ginLbContextValidator === NULL) {
      return;
    }
    if ($this->ginLbContextValidator->isValidTheme()
      && $this->ginLbContextValidator->isLayoutBuilderRoute()
      && !in_array('text_format_wrapper__gin_lb', $suggestions, TRUE)) {
      $suggestions[] = 'text_format_wrapper__gin_lb';
    }
  }

  /**
   * Implements hook_theme_suggestions_alter().
   *
   * Runs after gin_lb's own alter (module order) and removes its __gin_lb form
   * suggestions from View block filter forms, so atomic's ys-filter-form
   * template still wins after a Layout Builder AJAX refresh (#2310).
   */
  #[Hook('theme_suggestions_alter')]
  public function themeSuggestionsAlter(array &$suggestions, array $variables, string $hook): void {
    if (isset($variables['element']) && is_array($variables['element'])) {
      $suggestions = ExposedFormSuggestions::filter($suggestions, $variables['element']);
    }
  }

}
