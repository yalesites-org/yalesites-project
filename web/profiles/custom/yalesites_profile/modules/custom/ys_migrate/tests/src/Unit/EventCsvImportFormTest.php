<?php

namespace Drupal\Tests\ys_migrate\Unit;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\file\FileInterface;
use Drupal\ys_migrate\Batch\CsvImportBatch;
use Drupal\ys_migrate\Form\EventCsvImportForm;
use Drupal\ys_migrate\Service\CsvValidatorService;
use Drupal\ys_migrate\Service\EventImportService;

/**
 * Unit tests for EventCsvImportForm.
 *
 * @coversDefaultClass \Drupal\ys_migrate\Form\EventCsvImportForm
 * @group ys_migrate
 * @group yalesites
 */
class EventCsvImportFormTest extends UnitTestCase {

  /**
   * The messenger mock.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $messenger;

  /**
   * The CSV validator mock.
   *
   * @var \Drupal\ys_migrate\Service\CsvValidatorService|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $csvValidator;

  /**
   * The event import service mock.
   *
   * @var \Drupal\ys_migrate\Service\EventImportService|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $eventImport;

  /**
   * The file storage mock.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $fileStorage;

  /**
   * The entity type manager mock.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $entityTypeManager;

  /**
   * The renderer mock.
   *
   * @var \Drupal\Core\Render\RendererInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $renderer;

  /**
   * The form under test.
   *
   * @var \Drupal\ys_migrate\Form\EventCsvImportForm
   */
  protected $form;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->messenger = $this->createMock(MessengerInterface::class);
    $this->csvValidator = $this->createMock(CsvValidatorService::class);
    $this->eventImport = $this->createMock(EventImportService::class);

    $this->fileStorage = $this->createMock(EntityStorageInterface::class);
    $this->entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $this->entityTypeManager->method('getStorage')->with('file')->willReturn($this->fileStorage);

    $this->renderer = $this->createMock(RendererInterface::class);

    $this->form = new EventCsvImportForm(
      $this->messenger,
      $this->csvValidator,
      $this->eventImport,
      $this->entityTypeManager,
      $this->renderer
    );
    $this->form->setStringTranslation($this->getStringTranslationStub());
  }

  /**
   * Builds a partial mock isolating submitForm() from the real batch_set().
   */
  protected function partialForm(array $onlyMethods): EventCsvImportForm {
    $form = $this->getMockBuilder(EventCsvImportForm::class)
      ->setConstructorArgs([
        $this->messenger,
        $this->csvValidator,
        $this->eventImport,
        $this->entityTypeManager,
        $this->renderer,
      ])
      ->onlyMethods($onlyMethods)
      ->getMock();
    $form->setStringTranslation($this->getStringTranslationStub());
    return $form;
  }

  /**
   * Builds a form state for a submitted, already-validated upload.
   */
  protected function submittedState(bool $preview, array $data): FormState {
    $form_state = new FormState();
    $form_state->setValue('csv_file', [123]);
    $form_state->setValue('preview', $preview);
    $form_state->setValue('skip_duplicates', TRUE);
    $form_state->set('csv_validation', ['data' => $data]);
    return $form_state;
  }

  /**
   * GetFormId() returns the expected form machine name.
   *
   * @covers ::getFormId
   */
  public function testGetFormId() {
    $this->assertEquals('ys_migrate_event_csv_import', $this->form->getFormId());
  }

  /**
   * BuildForm() includes a link to download a sample CSV.
   *
   * @covers ::buildForm
   */
  public function testBuildFormIncludesSampleDownloadLink() {
    $this->csvValidator->method('getExpectedEventColumns')->willReturn(['title' => 'Title']);

    $form = $this->form->buildForm([], new FormState());

    $this->assertEquals('link', $form['sample_download']['#type']);
    $this->assertEquals('ys_migrate.event_csv_sample', $form['sample_download']['#url']->getRouteName());
  }

  /**
   * BuildForm() gives every expected column a note.
   *
   * Built against the real CsvValidatorService, so a column added to
   * EXPECTED_EVENT_COLUMNS without a matching columnNotes() entry fails here
   * instead of shipping with a blank notes cell.
   *
   * @covers ::buildForm
   * @covers ::columnNotes
   */
  public function testBuildFormNotesEveryExpectedEventColumn() {
    $form = new EventCsvImportForm(
      $this->messenger,
      new CsvValidatorService(),
      $this->eventImport,
      $this->entityTypeManager,
      $this->renderer
    );
    $form->setStringTranslation($this->getStringTranslationStub());

    $built = $form->buildForm([], new FormState());

    $this->assertCount(count(CsvValidatorService::EXPECTED_EVENT_COLUMNS), $built['columns']['#rows']);
    foreach ($built['columns']['#rows'] as $row) {
      $this->assertNotSame('', (string) $row[1], "{$row[0]} should not have a blank notes cell.");
    }
  }

  /**
   * The publish checkbox is shown only to editors who can publish events.
   *
   * @covers ::buildForm
   */
  public function testBuildFormOffersPublishingOnlyToEditorsWhoCanPublish() {
    $this->csvValidator->method('getExpectedEventColumns')->willReturn(['title' => 'Title']);
    $this->eventImport->method('canPublish')->willReturnOnConsecutiveCalls(FALSE, TRUE);

    $cannot = $this->form->buildForm([], new FormState());
    $can = $this->form->buildForm([], new FormState());

    $this->assertFalse($cannot['publish']['#access']);
    $this->assertStringNotContainsString('Publish imported events', (string) $cannot['draft_notice']['#value']);
    $this->assertTrue($can['publish']['#access']);
    $this->assertFalse($can['publish']['#default_value']);
    $this->assertStringContainsString('Publish imported events', (string) $can['draft_notice']['#value']);
  }

  /**
   * BuildForm() attaches the script that announces the import summary.
   *
   * The batch returns the editor to this form, so the summary is shown here.
   *
   * @covers ::buildForm
   */
  public function testBuildFormAttachesSummaryAnnouncement() {
    $this->csvValidator->method('getExpectedEventColumns')->willReturn(['title' => 'Title']);

    $form = $this->form->buildForm([], new FormState());

    $this->assertContains('ys_migrate/import_summary', $form['#attached']['library']);
  }

  /**
   * SubmitForm() hands the publish choice to the batch.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormPassesPublishToBatch() {
    $this->fileStorage->method('load')->willReturn($this->createMock(FileInterface::class));

    $captured = NULL;
    $form = $this->partialForm(['setBatch']);
    $form->method('setBatch')->willReturnCallback(function ($batch) use (&$captured) {
      $captured = $batch;
    });

    $form_state = $this->submittedState(FALSE, [['title' => 'Event A', 'start' => '2026-03-04 14:00']]);
    $form_state->setValue('publish', 1);
    $form_array = [];
    $form->submitForm($form_array, $form_state);

    $this->assertSame(['publish' => TRUE], $captured['operations'][0][1][0]['import_options']);
  }

  /**
   * The preview says whether the events would be drafts or published.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormPreviewSaysHowEventsWouldLand() {
    $this->fileStorage->method('load')->willReturn(NULL);
    $this->eventImport->method('previewImport')->willReturn([
      'valid_events' => [],
      'duplicates' => [],
      'errors' => [],
      'total' => 2,
    ]);

    $statuses = [];
    $this->messenger->method('addStatus')->willReturnCallback(function ($message) use (&$statuses) {
      $statuses[] = (string) $message;
    });

    $form_array = [];
    $this->form->submitForm($form_array, $this->submittedState(TRUE, []));
    $publishing = $this->submittedState(TRUE, []);
    $publishing->setValue('publish', 1);
    $this->form->submitForm($form_array, $publishing);

    $this->assertStringContainsString('would be imported as drafts', $statuses[0]);
    $this->assertStringContainsString('would be imported and published', $statuses[1]);
  }

  /**
   * SubmitForm() previews the import and cleans up the uploaded file.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormPreviewOnlyDoesNotBatch() {
    $file = $this->createMock(FileInterface::class);
    $file->expects($this->once())->method('delete');
    $this->fileStorage->method('load')->with(123)->willReturn($file);

    $this->eventImport->method('previewImport')->willReturn([
      'valid_events' => [],
      'duplicates' => [],
      'errors' => [],
      'total' => 0,
    ]);
    $this->eventImport->expects($this->never())->method('processImport');

    $form_array = [];
    $this->form->submitForm($form_array, $this->submittedState(TRUE, [['title' => 'Event A']]));
  }

  /**
   * SubmitForm() preview cleanup tolerates a file entity that is already gone.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormPreviewOnlyToleratesMissingFile() {
    $this->fileStorage->method('load')->with(123)->willReturn(NULL);

    $this->eventImport->method('previewImport')->willReturn([
      'valid_events' => [],
      'duplicates' => [],
      'errors' => [],
      'total' => 0,
    ]);

    // No exception, nothing to assert beyond "this does not throw".
    $form_array = [];
    $this->form->submitForm($form_array, $this->submittedState(TRUE, []));
    $this->addToAssertionCount(1);
  }

  /**
   * Preview reports duplicates and errors, and tables the events it would make.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormPreviewReportsResults() {
    $this->fileStorage->method('load')->willReturn(NULL);

    $this->eventImport->method('previewImport')->willReturn([
      'valid_events' => [
        [
          'title' => 'Had Image',
          'start_text' => '2026-03-04',
          'end_text' => '2026-03-06',
          'all_day' => TRUE,
          'category' => ['Lecture'],
          'description_has_media' => TRUE,
        ],
      ],
      'duplicates' => ['Already Here'],
      'errors' => ['Row 4: Start is required.'],
      'total' => 3,
    ]);

    $warnings = [];
    $this->messenger->method('addWarning')->willReturnCallback(function ($message) use (&$warnings) {
      $warnings[] = (string) $message;
    });
    $this->messenger->expects($this->once())->method('addError')->with('Row 4: Start is required.');

    $table = NULL;
    $this->renderer->method('render')->willReturnCallback(function ($build) use (&$table) {
      $table = $build;
      return '';
    });

    $form_array = [];
    $this->form->submitForm($form_array, $this->submittedState(TRUE, []));

    $this->assertStringContainsString('Already Here', implode(' ', $warnings));
    $this->assertSame('Events to be created', (string) $table['#caption']);
    $this->assertSame(
      ['Had Image', '2026-03-04', '2026-03-06', 'Yes', 'Lecture', 'Yes'],
      array_map(fn ($cell) => is_object($cell) ? (string) $cell : $cell, $table['#rows'][0])
    );
  }

  /**
   * SubmitForm() schedules a batch through the event import service.
   *
   * @covers ::submitForm
   */
  public function testSubmitFormProcessImportSchedulesBatch() {
    $file = $this->createMock(FileInterface::class);
    $file->expects($this->never())->method('delete');
    $this->fileStorage->method('load')->with(123)->willReturn($file);

    $this->eventImport->expects($this->never())->method('processImport');
    $this->messenger->expects($this->never())->method('addStatus');

    $captured = NULL;
    $form = $this->partialForm(['setBatch']);
    $form->expects($this->once())->method('setBatch')->with($this->callback(function ($batch) use (&$captured) {
      $captured = $batch;
      return TRUE;
    }));

    $data = [
      ['title' => 'Event A', 'start' => '2026-03-04 14:00'],
      ['title' => 'Event B', 'start' => '2026-03-05'],
    ];

    $form_array = [];
    $form_state = $this->submittedState(FALSE, $data);
    $form->submitForm($form_array, $form_state);

    $this->assertSame([CsvImportBatch::class, 'finished'], $captured['finished']);
    $this->assertCount(2, $captured['operations']);

    [$chunk_callback, $chunk_args] = $captured['operations'][0];
    $this->assertSame([CsvImportBatch::class, 'processChunk'], $chunk_callback);
    $this->assertSame([
      'import_service_id' => 'ys_migrate.event_import',
      'skip_duplicates' => TRUE,
      'entity_label' => 'event',
      'entity_label_plural' => 'events',
      'import_options' => ['publish' => FALSE],
    ], $chunk_args[0]);
    $this->assertSame($data, $chunk_args[1]);

    [$cleanup_callback, $cleanup_args] = $captured['operations'][1];
    $this->assertSame([CsvImportBatch::class, 'deleteUploadedFile'], $cleanup_callback);
    $this->assertSame([123], $cleanup_args);

    // The parsed rows travel in the batch operations; keeping them on the
    // form state too would serialize them twice.
    $this->assertNull($form_state->get('csv_validation'));
  }

}
