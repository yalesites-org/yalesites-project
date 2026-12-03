<?php

declare(strict_types=1);

namespace Drupal\ys_layouts;

use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\layout_builder_restrictions\Plugin\LayoutBuilderRestrictionManager;

/**
 * Enforces Layout Builder's per-region block rules when a block is added.
 *
 * Which blocks a region accepts (for example, no Accordion, Reference Card or
 * Tabs in the narrow column of a 70/30 section) is configured per display
 * through layout_builder_restrictions. That module applies the rules in two
 * places only: while building the "Add block" picker's list, and when a placed
 * block is moved. It never checks layout_builder.add_block itself, so opening
 * that address with a refused block and region placed the block anyway.
 *
 * This runs the same restriction plugins over the one block being added, with
 * the context the picker passes them (section storage, delta, region), so the
 * add form refuses exactly the blocks the picker leaves out. It deliberately
 * applies only the restriction plugins and not every block filter the picker
 * goes through: those other filters hide blocks for reasons unrelated to the
 * region, and some of those blocks are legitimately added through other entry
 * points such as the Views wizard.
 *
 * Only adding is checked. A block already in a region it would now be refused
 * from, such as an Accordion placed in a narrow column before this check
 * existed, stays where it is and can still be configured.
 *
 * @see \Drupal\layout_builder_restrictions\Controller\MoveBlockController
 * @see \Drupal\layout_builder_browser\Controller\BrowserController::browse()
 */
class BlockRegionRestriction {

  use StringTranslationTrait;

  /**
   * Form state key holding the reason a block was refused.
   */
  protected const REFUSAL_KEY = ['ys_layouts', 'region_restriction'];

  /**
   * Constructs a BlockRegionRestriction.
   *
   * @param \Drupal\Core\Block\BlockManagerInterface $blockManager
   *   The block plugin manager.
   * @param \Drupal\layout_builder_restrictions\Plugin\LayoutBuilderRestrictionManager|null $restrictionManager
   *   The restriction plugin manager, or NULL when layout_builder_restrictions
   *   is not installed, in which case there are no rules to enforce.
   */
  public function __construct(
    protected BlockManagerInterface $blockManager,
    protected ?LayoutBuilderRestrictionManager $restrictionManager = NULL,
  ) {}

  /**
   * Whether a block may be added to a region of a section.
   *
   * @param \Drupal\layout_builder\SectionStorageInterface $section_storage
   *   The section storage.
   * @param int $delta
   *   The delta of the section.
   * @param string $region
   *   The region the block would be added to.
   * @param string $plugin_id
   *   The block plugin ID, such as inline_block:accordion or
   *   block_content:{uuid}.
   *
   * @return bool
   *   FALSE when an enabled restriction plugin refuses the block in that
   *   region, TRUE otherwise.
   */
  public function allows(SectionStorageInterface $section_storage, int $delta, string $region, string $plugin_id): bool {
    if ($this->restrictionManager === NULL) {
      return TRUE;
    }
    $definition = $this->blockManager->getDefinition($plugin_id, FALSE);
    if ($definition === NULL) {
      // Nothing to restrict; core reports an unknown plugin on its own.
      return TRUE;
    }

    $definitions = [$plugin_id => $definition];
    $context = [
      'section_storage' => $section_storage,
      'delta' => $delta,
      'region' => $region,
    ];
    foreach (array_keys($this->restrictionManager->getSortedPlugins()) as $id) {
      $definitions = $this->restrictionManager->createInstance($id)
        ->alterBlockDefinitions($definitions, $context);
    }
    return isset($definitions[$plugin_id]);
  }

  /**
   * Locks the add-block form when its block is refused in its region.
   *
   * Every visible element, including the Add block button, is hidden and
   * replaced by an error and a link back to the layout. Hiding the button
   * stops an HTTP submission, since Drupal never treats an inaccessible
   * button as the one pressed; the form-level validator stops anything else
   * that reaches the submit handler, such as a programmatic submission.
   *
   * @param array $form
   *   The layout_builder_add_block form, altered by reference.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return bool
   *   TRUE when the form was locked, so the caller can skip its other
   *   alterations of a form nobody can use.
   */
  public function restrictAddBlockForm(array &$form, FormStateInterface $form_state): bool {
    // AddBlockForm::buildForm($form, $form_state, $section_storage, $delta,
    // $region, $plugin_id), whether reached by the route or by getForm().
    $args = ($form_state->getBuildInfo()['args'] ?? []) + array_fill(0, 4, NULL);
    [$section_storage, $delta, $region, $plugin_id] = $args;
    if (!$section_storage instanceof SectionStorageInterface || !is_numeric($delta) || !is_string($region) || !is_string($plugin_id)) {
      return FALSE;
    }
    if ($this->allows($section_storage, (int) $delta, $region, $plugin_id)) {
      return FALSE;
    }

    $definition = $this->blockManager->getDefinition($plugin_id);
    $block = $definition['admin_label'] ?? $plugin_id;
    $message = $this->t('@block is not available in this column, so it cannot be added here. Go back to the layout and choose from the blocks listed under Add block in this column.', [
      '@block' => $block,
    ]);
    $form_state->set(self::REFUSAL_KEY, $message);

    foreach (Element::children($form) as $key) {
      // Keep the hidden form_id, form_build_id and form_token, so the form
      // still processes as itself and its validator still runs.
      if (!in_array($form[$key]['#type'] ?? NULL, ['hidden', 'token', 'value'], TRUE)) {
        $form[$key]['#access'] = FALSE;
      }
    }

    $form['#title'] = $this->t('@block cannot be added here', ['@block' => $block]);
    $form['ys_layouts_region_restriction'] = [
      '#type' => 'container',
      '#weight' => -100,
      'message' => [
        '#theme' => 'status_messages',
        '#message_list' => ['error' => [$message]],
        '#status_headings' => ['error' => $this->t('Error message')],
      ],
      'back' => [
        '#type' => 'link',
        '#title' => $this->t('Back to the layout'),
        '#url' => $section_storage->getLayoutBuilderUrl(),
        '#attributes' => ['class' => ['button']],
      ],
    ];
    $form['#validate'][] = [static::class, 'validateRefusedBlock'];

    return TRUE;
  }

  /**
   * Form validator: refuses a block the region does not accept.
   *
   * Only attached by restrictAddBlockForm() when the block is refused.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public static function validateRefusedBlock(array &$form, FormStateInterface $form_state): void {
    $form_state->setErrorByName('', $form_state->get(self::REFUSAL_KEY)
      ?? new TranslatableMarkup('This block is not available in this column, so it cannot be added here.'));
  }

}
