<?php

namespace Drupal\ys_themes\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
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
        $options = [];
        foreach ($settingDetail['values'] as $key => $value) {
          $options[$key] = $value['label'];
        }
        $form['global_settings'][$sectionKey][$settingName] = [
          '#type' => 'radios',
          '#title' => $this->t(
            '@setting_name',
            ['@setting_name' => $settingDetail['name']]
          ),
          '#options' => $options,
          '#default_value' => $this->themeSettingsManager->getSetting($settingName) ?: $settingDetail['default'],
          '#attributes' => [
            'class' => [
              'ys-themes--setting',
            ],
            'data-prop-type' => $settingDetail['prop_type'],
            'data-selector' => $settingDetail['selector'],
          ],
        ];
      }
    }

    $form['#attached']['library'][] = 'ys_themes/levers';
    $form['#attached']['library'][] = 'ys_themes/theme_settings_sections';
    // Every palette's colors, so selecting one can re-tint the swatches of the
    // settings that follow it without a round trip.
    $form['#attached']['drupalSettings']['ysThemes']['paletteColors'] = $this->colorTokenResolver->getSlotHexMap();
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
      $swatches = $this->colorTokenResolver->buildThemeSettingSwatches($settingName, $value);
      // A palette is named by its label; the other settings are a bare
      // ordinal ("One"), so they are named by their color(s).
      $names = array_filter(array_column($swatches, 'token_name'));
      $rows[] = [
        'setting' => $settingName,
        'name' => $detail['name'],
        'value' => ($settingName === 'global_theme' || !$names)
          ? ($detail['values'][$value]['label'] ?? $value)
          : implode(', ', $names),
        'swatches' => $swatches,
        'follows_palette' => $settingName !== 'global_theme',
      ];
    }
    return $rows;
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
   */
  public function __construct(ConfigFactoryInterface $config_factory, TypedConfigManagerInterface $typed_config_manager, ThemeSettingsManager $theme_settings_manager, ColorTokenResolver $color_token_resolver) {
    parent::__construct($config_factory, $typed_config_manager);
    $this->themeSettingsManager = $theme_settings_manager;
    $this->colorTokenResolver = $color_token_resolver;
  }

}
