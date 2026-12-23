<?php

namespace Drupal\ys_themes;

use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\RendererInterface;
use Psr\Log\LoggerInterface;

/**
 * Service to resolve color token references to actual hex values.
 */
class ColorTokenResolver {

  /**
   * The palette slots an editor can select, in the order they are shown.
   *
   * Slots six to eight are internal, and slot nine is the secondary
   * background, which is selectable -- hence the gap. This is the swatch
   * display order only; the component option-to-slot mapping in
   * getColorStylesForEntity() states the same six slots for itself, so that a
   * change here cannot repaint every component.
   */
  const PALETTE_SWATCH_SLOTS = ['one', 'two', 'three', 'four', 'five', 'nine'];

  /**
   * The path to the tokens JSON file.
   *
   * @var string
   */
  protected $jsonPath;

  /**
   * Parsed global theme colors, or NULL before the first parse.
   *
   * The token file is read once per request rather than once per caller: the
   * theme settings form alone resolves colors for 41 radios, and every option
   * needs the same parsed palette data.
   *
   * @var array|null
   */
  protected $globalThemeColors = NULL;

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * The theme extension list service.
   *
   * @var \Drupal\Core\Extension\ThemeExtensionList
   */
  protected $themeExtensionList;

  /**
   * The theme settings manager service.
   *
   * @var \Drupal\ys_themes\ThemeSettingsManager
   */
  protected $themeSettingsManager;

  /**
   * The renderer service.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * Constructs a ColorTokenResolver.
   *
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger service.
   * @param \Drupal\Core\Extension\ThemeExtensionList $theme_extension_list
   *   The theme extension list service.
   * @param \Drupal\ys_themes\ThemeSettingsManager $theme_settings_manager
   *   The theme settings manager service.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer service.
   */
  public function __construct(
    LoggerInterface $logger,
    ThemeExtensionList $theme_extension_list,
    ThemeSettingsManager $theme_settings_manager,
    RendererInterface $renderer,
  ) {
    $this->logger = $logger;
    $this->themeExtensionList = $theme_extension_list;
    $this->themeSettingsManager = $theme_settings_manager;
    $this->renderer = $renderer;
    $this->findTokenFiles();
  }

  /**
   * Finds the token files in available locations.
   *
   * Checks both _yale-packages (local dev) and node_modules (deployed).
   */
  protected function findTokenFiles() {
    // Get the atomic theme path using the theme extension list service.
    // getPath() returns a relative path, so we need to prepend DRUPAL_ROOT.
    try {
      $atomic_theme_relative = $this->themeExtensionList->getPath('atomic');
      $atomic_theme_path = DRUPAL_ROOT . '/' . $atomic_theme_relative;
    }
    catch (\Exception $e) {
      // Fallback to DRUPAL_ROOT if theme extension list fails.
      $atomic_theme_path = DRUPAL_ROOT . '/themes/contrib/atomic';
      $this->logger->warning('Could not get atomic theme path from extension list, using fallback: @path', [
        '@path' => $atomic_theme_path,
      ]);
    }

    $cl_dist_json = $atomic_theme_path .
      '/node_modules/@yalesites-org/component-library-twig/dist/tokens.json';

    if (file_exists($cl_dist_json)) {
      $this->jsonPath = $cl_dist_json;
      return;
    }

    // Default to primary path even if missing, so the warning is clear.
    $this->jsonPath = $cl_dist_json;
    $this->logger->warning('Token file not found; expected at @path', [
      '@path' => $cl_dist_json,
    ]);
  }

  /**
   * Gets all global theme colors with resolved hex values.
   *
   * @return array
   *   Array of themes with their color slots and hex values.
   *   Structure matches the Twig template: tokens['global-themes'].
   */
  public function getGlobalThemeColors() {
    if ($this->globalThemeColors === NULL) {
      $this->globalThemeColors = $this->loadGlobalThemeColors();
    }

    return $this->globalThemeColors;
  }

  /**
   * Reads and parses the token file.
   *
   * @return array
   *   Array of themes with their color slots and hex values, or an empty array
   *   if the token file is missing or unusable.
   *
   * @see \Drupal\ys_themes\ColorTokenResolver::getGlobalThemeColors()
   */
  protected function loadGlobalThemeColors() {
    if (!file_exists($this->jsonPath)) {
      $this->logger->warning('Color token JSON file not found: @json', [
        '@json' => $this->jsonPath,
      ]);
      return [];
    }

    try {
      $json = json_decode(file_get_contents($this->jsonPath), TRUE);

      if (!isset($json['global-themes'])) {
        $this->logger->warning('Token JSON does not contain global-themes key.');
        return [];
      }

      return $this->parseBuiltJson($json['global-themes'], $json);
    }
    catch (\Exception $e) {
      $this->logger->error('Error parsing color token files: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Parses the built JSON format (from node_modules).
   *
   * @param array $global_themes
   *   The global-themes data from tokens['global-themes'].
   * @param array $full_json
   *   The whole decoded token file, used to name colors by their HSL value.
   *
   * @return array
   *   Array of themes with their color slots and hex values.
   *   Structure matches: { theme_id: { label: "...", colors: {...} } }.
   */
  protected function parseBuiltJson(array $global_themes, array $full_json) {
    $color_lookup = $this->buildColorLookup($full_json);

    $themes = [];
    foreach ($global_themes as $theme_id => $theme_data) {
      // Structure matches the Twig template: values.label and values.colors.
      $theme_info = [
        'id' => $theme_id,
        'label' => $theme_data['label'] ?? $theme_id,
        'colors' => [],
      ];

      if (isset($theme_data['colors'])) {
        foreach ($theme_data['colors'] as $slot => $color_value) {
          // The token value is hex (as authored) or HSL (older builds).
          // Resolve it to hex either way.
          $hex_value = $this->colorToHex($color_value);
          // Look up the color name from the token value.
          $token_name = $color_lookup[$this->normalizeColorKey($color_value)] ?? $this->getSlotName($slot);
          // Store both the original token value and the resolved hex,
          // matching Twig structure. The 'hsl' key keeps its name for
          // compatibility but holds the raw token value, hex or HSL.
          $theme_info['colors'][$slot] = [
            'hsl' => $color_value,
            'hex' => $hex_value,
            'token' => $slot,
            'name' => $token_name,
            'css_var' => "--global-themes-{$theme_id}-colors-{$slot}",
          ];
        }
      }

      $themes[$theme_id] = $theme_info;
    }

    return $themes;
  }

  /**
   * Builds a lookup map of color values to color token names.
   *
   * @param array $json
   *   The parsed JSON data.
   *
   * @return array
   *   Array mapping color strings to human-readable color names.
   */
  protected function buildColorLookup(array $json) {
    $lookup = [];
    if (!isset($json['color'])) {
      return $lookup;
    }

    // Recursively traverse the color object to build the lookup.
    $this->traverseColorObject($json['color'], $lookup, []);

    return $lookup;
  }

  /**
   * Recursively traverses the color object to build HSL to name lookup.
   *
   * @param array $color_obj
   *   The color object or sub-object.
   * @param array &$lookup
   *   The lookup array being built (passed by reference).
   * @param array $path
   *   The current path in the color object (e.g., ['blue', 'yale']).
   */
  protected function traverseColorObject(array $color_obj, array &$lookup, array $path) {
    foreach ($color_obj as $key => $value) {
      if (is_string($value) && (preg_match('/^hsl\(/', $value) || $this->isHex($value))) {
        // This is an HSL or hex color value.
        $name_parts = array_merge($path, [$key]);
        // Capitalize each part and join with space.
        $name = implode(' ', array_map('ucfirst', $name_parts));
        $lookup[$this->normalizeColorKey($value)] = $name;
      }
      elseif (is_array($value)) {
        // Recurse into nested objects.
        $this->traverseColorObject($value, $lookup, array_merge($path, [$key]));
      }
    }
  }

  /**
   * Gets all colors for a specific global theme.
   *
   * @param string $theme_id
   *   The theme ID (e.g., 'one', 'two', etc.).
   *
   * @return array
   *   Array of colors for the theme.
   */
  public function getThemeColors($theme_id) {
    $themes = $this->getGlobalThemeColors();
    return $themes[$theme_id]['colors'] ?? [];
  }

  /**
   * Builds the color swatches shown beside a theme settings form option.
   *
   * Resolved to hex rather than left as var(--global-themes-...) in the
   * template: the token stylesheet that defines those custom properties is only
   * attached by the front-end theme, and it stops at slot-eight, so the sixth
   * palette chip (slot-nine) has no custom property to reference at all. The
   * token JSON this service reads does have it.
   *
   * @param string $setting_name
   *   The setting the option belongs to, e.g. 'global_theme'.
   * @param string $option_value
   *   The option being labelled, e.g. 'one'.
   *
   * @return array
   *   A list of ['slot' => 'one', 'hex' => '#00366b', 'token_name' =>
   *   'Blue Yale'], in display order. Empty when the option is unknown or the
   *   palette defines none of the slots it asks for.
   */
  public function buildThemeSettingSwatches($setting_name, $option_value) {
    $options = $this->themeSettingsManager->getOptions();
    $option = $options[$setting_name]['values'][$option_value] ?? NULL;
    if (!$option) {
      return [];
    }

    // A global_theme option is itself a palette, so it shows that palette's own
    // selectable slots. Every other setting's options name slots inside
    // whichever palette is currently in effect.
    $is_palette = ($setting_name === 'global_theme');
    $theme_id = $is_palette
      ? $option_value
      : ($this->themeSettingsManager->getSetting('global_theme') ?? 'one');
    $slots = $is_palette ? self::PALETTE_SWATCH_SLOTS : array_filter([
      $option['color_theme'] ?? NULL,
      $option['color_theme_2'] ?? NULL,
    ]);

    $colors = $this->getThemeColors($theme_id);
    $swatches = [];
    foreach ($slots as $slot) {
      $color = $colors['slot-' . $slot] ?? NULL;
      if (!empty($color['hex'])) {
        $swatches[] = [
          'slot' => $slot,
          'hex' => $color['hex'],
          'token_name' => $color['name'] ?? '',
        ];
      }
    }

    return $swatches;
  }

  /**
   * Maps every palette's slots to their hex values.
   *
   * Handed to the browser so the settings form can re-tint the component
   * swatches when a different palette is selected, without a round trip.
   *
   * @return array
   *   Hex values keyed by theme ID then by slot, e.g.
   *   ['one' => ['slot-one' => '#00366b', ...], ...].
   */
  public function getSlotHexMap() {
    $map = [];
    foreach ($this->getGlobalThemeColors() as $theme_id => $theme) {
      foreach ($theme['colors'] ?? [] as $slot => $color) {
        if (!empty($color['hex'])) {
          $map[$theme_id][$slot] = $color['hex'];
        }
      }
    }

    return $map;
  }

  /**
   * Maps every palette's slots to their hex values and color names.
   *
   * Like getSlotHexMap(), plus the name, so the settings form can update the
   * names shown in its dropdowns when a different palette is selected.
   *
   * @return array
   *   Keyed by theme ID then by slot, e.g.
   *   ['one' => ['slot-one' => ['hex' => '#00366b', 'name' => 'Blue Yale']]].
   */
  public function getSlotMap() {
    $map = [];
    foreach ($this->getGlobalThemeColors() as $theme_id => $theme) {
      foreach ($theme['colors'] ?? [] as $slot => $color) {
        if (!empty($color['hex'])) {
          $name = $color['name'] ?? '';
          $map[$theme_id][$slot] = [
            'hex' => $color['hex'],
            'name' => $name === 'Basic White' ? 'White' : $name,
          ];
        }
      }
    }

    return $map;
  }

  /**
   * Tells whether a token value is a 3 or 6 digit hex color.
   *
   * @param mixed $value
   *   The token value.
   *
   * @return bool
   *   TRUE for values like "#00356b" or "#fff".
   */
  protected function isHex($value): bool {
    return is_string($value) && (bool) preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim($value));
  }

  /**
   * Normalizes a token value for use as a lookup key.
   *
   * Hex values become lowercase six digit hex so "#5C546C" and "#5c546c"
   * match. HSL strings and anything else pass through unchanged.
   *
   * @param string $value
   *   The token value.
   *
   * @return string
   *   The normalized key.
   */
  protected function normalizeColorKey($value) {
    if (!$this->isHex($value)) {
      return $value;
    }
    $hex = strtolower(ltrim(trim($value), '#'));
    if (strlen($hex) === 3) {
      $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
    }
    return '#' . $hex;
  }

  /**
   * Resolves a token color value to six digit lowercase hex.
   *
   * @param string $value
   *   A hex or HSL color string.
   *
   * @return string
   *   Hex like "#00356b", or an empty string when the value is not a color.
   */
  protected function colorToHex($value) {
    if ($this->isHex($value)) {
      return $this->normalizeColorKey($value);
    }
    return $this->hslToHex($value);
  }

  /**
   * Converts HSL color string to hex.
   *
   * @param string $hsl
   *   HSL color string like "hsl(210, 100%, 21%)".
   *
   * @return string
   *   Hex color value like "#00356b".
   */
  protected function hslToHex($hsl) {
    // Parse HSL string: "hsl(210, 100%, 21%)".
    if (preg_match('/hsl\((\d+),\s*(\d+)%,\s*(\d+)%\)/', $hsl, $matches)) {
      $h = (int) $matches[1];
      $s = (int) $matches[2] / 100;
      $l = (int) $matches[3] / 100;

      // Convert HSL to RGB.
      $c = (1 - abs(2 * $l - 1)) * $s;
      $x = $c * (1 - abs(fmod(($h / 60), 2) - 1));
      $m = $l - ($c / 2);

      if ($h < 60) {
        $r = $c;
        $g = $x;
        $b = 0;
      }
      elseif ($h < 120) {
        $r = $x;
        $g = $c;
        $b = 0;
      }
      elseif ($h < 180) {
        $r = 0;
        $g = $c;
        $b = $x;
      }
      elseif ($h < 240) {
        $r = 0;
        $g = $x;
        $b = $c;
      }
      elseif ($h < 300) {
        $r = $x;
        $g = 0;
        $b = $c;
      }
      else {
        $r = $c;
        $g = 0;
        $b = $x;
      }

      $r = round(($r + $m) * 255);
      $g = round(($g + $m) * 255);
      $b = round(($b + $m) * 255);

      return sprintf('#%02x%02x%02x', $r, $g, $b);
    }

    // If parsing fails, return empty string.
    return '';
  }

  /**
   * Gets a human-readable name from a slot name.
   *
   * @param string $slot
   *   Slot name like "slot-one".
   *
   * @return string
   *   Human-readable name like "Slot One".
   */
  protected function getSlotName($slot) {
    return ucwords(str_replace('-', ' ', $slot));
  }

  /**
   * Builds color styles array for all global themes using a slot mapping.
   *
   * @param array $slot_mapping
   *   Array mapping option keys to slot identifiers
   *   (e.g., ['one' => 'one', 'two' => 'four']).
   * @param array $global_themes
   *   Array of global theme IDs.
   * @param array $slot_swaps
   *   Optional per-theme slot identifier overrides, keyed by theme ID then
   *   by original slot identifier. Used to mirror SCSS-level slot remappings
   *   (e.g., ['four' => ['five' => 'two']]).
   *
   * @return array
   *   Array of color styles keyed by global theme, then by component option.
   */
  protected function buildColorStyles(array $slot_mapping, array $global_themes, array $slot_swaps = []) {
    $all_color_styles = [];
    foreach ($global_themes as $global) {
      $all_color_styles[$global] = [];
      foreach ($slot_mapping as $option_key => $slot_identifier) {
        // Apply per-theme slot swaps to mirror SCSS slot remapping behavior.
        $effective_slot = $slot_swaps[$global][$slot_identifier] ?? $slot_identifier;
        $all_color_styles[$global][$option_key] = [
          "var(--global-themes-{$global}-colors-slot-{$effective_slot})",
        ];
      }
    }
    return $all_color_styles;
  }

  /**
   * Gets color styles for a specific entity type and bundle.
   *
   * Returns only the background color (first color) for each theme option.
   *
   * @param string|null $entity_type
   *   The entity type ID (e.g., 'block_content', 'node').
   * @param string|null $bundle
   *   The bundle name (e.g., 'quote_callout').
   *
   * @return array
   *   Array of color styles keyed by global theme, then by component option.
   *   Each option contains only the background color.
   */
  public function getColorStylesForEntity($entity_type = NULL, $bundle = NULL) {
    $global_themes = ['one', 'two', 'three', 'four', 'five', 'six', 'seven'];

    // Mirrors the SCSS-level slot-two ↔ slot-five exchange for global theme
    // 'four' (Onha). Applied to both layout sections and block content
    // components so the color picker circles match what SCSS actually renders.
    $theme_four_slot_swap = [
      'four' => [
        'two' => 'five',
        'five' => 'two',
      ],
    ];

    // Section layout mapping: one→slot-one, two→slot-four, three→slot-five,
    // four→slot-two, five→slot-nine, six→slot-three.
    //
    // Sections offered only five options for a long time -- slot-three was
    // the single palette slot they never exposed, dropped by #897 (commit
    // 1a06ebc6f) and left out when #1153 added the 'five' => slot-nine entry.
    // #1518 restored it as 'six', so sections now match the block pickers at
    // six options. This list is mirrored in several other places that must
    // move together: the form options in YSLayoutOptions, the ordering array
    // in processColorPicker() below, the per-theme blocks in the component
    // library's _yds-layout.scss (which is what actually paints the page --
    // this resolver only drives the admin swatches), that library's
    // layout-props.yml and theme-constants.js (Storybook/visreg coverage),
    // and the option-count callout in docs/color-theme.md.
    //
    // The rendered markup keeps section and block apart the same way this
    // method does: a section emits `data-section-theme`, a block emits
    // `data-component-theme`. See docs/color-theme.md, "Two colour dials, two
    // attributes" (YaleSites-Internal#1630).
    if ($entity_type === 'layout_section' && $bundle === 'ys_layout_options') {
      return $this->buildColorStyles([
        'one' => 'one',
        'two' => 'four',
        'three' => 'five',
        'four' => 'two',
        'five' => 'nine',
        'six' => 'three',
      ], $global_themes, $theme_four_slot_swap);
    }

    // Base mapping: options map directly to global slots (1:1).
    // This matches accordion, wrapped_callout, tile, and most components.
    // These are the same six slots as self::PALETTE_SWATCH_SLOTS, but stated
    // separately on purpose: that constant is a display order for the theme
    // settings swatches, and reordering it must not remap the color every
    // component renders.
    $base_mapping = [
      'one' => 'one',
      'two' => 'two',
      'three' => 'three',
      'four' => 'four',
      'five' => 'five',
      'six' => 'nine',
    ];
    $all_color_styles = $this->buildColorStyles($base_mapping, $global_themes);

    // Callout mapping: one→slot-one, two→slot-four, three→slot-five,
    // four→slot-three, five→slot-two, six→slot-nine.
    // Used by: callout, content_spotlight, content_spotlight_portrait,
    // cta_banner, grand_hero.
    if ($entity_type === 'block_content' && in_array($bundle, [
      'callout',
      'content_spotlight',
      'content_spotlight_portrait',
      'cta_banner',
      'grand_hero',
    ])) {
      $all_color_styles = $this->buildColorStyles([
        'one' => 'one',
        'two' => 'four',
        'three' => 'five',
        'four' => 'three',
        'five' => 'two',
        'six' => 'nine',
      ], $global_themes, $theme_four_slot_swap);
    }

    // Facts mapping: one→slot-one, two→slot-four, three→slot-five,
    // four→slot-two, five→slot-three, six→slot-nine.
    // Used by: facts (uses facts-and-figures-group organism).
    if ($entity_type === 'block_content' && $bundle === 'facts') {
      $all_color_styles = $this->buildColorStyles([
        'one' => 'one',
        'two' => 'four',
        'three' => 'five',
        'four' => 'two',
        'five' => 'three',
        'six' => 'nine',
      ], $global_themes, $theme_four_slot_swap);
    }

    // Quote-callout mapping: one→slot-one, two→slot-three, three→slot-five,
    // four→slot-four, five→slot-two, six→slot-nine.
    if ($entity_type === 'block_content' && $bundle === 'quote_callout') {
      $all_color_styles = $this->buildColorStyles([
        'one' => 'one',
        'two' => 'three',
        'three' => 'five',
        'four' => 'four',
        'five' => 'two',
        'six' => 'nine',
      ], $global_themes, $theme_four_slot_swap);
    }

    // Link-grid mapping adds slot-nine as the sixth selectable option.
    if ($entity_type === 'block_content' && $bundle === 'link_grid') {
      $all_color_styles = $this->buildColorStyles([
        'one' => 'one',
        'two' => 'three',
        'three' => 'five',
        'four' => 'four',
        'five' => 'two',
        'six' => 'nine',
      ], $global_themes, $theme_four_slot_swap);
    }

    // Inline-message mapping: one→slot-four, two→slot-one, three→slot-two,
    // four→slot-three, five→slot-five.
    // Maps to inline-message SCSS theme backgrounds: default uses slot-four,
    // theme two uses slot-one, theme three uses slot-two, etc.
    if ($entity_type === 'block_content' && $bundle === 'inline_message') {
      $all_color_styles = $this->buildColorStyles([
        'one' => 'four',
        'two' => 'one',
        'three' => 'two',
        'four' => 'three',
        'five' => 'five',
        'six' => 'nine',
      ], $global_themes);
    }

    // Accordion gets an explicit default (accent) in addition to the base map.
    if ($entity_type === 'block_content' && $bundle === 'accordion') {
      foreach ($global_themes as $global) {
        $all_color_styles[$global]['default'] = ["var(--color-accordion-accent)"];
      }
    }

    return $all_color_styles;
  }

  /**
   * Reorders palette options according to a desired order.
   *
   * @param array $palette_options
   *   The palette options array.
   * @param array $desired_order
   *   The desired order of keys.
   *
   * @return array
   *   Reordered palette options.
   */
  protected function reorderPaletteOptions(array $palette_options, array $desired_order) {
    $ordered_options = [];
    foreach ($desired_order as $key) {
      if (isset($palette_options[$key])) {
        $ordered_options[$key] = $palette_options[$key];
      }
    }
    // Add any remaining options that weren't in the desired order.
    foreach ($palette_options as $key => $value) {
      if (!isset($ordered_options[$key])) {
        $ordered_options[$key] = $value;
      }
    }
    return $ordered_options;
  }

  /**
   * Builds color info for a single palette option.
   *
   * @param string $option_key
   *   The option key.
   * @param string|null $background_color_var
   *   The background color CSS variable.
   * @param string|\Stringable|null $option_label
   *   The option's label. The 'default' option has no palette color to name,
   *   so its swatch shows this label instead -- e.g. "Default - White" --
   *   because editors read the swatch, not the hidden select behind it.
   *
   * @return array
   *   Color info array with css_var, hex, token_name, and token_ref.
   */
  public function buildColorInfo($option_key, $background_color_var, $option_label = NULL) {
    // Handle default option explicitly.
    if ($option_key === 'default') {
      $label = (string) ($option_label ?? '');
      return [
        'css_var' => '#ffffff',
        'hex' => '#ffffff',
        'token_name' => $label !== '' ? $label : 'Default',
        'token_ref' => $background_color_var ?: 'default',
      ];
    }

    // Fallback if no color variable.
    if (!$background_color_var || !is_scalar($background_color_var)) {
      return [
        'css_var' => '',
        'hex' => '',
        'token_name' => '',
        'token_ref' => '',
      ];
    }

    $background_color_var = (string) $background_color_var;
    $hex_value = '';
    $token_name = '';
    $token_ref = '';

    // Parse CSS variable to extract theme and slot.
    if (str_starts_with($background_color_var, 'var(') &&
        preg_match('/var\(([^)]+)\)/', $background_color_var, $matches)) {
      $css_var = $matches[1];

      if (preg_match('/--global-themes-([A-Za-z0-9_-]+)-colors-slot-([A-Za-z0-9_-]+)/', $css_var, $var_matches)) {
        $theme_num = $var_matches[1];
        $slot_identifier = $var_matches[2];

        $theme_colors = $this->getThemeColors($theme_num);
        $slot_key = "slot-{$slot_identifier}";
        if (isset($theme_colors[$slot_key])) {
          $color_data = $theme_colors[$slot_key];
          $hex_value = $color_data['hex'] ?? '';
          $token_name = $color_data['name'] ?? '';
          $token_ref = $color_data['token'] ?? '';
        }
      }
    }

    return [
      'css_var' => $background_color_var,
      'hex' => $hex_value,
      'token_name' => $token_name,
      'token_ref' => $token_ref,
    ];
  }

  /**
   * Process callback to add the color picker palette UI.
   *
   * @param array $element
   *   The form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array $complete_form
   *   The complete form.
   * @param string|null $entity_type
   *   Optional entity type for custom color mappings.
   * @param string|null $bundle
   *   Optional bundle for custom color mappings.
   *
   * @return array
   *   The processed form element.
   */
  public function processColorPicker(
    array &$element,
    FormStateInterface $form_state,
    array &$complete_form,
    $entity_type = NULL,
    $bundle = NULL,
  ) {
    $global_theme = $this->themeSettingsManager->getSetting('global_theme') ?? 'one';
    $selected_value = $element['#default_value'] ?? 'one';
    $palette_options = $element['#options'] ?? [];
    unset($palette_options['_none']);

    $all_color_styles = $this->getColorStylesForEntity($entity_type, $bundle);
    $color_styles = $all_color_styles[$global_theme] ?? $all_color_styles['one'] ?? [];

    $is_section_layout = ($entity_type === 'layout_section' && $bundle === 'ys_layout_options');
    // Match YSLayoutOptions theme select: default + one–six. Also passed
    // through as '#palette_order' below, so it is declared once here rather
    // than repeated.
    $palette_order = $is_section_layout ? ['default', 'one', 'two', 'three', 'four', 'five', 'six'] : NULL;
    if ($is_section_layout) {
      $palette_options = $this->reorderPaletteOptions($palette_options, $palette_order);
      $element['#options'] = $palette_options;
    }

    // Hide the select element visually and from keyboard and screen reader
    // users: the swatches (or the section dropdown) are the control, and the
    // select only carries the submitted value.
    $element['#attributes']['class'][] = 'palette-select-hidden';
    $element['#attributes']['style'] = 'position: absolute; opacity: 0; pointer-events: none; width: 0; height: 0; overflow: hidden;';
    $element['#attributes']['tabindex'] = '-1';
    $element['#attributes']['aria-hidden'] = 'true';

    // Build color information for each palette option.
    $color_info = [];
    foreach ($palette_options as $option_key => $option_label) {
      $background_color_var = $color_styles[$option_key][0] ?? NULL;
      $color_info[$option_key] = $this->buildColorInfo($option_key, $background_color_var, $option_label);
    }

    $palette_render = [
      '#theme' => 'component_color_picker',
      // Section themes fit a 450px settings panel as a dropdown; block-level
      // pickers keep the swatch row.
      '#display' => $is_section_layout ? 'dropdown' : 'swatches',
      '#group_label' => $element['#title'] ?? NULL,
      '#palette_options' => $palette_options,
      '#palette_order' => $palette_order,
      '#global_theme' => $global_theme,
      '#selected_value' => (string) $selected_value,
      '#color_info' => $color_info,
    ];

    $element['#prefix'] = '<div class="component-color-picker-wrapper" style="position: relative;">';
    $element['#suffix'] = $this->renderer->render($palette_render) . '</div>';
    $element['#attached']['library'][] = 'ys_themes/component_color_picker';

    return $element;
  }

}
