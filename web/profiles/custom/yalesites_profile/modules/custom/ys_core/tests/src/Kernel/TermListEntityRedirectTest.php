<?php

namespace Drupal\Tests\ys_core\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\ys_core\Hook\FormHooks;

/**
 * Tests that the term list form does not carry entity_redirect settings.
 *
 * @group ys_core
 */
class TermListEntityRedirectTest extends YsKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'taxonomy', 'ys_core'];

  /**
   * Builds a form state whose first build arg is a vocabulary.
   */
  protected function formState(): FormState {
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [
      Vocabulary::create([
        'vid' => 'tags',
        'name' => 'Tags',
        'description' => 'Tag terms',
      ]),
    ]);
    return $form_state;
  }

  /**
   * The redirect fieldset and its builder are removed from the term list.
   */
  public function testRedirectSettingsRemovedFromTermList(): void {
    $form = [
      'workflow' => ['entity_redirect' => ['#type' => 'fieldset']],
      '#entity_builders' => ['entity_redirect_bundle_builder', 'other_builder'],
    ];
    $form_state = $this->formState();
    \Drupal::service(FormHooks::class)->formTaxonomyOverviewTermsAlter($form, $form_state, 'taxonomy_overview_terms');

    $this->assertArrayNotHasKey('workflow', $form);
    $this->assertSame(['other_builder'], $form['#entity_builders']);
  }

  /**
   * Other workflow settings on the form are left alone.
   */
  public function testOtherWorkflowSettingsKept(): void {
    $form = ['workflow' => ['entity_redirect' => [], 'other' => ['#type' => 'item']]];
    $form_state = $this->formState();
    \Drupal::service(FormHooks::class)->formTaxonomyOverviewTermsAlter($form, $form_state, 'taxonomy_overview_terms');

    $this->assertArrayHasKey('other', $form['workflow']);
    $this->assertArrayNotHasKey('entity_redirect', $form['workflow']);
  }

}
