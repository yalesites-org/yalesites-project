<?php

namespace Drupal\Tests\ys_themes\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Render\Element;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Url;
use Drupal\Tests\ys_core\Kernel\YsKernelTestBase;
use Drupal\ys_themes\Form\ThemesSettingsForm;
use Drupal\ys_themes\ThemeSettingsManager;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Kernel tests for the ThemesSettingsForm config form.
 *
 * @coversDefaultClass \Drupal\ys_themes\Form\ThemesSettingsForm
 * @group ys_themes
 * @group yalesites
 */
class ThemesSettingsFormTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'formdazzle',
    'ys_themes',
  ];

  /**
   * {@inheritdoc}
   *
   * Ys_themes.theme_settings ships without a schema file, so strict schema
   * checking is disabled here; logged as a GAP.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * The form under test.
   *
   * @var \Drupal\ys_themes\Form\ThemesSettingsForm
   */
  protected $form;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ys_themes']);
    $this->form = ThemesSettingsForm::create($this->container);
  }

  /**
   * GetFormId() returns the expected form ID.
   *
   * @covers ::getFormId
   */
  public function testGetFormId(): void {
    $this->assertSame('ys_themes_settings_form', $this->form->getFormId());
  }

  /**
   * GetEditableConfigNames() declares the single settings config object.
   *
   * @covers ::getEditableConfigNames
   */
  public function testGetEditableConfigNames(): void {
    $reflection = new \ReflectionMethod($this->form, 'getEditableConfigNames');
    $reflection->setAccessible(TRUE);
    $this->assertSame(['ys_themes.theme_settings'], $reflection->invoke($this->form));
  }

  /**
   * Tests build form populates radios from settings and config.
   *
   * BuildForm() builds one radios element per theme setting, with options
   * and attributes taken from ThemeSettingsManager::THEME_SETTINGS, and a
   * default value taken from saved config (not just each setting's own
   * hardcoded default -- proven here by saving a non-default value first).
   *
   * @covers ::buildForm
   */
  public function testBuildFormPopulatesRadiosFromSettingsAndConfig(): void {
    $this->config('ys_themes.theme_settings')->set('global_theme', 'three')->save();

    $form_state = new FormState();
    $form = $this->form->buildForm([], $form_state);

    $global_theme = $form['global_settings']['palette']['global_theme'];
    $this->assertSame('radios', $global_theme['#type']);
    $this->assertSame([
      'one' => 'Old Blues',
      'two' => 'New Haven Green',
      'three' => 'Shoreline Summer',
      'four' => 'Onha',
      'five' => 'It’s Your Yale',
      'six' => 'AI',
      'seven' => 'Whitney Humanities Center',
    ], $global_theme['#options']);
    $this->assertSame('three', $global_theme['#default_value']);
    $this->assertSame('element', $global_theme['#attributes']['data-prop-type']);
    $this->assertSame('[data-global-theme]', $global_theme['#attributes']['data-selector']);
    $this->assertContains('ys-themes--setting', $global_theme['#attributes']['class']);

    // Every setting from THEME_SETTINGS appears exactly once, inside a section.
    $this->assertEqualsCanonicalizing(
      array_keys(ThemeSettingsManager::THEME_SETTINGS),
      $this->settingKeys($form)
    );

    // The generic "Save configuration" submit action is present.
    $this->assertArrayHasKey('actions', $form);
  }

  /**
   * Makes a request the current one, with a session so teardown can pop it.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request to push.
   */
  protected function pushRequest(Request $request): void {
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * The setting names found in the form's sections.
   *
   * @param array $form
   *   The built form.
   *
   * @return string[]
   *   Every radios element's key, across all sections.
   */
  protected function settingKeys(array $form): array {
    $keys = [];
    foreach (Element::children($form['global_settings']) as $section) {
      foreach (Element::children($form['global_settings'][$section]) as $setting) {
        $keys[] = $setting;
      }
    }
    return $keys;
  }

  /**
   * The form has the five named sections, in order, with the right settings.
   *
   * @covers ::buildForm
   */
  public function testBuildFormGroupsSettingsIntoFiveSections(): void {
    $form = $this->form->buildForm([], new FormState());

    $sections = Element::children($form['global_settings']);
    $this->assertSame(['palette', 'header', 'buttons', 'navigation', 'footer'], $sections);

    $titles = array_map(
      fn(string $key) => (string) $form['global_settings'][$key]['#title']['#title'],
      $sections
    );
    $this->assertSame(
      ['Color palette', 'Header', 'Buttons', 'Content collection navigation', 'Footer'],
      $titles
    );

    $this->assertSame(['global_theme'], Element::children($form['global_settings']['palette']));
    $this->assertSame(['header_theme', 'header_accent'], Element::children($form['global_settings']['header']));
    $this->assertSame(['button_theme'], Element::children($form['global_settings']['buttons']));
    $this->assertSame(['book_navigation'], Element::children($form['global_settings']['navigation']));
    $this->assertSame(['footer_theme', 'footer_accent'], Element::children($form['global_settings']['footer']));
    $this->assertCount(7, $this->settingKeys($form));
  }

  /**
   * Every option of every setting is still offered.
   *
   * @covers ::buildForm
   */
  public function testBuildFormKeepsEveryOption(): void {
    $form = $this->form->buildForm([], new FormState());
    foreach (Element::children($form['global_settings']) as $section) {
      foreach (Element::children($form['global_settings'][$section]) as $setting) {
        $expected = array_map(
          fn(array $value) => $value['label'],
          ThemeSettingsManager::THEME_SETTINGS[$setting]['values']
        );
        $this->assertSame($expected, $form['global_settings'][$section][$setting]['#options'], $setting);
      }
    }
  }

  /**
   * A closed section carries a summary of the colors currently chosen in it.
   *
   * @covers ::buildForm
   */
  public function testSectionTitleSummarisesCurrentColors(): void {
    $this->config('ys_themes.theme_settings')
      ->set('global_theme', 'three')
      ->set('footer_theme', 'two')
      ->save();

    $form = $this->form->buildForm([], new FormState());

    $palette = $form['global_settings']['palette']['#title']['#summary'];
    $this->assertCount(1, $palette);
    $this->assertSame('global_theme', $palette[0]['setting']);
    $this->assertSame('Shoreline Summer', $palette[0]['value']);
    $this->assertNotEmpty($palette[0]['swatches']);

    $footer = $form['global_settings']['footer']['#title']['#summary'];
    $this->assertSame(['footer_theme', 'footer_accent'], array_column($footer, 'setting'));
    $this->assertNotEmpty($footer[0]['swatches']);
    $this->assertNotSame('', $footer[0]['value']);
  }

  /**
   * The section title template renders the name, each color name and swatch.
   */
  public function testSectionTitleTemplateRendersSummary(): void {
    $form = $this->form->buildForm([], new FormState());
    $html = (string) $this->container->get('renderer')->renderInIsolation($form['global_settings']['palette']['#title']);

    $this->assertStringContainsString('Color palette', $html);
    $this->assertStringContainsString('Old Blues', $html);
    $this->assertStringContainsString('data-summary-setting="global_theme"', $html);
    $this->assertStringContainsString('style="background: #', $html);
  }

  /**
   * On the full admin page every section starts open, in the page layout.
   *
   * @covers ::buildForm
   */
  public function testFullPageSectionsStartOpen(): void {
    $this->pushRequest(Request::create('/admin/yalesites/themes'));
    $form = $this->form->buildForm([], new FormState());

    foreach (Element::children($form['global_settings']) as $section) {
      $this->assertTrue($form['global_settings'][$section]['#open'], $section);
    }
    $this->assertContains('ys-themes-sections--page', $form['global_settings']['#attributes']['class']);
    $this->assertNotContains('ys-themes-sections--panel', $form['global_settings']['#attributes']['class']);
  }

  /**
   * In the side panel every section starts closed, in the panel layout.
   *
   * @covers ::buildForm
   */
  public function testSidePanelSectionsStartClosed(): void {
    $this->pushRequest(Request::create('/admin/yalesites/themes', 'GET', ['_wrapper_format' => 'drupal_dialog.off_canvas']));
    $form = $this->form->buildForm([], new FormState());

    foreach (Element::children($form['global_settings']) as $section) {
      $this->assertFalse($form['global_settings'][$section]['#open'], $section);
    }
    $this->assertContains('ys-themes-sections--panel', $form['global_settings']['#attributes']['class']);
    $this->assertNotContains('ys-themes-sections--page', $form['global_settings']['#attributes']['class']);
  }

  /**
   * Tests build form falls back to setting default when config value missing.
   *
   * BuildForm() falls back to each setting's own declared default (not
   * config's NULL) when config has no saved value for it.
   *
   * @covers ::buildForm
   */
  public function testBuildFormFallsBackToSettingDefaultWhenConfigValueMissing(): void {
    $this->config('ys_themes.theme_settings')->clear('global_theme')->save();

    $form_state = new FormState();
    $form = $this->form->buildForm([], $form_state);

    $this->assertSame('one', $form['global_settings']['palette']['global_theme']['#default_value']);
  }

  /**
   * Tests submit form saves all settings and redirects to current.
   *
   * SubmitForm() saves every submitted setting to config and redirects to
   * the current page.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormSavesAllSettingsAndRedirectsToCurrent(): void {
    $this->form->setMessenger($this->createMock(MessengerInterface::class));

    $form_state = new FormState();
    foreach (array_keys(ThemeSettingsManager::THEME_SETTINGS) as $setting_name) {
      $form_state->setValue($setting_name, 'two');
    }

    $form = [];
    $this->form->submitForm($form, $form_state);

    $config = $this->config('ys_themes.theme_settings');
    foreach (array_keys(ThemeSettingsManager::THEME_SETTINGS) as $setting_name) {
      $this->assertSame('two', $config->get($setting_name));
    }

    $redirect = $form_state->getRedirect();
    $this->assertInstanceOf(Url::class, $redirect);
    $this->assertSame('<current>', $redirect->getRouteName());
  }

  /**
   * The form hands the browser every palette's colors and its cache tag.
   *
   * The browser re-tints the palette-following swatches from this payload when
   * a different palette is picked; without it the chips would keep showing the
   * saved palette's colors while the page previews another one. The cache tag
   * is what keeps a cached render of the form from showing the old palette's
   * chips after a save.
   *
   * @covers ::buildForm
   */
  public function testBuildFormAttachesPaletteColorsAndTheConfigCacheTag(): void {
    $form = $this->form->buildForm([], new FormState());

    $this->assertContains('ys_themes/levers', $form['#attached']['library']);
    $this->assertContains('config:ys_themes.theme_settings', $form['#cache']['tags']);

    $palette_colors = $form['#attached']['drupalSettings']['ysThemes']['paletteColors'] ?? [];
    $this->assertNotEmpty($palette_colors, 'The palette color map reached drupalSettings.');
    foreach ($palette_colors as $slots) {
      foreach ($slots as $slot => $hex) {
        $this->assertMatchesRegularExpression('/^slot-[a-z]+$/', $slot);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $hex);
      }
    }
  }

  /**
   * Only the component settings' swatches are flagged to follow the palette.
   *
   * That flag is the sole thing stopping levers.js from re-tinting the palette
   * radios into seven identical rows when a palette is picked, and a typo in it
   * would fail silently, so it is pinned here rather than left to the browser.
   */
  public function testSwatchesFollowPaletteOnlyForTheComponentSettings(): void {
    $variables = [
      'name' => 'global_theme',
      'element' => [
        '#return_value' => 'one',
        '#formdazzle' => ['form_id' => 'ys_themes_settings_form'],
      ],
    ];
    ys_themes_preprocess_form_element($variables);
    $this->assertFalse($variables['label']['#context']['swatches_follow_palette']);
    $this->assertNotEmpty($variables['label']['#context']['swatches']);

    $variables['name'] = 'header_theme';
    ys_themes_preprocess_form_element($variables);
    $this->assertTrue($variables['label']['#context']['swatches_follow_palette']);
    $this->assertNotEmpty($variables['label']['#context']['swatches']);
  }

  /**
   * A form element from any other form is left alone.
   */
  public function testPreprocessIgnoresElementsFromOtherForms(): void {
    $variables = [
      'name' => 'global_theme',
      'element' => [
        '#return_value' => 'one',
        '#formdazzle' => ['form_id' => 'some_other_form'],
      ],
    ];
    ys_themes_preprocess_form_element($variables);
    $this->assertArrayNotHasKey('label', $variables);
  }

}
