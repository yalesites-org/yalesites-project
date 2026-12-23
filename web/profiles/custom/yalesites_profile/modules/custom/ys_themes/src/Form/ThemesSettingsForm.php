<?php

namespace Drupal\ys_themes\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\ys_themes\ColorTokenResolver;
use Drupal\ys_themes\ThemeSettingsManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * YaleSites themes settings form.
 *
 * @package Drupal\ys_themes\Form
 */
class ThemesSettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ys_themes_settings_form';
  }

  /**
   * Themes Settings Manager.
   *
   * @var \Drupal\ys_themes\Service\ThemeSettingsManager
   */
  protected $themeSettingsManager;

  /**
   * Color Token Resolver.
   *
   * @var \Drupal\ys_themes\ColorTokenResolver
   */
  protected $colorTokenResolver;

  /**
   * The form's sections, in display order, with the settings each one holds.
   *
   * Every setting in ThemeSettingsManager::THEME_SETTINGS belongs to exactly
   * one section.
   */
  const SECTIONS = [
    'palette' => [
      'title' => 'Color palette',
      'settings' => ['global_theme'],
    ],
    'header' => [
      'title' => 'Header',
      'settings' => ['header_theme', 'header_accent'],
    ],
    'buttons' => [
      'title' => 'Buttons',
      'settings' => ['button_theme'],
    ],
    'navigation' => [
      'title' => 'Content collection navigation',
      'settings' => ['book_navigation'],
    ],
    'footer' => [
      'title' => 'Footer',
      'settings' => ['footer_theme', 'footer_accent'],
    ],
  ];

  /**
   * Help text under each setting's name, from the design handoff.
   */
  const HELP_TEXT = [
    'global_theme' => 'The set of colors the rest of these settings can use',
    'header_theme' => 'The background at the top of every page',
    'header_accent' => 'The line under the header',
    'button_theme' => 'The color of buttons across the site',
    'book_navigation' => 'The lines in the menu that links the pages of a content collection',
    'footer_theme' => 'The background at the bottom of every page',
    'footer_accent' => 'The line above the footer',
  ];

  /**
   * Header and footer theme options, by option value.
   *
   * These backgrounds are fixed in the component library and do not follow
   * the palette, so they are named here and not read from the palette's own
   * (near black) slot.
   */
  const FIXED_THEME_COLORS = [
    'one' => ['name' => 'White', 'hex' => '#ffffff'],
    'two' => ['name' => 'Gray 800', 'hex' => '#222222'],
    'three' => ['name' => 'Blue Yale', 'hex' => '#00356b'],
  ];

  /**
   * The settings whose dropdown splits into two groups, and the group labels.
   *
   * The first PALETTE_GROUP_SIZE options come from the palette; the rest are
   * the same in every palette.
   */
  const GROUPED_SETTINGS = ['button_theme', 'header_accent', 'footer_accent'];
  const PALETTE_GROUP_SIZE = 5;

  /**
   * The renderer.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * Settings configuration form.
   *
   * @param array $form
   *   Form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   *
   * @return array
   *   Form array to render.
   */
  public function buildForm(array $form, FormStateInterface $form_state) {

    $allSettings = $this->themeSettingsManager->getOptions();

    $form = parent::buildForm($form, $form_state);

    $form['global_settings'] = [
      '#type' => 'fieldset',
      '#attributes' => [
        'class' => [
          'ys-themes--global-settings',
        ],
      ],
    ];

    $isPanel = $this->isOffCanvas();
    $form['global_settings']['#attributes']['class'][] = 'ys-themes-sections';
    $form['global_settings']['#attributes']['class'][] = $isPanel ? 'ys-themes-sections--panel' : 'ys-themes-sections--page';

    foreach (self::SECTIONS as $sectionKey => $section) {
      $sectionSettings = array_intersect($section['settings'], array_keys($allSettings));
      $form['global_settings'][$sectionKey] = [
        '#type' => 'details',
        // The side panel starts closed and the full page starts open.
        '#open' => !$isPanel,
        '#title' => [
          '#theme' => 'ys_themes_section_title',
          '#title' => $this->t('@section_title', ['@section_title' => $section['title']]),
          '#summary' => $this->buildSectionSummary($sectionSettings, $allSettings),
        ],
        '#attributes' => [
          'class' => ['ys-themes-section'],
          'data-section' => $sectionKey,
        ],
      ];

      foreach ($sectionSettings as $settingName) {
        $settingDetail = $allSettings[$settingName];
        $optionInfo = $this->buildOptionInfo($settingName, $settingDetail);
        $options = [];
        foreach ($optionInfo as $key => $info) {
          $options[$key] = $info['label'];
        }
        $form['global_settings'][$sectionKey][$settingName] = [
          // A native select carries the value; the shared dropdown, added in
          // the process callback, is the control people use.
          '#type' => 'select',
          '#title' => $this->t(
            '@setting_name',
            ['@setting_name' => $settingDetail['name']]
          ),
          '#description' => $this->t('@help', ['@help' => self::HELP_TEXT[$settingName] ?? '']),
          '#options' => $options,
          '#default_value' => $this->themeSettingsManager->getSetting($settingName) ?: $settingDetail['default'],
          '#attributes' => [
            'class' => [
              'ys-themes--setting',
              'palette-select-hidden',
            ],
            'data-prop-type' => $settingDetail['prop_type'],
            'data-selector' => $settingDetail['selector'],
            'tabindex' => '-1',
            'aria-hidden' => 'true',
            'style' => 'position: absolute; opacity: 0; pointer-events: none; width: 0; height: 0; overflow: hidden;',
          ],
          '#option_info' => $optionInfo,
          '#palette_groups' => $this->buildPaletteGroups($settingName, array_keys($options)),
          '#process' => [[$this, 'processDropdown']],
        ];
      }
    }

    $form['#attached']['library'][] = 'ys_themes/levers';
    $form['#attached']['library'][] = 'ys_themes/theme_settings_sections';
    $form['#attached']['library'][] = 'ys_themes/component_color_picker';
    // Every palette's colors, so selecting one can re-tint the swatches of the
    // settings that follow it without a round trip.
    $form['#attached']['drupalSettings']['ysThemes']['paletteColors'] = $this->colorTokenResolver->getSlotHexMap();
    // The same, with each color's name, for the names and hex codes shown in
    // the dropdowns.
    $form['#attached']['drupalSettings']['ysThemes']['paletteSlots'] = $this->colorTokenResolver->getSlotMap();
    // The swatches of every setting but global_theme are resolved against the
    // saved palette, so a cached render of this form goes stale when it
    // changes.
    $form['#cache']['tags'][] = 'config:ys_themes.theme_settings';

    return $form;
  }

  /**
   * Whether the form is being shown in the side panel (off-canvas dialog).
   *
   * @return bool
   *   TRUE in the side panel, FALSE on the full admin page.
   */
  protected function isOffCanvas(): bool {
    $format = (string) $this->getRequest()->query->get('_wrapper_format', '');
    return str_starts_with($format, 'drupal_dialog.off_canvas');
  }

  /**
   * Builds the always-visible summary of a section's current colors.
   *
   * @param string[] $settingNames
   *   The settings in the section.
   * @param array $allSettings
   *   The theme settings, as returned by ThemeSettingsManager::getOptions().
   *
   * @return array
   *   One row per setting: its name, the selected option's label, and the
   *   option's swatches (each with 'slot', 'hex' and 'token_name').
   */
  protected function buildSectionSummary(array $settingNames, array $allSettings): array {
    $rows = [];
    foreach ($settingNames as $settingName) {
      $detail = $allSettings[$settingName];
      $value = $this->themeSettingsManager->getSetting($settingName) ?: $detail['default'];
      $info = $this->buildOptionInfo($settingName, $detail)[$value] ?? NULL;
      $swatches = $info['swatches'] ?? [];
      $rows[] = [
        'setting' => $settingName,
        'name' => $detail['name'],
        'value' => $info['name'] ?? ($detail['values'][$value]['label'] ?? $value),
        'swatches' => $swatches,
        // A fixed color (the header and footer themes) keeps its swatch when
        // a different palette is previewed.
        'follows_palette' => !empty($info['slot']),
      ];
    }
    return $rows;
  }

  /**
   * Describes every option of a setting for the dropdown.
   *
   * @param string $settingName
   *   The setting, e.g. 'header_accent'.
   * @param array $detail
   *   The setting, as returned by ThemeSettingsManager::getOptions().
   *
   * @return array
   *   Keyed by option value: 'label' (the select option's text, "Name - #hex"
   *   or a palette's name), 'name', 'hex' (a single color; empty for a
   *   palette), 'slot' (the palette slot a color is read from, when it
   *   follows the selected palette), and 'swatches' (each 'slot', 'hex',
   *   'token_name', for the summary and for a palette's strip).
   */
  protected function buildOptionInfo(string $settingName, array $detail): array {
    $info = [];
    $palette = $this->themeSettingsManager->getSetting('global_theme') ?: 'one';
    $colors = $this->colorTokenResolver->getThemeColors($palette);
    foreach ($detail['values'] as $key => $value) {
      if ($settingName === 'global_theme') {
        $swatches = $this->colorTokenResolver->buildThemeSettingSwatches($settingName, $key);
        $info[$key] = [
          'label' => $value['label'],
          'name' => $value['label'],
          'hex' => '',
          'slot' => '',
          'swatches' => $swatches,
        ];
        continue;
      }
      if (in_array($settingName, ['header_theme', 'footer_theme'], TRUE) && isset(self::FIXED_THEME_COLORS[$key])) {
        $fixed = self::FIXED_THEME_COLORS[$key];
        $info[$key] = [
          'label' => $fixed['name'] . ' - ' . $fixed['hex'],
          'name' => $fixed['name'],
          'hex' => $fixed['hex'],
          'slot' => '',
          'swatches' => [['slot' => '', 'hex' => $fixed['hex'], 'token_name' => $fixed['name']]],
        ];
        continue;
      }
      $slot = $value['color_theme'] ?? $key;
      $color = $colors['slot-' . $slot] ?? [];
      $name = $this->displayColorName($color['name'] ?? '') ?: $value['label'];
      $hex = $color['hex'] ?? '';
      $info[$key] = [
        'label' => $hex ? $name . ' - ' . $hex : $name,
        'name' => $name,
        'hex' => $hex,
        'slot' => $slot,
        'swatches' => $hex ? [['slot' => $slot, 'hex' => $hex, 'token_name' => $name]] : [],
      ];
    }
    return $info;
  }

  /**
   * The name shown for a color token.
   *
   * The color tokens call white "Basic White"; the design shows "White".
   *
   * @param string $name
   *   The token's name.
   *
   * @return string
   *   The name to show.
   */
  protected function displayColorName(string $name): string {
    return $name === 'Basic White' ? 'White' : $name;
  }

  /**
   * The dropdown's group headings for a setting, or none.
   *
   * @param string $settingName
   *   The setting.
   * @param string[] $keys
   *   The setting's option values, in order.
   *
   * @return array
   *   A list of ['label' => ..., 'keys' => [...]], or an empty array for a
   *   setting whose list needs no headings.
   */
  protected function buildPaletteGroups(string $settingName, array $keys): array {
    if (!in_array($settingName, self::GROUPED_SETTINGS, TRUE)) {
      return [];
    }
    return [
      ['label' => (string) $this->t('From your palette'), 'keys' => array_slice($keys, 0, self::PALETTE_GROUP_SIZE)],
      ['label' => (string) $this->t('Same in every palette'), 'keys' => array_slice($keys, self::PALETTE_GROUP_SIZE)],
    ];
  }

  /**
   * Process callback: shows the shared dropdown beside the hidden select.
   */
  public function processDropdown(array &$element, FormStateInterface $form_state, array &$complete_form) {
    $optionInfo = $element['#option_info'] ?? [];
    $groups = $element['#palette_groups'] ?? [];
    unset($element['#option_info'], $element['#palette_groups']);

    $colorInfo = [];
    foreach ($optionInfo as $key => $info) {
      $colorInfo[$key] = [
        'css_var' => '',
        'hex' => $info['hex'],
        'token_name' => $info['name'],
        'token_ref' => '',
        'slot' => $info['slot'],
        'swatches' => $info['hex'] ? [] : $info['swatches'],
      ];
    }
    $selected = (string) ($element['#default_value'] ?? array_key_first($element['#options']));
    $render = [
      '#theme' => 'component_color_picker',
      '#display' => 'dropdown',
      '#group_label' => $element['#title'] ?? NULL,
      '#palette_options' => array_map('strval', $element['#options']),
      '#palette_groups' => $groups,
      '#selected_value' => $selected,
      '#color_info' => $colorInfo,
    ];
    $element['#prefix'] = '<div class="component-color-picker-wrapper" style="position: relative;">';
    $element['#suffix'] = $this->renderer->render($render) . '</div>';
    return $element;
  }

  /**
   * Submit form action.
   *
   * @param array $form
   *   Form array.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $allSettings = $this->themeSettingsManager->getOptions();
    foreach ($allSettings as $settingName => $settingDetail) {
      $this->themeSettingsManager->setSetting($settingName, $form_state->getValue($settingName));
    }
    $form_state->setRedirect('<current>');
    return parent::submitForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return [
      'ys_themes.theme_settings',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('ys_themes.theme_settings_manager'),
      $container->get('ys_themes.color_token_resolver'),
      $container->get('renderer'),
    );
  }

  /**
   * Constructs the object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The factory for configuration objects.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager, which ConfigFormBase has required since 10.2.
   * @param \Drupal\ys_themes\ThemeSettingsManager $theme_settings_manager
   *   The Theme Settings Manager.
   * @param \Drupal\ys_themes\ColorTokenResolver $color_token_resolver
   *   The Color Token Resolver.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer.
   */
  public function __construct(ConfigFactoryInterface $config_factory, TypedConfigManagerInterface $typed_config_manager, ThemeSettingsManager $theme_settings_manager, ColorTokenResolver $color_token_resolver, RendererInterface $renderer) {
    parent::__construct($config_factory, $typed_config_manager);
    $this->themeSettingsManager = $theme_settings_manager;
    $this->colorTokenResolver = $color_token_resolver;
    $this->renderer = $renderer;
  }

}
