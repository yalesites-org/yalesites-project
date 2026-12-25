<?php

namespace Drupal\ys_migrate\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\ys_migrate\Batch\CsvImportBatch;
use Drupal\ys_migrate\Service\CsvValidatorService;
use Drupal\ys_migrate\Service\ProfileImportService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form for bulk importing profile content from CSV files.
 */
class ProfileCsvImportForm extends FormBase {

  use BatchSubmitTrait;
  use ColumnReferenceTableTrait;

  /**
   * The messenger service.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The CSV validator service.
   *
   * @var \Drupal\ys_migrate\Service\CsvValidatorService
   */
  protected $csvValidator;

  /**
   * The profile import service.
   *
   * @var \Drupal\ys_migrate\Service\ProfileImportService
   */
  protected $profileImport;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The renderer service.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * Constructs a ProfileCsvImportForm object.
   *
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\ys_migrate\Service\CsvValidatorService $csv_validator
   *   The CSV validator service.
   * @param \Drupal\ys_migrate\Service\ProfileImportService $profile_import
   *   The profile import service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer service.
   */
  public function __construct(
    MessengerInterface $messenger,
    AccountInterface $current_user,
    CsvValidatorService $csv_validator,
    ProfileImportService $profile_import,
    EntityTypeManagerInterface $entity_type_manager,
    RendererInterface $renderer,
  ) {
    $this->messenger = $messenger;
    $this->currentUser = $current_user;
    $this->csvValidator = $csv_validator;
    $this->profileImport = $profile_import;
    $this->entityTypeManager = $entity_type_manager;
    $this->renderer = $renderer;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
          $container->get('messenger'),
          $container->get('current_user'),
          $container->get('ys_migrate.csv_validator'),
          $container->get('ys_migrate.profile_import'),
          $container->get('entity_type.manager'),
          $container->get('renderer')
      );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ys_migrate_profile_csv_import';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['heading'] = [
      '#type' => 'html_tag',
      '#tag' => 'h3',
      '#value' => $this->t('Bulk Import Profile Content'),
    ];

    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Upload a CSV file to bulk import profile content. The CSV should contain one profile per row with the following columns:'),
    ];

    $form['columns'] = $this->columnReferenceTable($this->csvValidator->getExpectedColumns(), $this->columnNotes());

    $form['note'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('The first row should contain column headers. All fields except Display Name are optional.'),
    ];

    $form['template_link'] = [
      '#type' => 'markup',
      '#markup' => '<p><a href="https://yalesites.yale.edu/resource/bulk-profile-importer-template" target="_blank">For more information and the CSV Template, visit the YaleSites Profile resource in our User Guide</a></p>',
    ];

    $form['csv_file'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('CSV File'),
      '#description' => $this->t('Upload a CSV file with profile data. Maximum file size: 10MB.'),
      '#upload_location' => 'private://csv_imports/',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'csv'],
        // 10MB.
        'FileSizeLimit' => ['fileLimit' => 10485760],
      ],
      '#required' => TRUE,
    ];

    $form['preview'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Preview only'),
      '#description' => $this->t('Check this to preview the import without creating any content.'),
      '#default_value' => TRUE,
    ];

    $form['skip_duplicates'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Skip duplicates'),
      '#description' => $this->t('Skip profiles that already exist (based on email address).'),
      '#default_value' => TRUE,
    ];

    $form['actions'] = [
      '#type' => 'actions',
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Process CSV'),
      '#button_type' => 'primary',
    ];

    // The batch returns the editor to this form, where the import summary is
    // shown; this announces it to screen readers.
    $form['#attached']['library'][] = 'ys_migrate/import_summary';

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);

    $csv_file = $form_state->getValue('csv_file');
    if (empty($csv_file)) {
      $form_state->setErrorByName('csv_file', $this->t('Please upload a CSV file.'));
      return;
    }

    // Load the file and validate its contents.
    $file = $this->entityTypeManager->getStorage('file')->load($csv_file[0]);
    if (!$file) {
      $form_state->setErrorByName('csv_file', $this->t('Unable to load the uploaded file.'));
      return;
    }

    $file_path = $file->getFileUri();
    if (!file_exists($file_path)) {
      $form_state->setErrorByName('csv_file', $this->t('The uploaded file could not be found.'));
      return;
    }

    // Validate CSV structure.
    $validation_result = $this->csvValidator->validateCsvStructure($file_path);
    if (!$validation_result['valid']) {
      $form_state->setErrorByName('csv_file', $validation_result['message']);
      return;
    }

    // Store validation results for use in submit.
    $form_state->set('csv_validation', $validation_result);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $csv_file = $form_state->getValue('csv_file');
    $preview_only = $form_state->getValue('preview');
    $skip_duplicates = $form_state->getValue('skip_duplicates');
    $validation_result = $form_state->get('csv_validation');
    $fid = $csv_file[0];

    if ($preview_only) {
      $this->previewImport($validation_result['data'], $skip_duplicates);
      // Preview renders its own response and never touches the batch queue,
      // so the upload is cleaned up immediately rather than by a batch
      // operation.
      $file = $this->entityTypeManager->getStorage('file')->load($fid);
      if ($file) {
        $file->delete();
      }
      return;
    }

    // A real import runs through the Batch API, one request per chunk, so a
    // large CSV cannot time out a single request. File cleanup becomes the
    // batch's own trailing operation instead of happening here, since
    // submitForm() returns before any row is processed.
    $data = $validation_result['data'];
    // Drupal's FormSubmitter attaches $form_state to the batch it persists,
    // so the parsed CSV would otherwise be serialized twice: once chunked
    // into the batch operations below, and again here.
    $form_state->set('csv_validation', NULL);

    $this->setBatch(CsvImportBatch::build(
      [
        'import_service_id' => 'ys_migrate.profile_import',
        'skip_duplicates' => $skip_duplicates,
        'entity_label' => 'profile',
        'entity_label_plural' => 'profiles',
      ],
      $data,
      $fid,
      (string) $this->t('Importing profiles...')
    ));
  }

  /**
   * Guidance text for the recognised-columns reference table.
   *
   * @return array
   *   Notes keyed by column machine name.
   */
  protected function columnNotes() {
    return [
      'display name' => $this->t('Required. The main title for the profile.'),
      'first name' => $this->t("Person's first name."),
      'last name' => $this->t("Person's last name."),
      'honorific prefix' => $this->t('Title, e.g. Dr., Prof., Mr., Ms.'),
      'pronouns' => $this->t('Preferred pronouns.'),
      'position' => $this->t('Job title or role.'),
      'subtitle' => $this->t('Secondary title or role.'),
      'department' => $this->t('Department or unit.'),
      'email' => $this->t('Email address. Also used to detect duplicates.'),
      'telephone' => $this->t('Phone number.'),
      'address' => $this->t('Physical address.'),
      'teaser title' => $this->t('Plain text.'),
      'teaser text' => $this->t('Plain text, max 150 characters.'),
      'affiliation' => $this->t('Comma-separated. Terms are created if missing.'),
      'audience' => $this->t('Comma-separated. Terms are created if missing.'),
      'tags' => $this->t('Comma-separated. Terms are created if missing.'),
      'custom vocabulary' => $this->t('Comma-separated. Terms are created if missing. "Custom Vocab" also works as a header.'),
    ];
  }

  /**
   * Previews the import without creating content.
   *
   * @param array $data
   *   The CSV data.
   * @param bool $skip_duplicates
   *   Whether to skip duplicates.
   */
  protected function previewImport(array $data, $skip_duplicates) {
    $preview_result = $this->profileImport->previewImport($data, $skip_duplicates);

    $message = $this->t('Preview: @valid valid profiles found.', ['@valid' => count($preview_result['valid_profiles'])]);
    if (!empty($preview_result['duplicates'])) {
      $message .= ' ' . $this->t('@duplicates would be skipped as duplicates.', ['@duplicates' => count($preview_result['duplicates'])]);
    }

    $this->messenger->addStatus($message);

    if (!empty($preview_result['valid_profiles'])) {
      $this->displayPreviewTable($preview_result['valid_profiles']);
    }
  }

  /**
   * Displays a preview table of the profiles to be created.
   *
   * @param array $profiles
   *   Array of profile data.
   */
  protected function displayPreviewTable(array $profiles) {
    $rows = [];

    // Show first 10.
    foreach (array_slice($profiles, 0, 100) as $profile) {
      $rows[] = [
        $profile['display_name'],
        $profile['email'] ?: '-',
        $profile['position'] ?: '-',
        $profile['department'] ?: '-',
      ];
    }

    if (count($profiles) > 100) {
      $rows[] = [
        '...',
        '...',
        '...',
        '...',
      ];
    }

    $build = [
      '#type' => 'table',
      '#header' => [
        ['data' => $this->t('Display Name'), 'scope' => 'col'],
        ['data' => $this->t('Email'), 'scope' => 'col'],
        ['data' => $this->t('Position'), 'scope' => 'col'],
        ['data' => $this->t('Department'), 'scope' => 'col'],
      ],
      '#rows' => $rows,
      '#attributes' => ['class' => ['profile-preview-table']],
    ];

    $this->messenger->addStatus($this->renderer->render($build));
  }

}
