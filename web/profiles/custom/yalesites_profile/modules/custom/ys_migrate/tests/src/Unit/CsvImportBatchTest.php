<?php

namespace Drupal\Tests\ys_migrate\Unit;

use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate\Batch\CsvImportBatch;
use Drupal\ys_migrate\Service\CsvImportServiceInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Unit tests for CsvImportBatch.
 *
 * @coversDefaultClass \Drupal\ys_migrate\Batch\CsvImportBatch
 * @group ys_migrate
 * @group yalesites
 */
class CsvImportBatchTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Base container so any TranslatableMarkup built by the class under test
    // can be cast to a string. Individual tests layer additional services
    // (messenger, entity_type.manager, an import service id) onto this same
    // container.
    $container = new ContainerBuilder();
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * Builds $count placeholder CSV rows.
   */
  protected function rows(int $count): array {
    return array_fill(0, $count, ['title' => 'Row']);
  }

  /**
   * Builds the standard $options array build()/processChunk() expect.
   */
  protected function options(string $serviceId = 'ys_migrate.profile_import', string $label = 'profile', bool $skipDuplicates = TRUE): array {
    return [
      'import_service_id' => $serviceId,
      'skip_duplicates' => $skipDuplicates,
      'entity_label' => $label,
      'entity_label_plural' => $label . 's',
    ];
  }

  /**
   * Build() splits rows into CHUNK_SIZE-row operations plus a cleanup op.
   *
   * @covers ::build
   */
  public function testBuildChunksRowsAndAppendsCleanupOperation() {
    $rows = $this->rows(125);

    $batch = CsvImportBatch::build($this->options(), $rows, 42, 'Importing profiles');

    // 125 rows at CHUNK_SIZE (50) => 3 process operations + 1 cleanup.
    $this->assertCount(4, $batch['operations']);

    [$callback1, $args1] = $batch['operations'][0];
    $this->assertSame([CsvImportBatch::class, 'processChunk'], $callback1);
    $this->assertSame($this->options(), $args1[0]);
    $this->assertCount(50, $args1[1]);

    [, $args3] = $batch['operations'][2];
    $this->assertCount(25, $args3[1], 'Last chunk carries the remainder.');

    [$cleanupCallback, $cleanupArgs] = $batch['operations'][3];
    $this->assertSame([CsvImportBatch::class, 'deleteUploadedFile'], $cleanupCallback);
    $this->assertSame([42], $cleanupArgs);
  }

  /**
   * Build() with fewer rows than CHUNK_SIZE produces a single chunk.
   *
   * @covers ::build
   */
  public function testBuildWithFewerRowsThanChunkSizeProducesSingleChunk() {
    $batch = CsvImportBatch::build($this->options(), $this->rows(10), 1, 'Importing profiles');

    // 1 process operation + 1 cleanup.
    $this->assertCount(2, $batch['operations']);
  }

  /**
   * Build() with no rows runs one empty chunk, then the cleanup operation.
   *
   * The chunk is what sets up the results, so without it a file with headers
   * but no rows would finish with no summary at all.
   *
   * @covers ::build
   */
  public function testBuildWithEmptyRowsStillRunsOneChunkAndCleansUpFile() {
    $batch = CsvImportBatch::build($this->options(), [], 7, 'Importing profiles');

    $this->assertCount(2, $batch['operations']);
    $this->assertSame([CsvImportBatch::class, 'processChunk'], $batch['operations'][0][0]);
    $this->assertSame([], $batch['operations'][0][1][1]);
    [$callback, $args] = $batch['operations'][1];
    $this->assertSame([CsvImportBatch::class, 'deleteUploadedFile'], $callback);
    $this->assertSame([7], $args);
  }

  /**
   * Build() sets the batch title and static finished callback.
   *
   * @covers ::build
   */
  public function testBuildSetsTitleAndFinishedCallback() {
    $batch = CsvImportBatch::build($this->options(), $this->rows(1), 1, 'Importing profiles');

    $this->assertSame('Importing profiles', $batch['title']);
    $this->assertSame([CsvImportBatch::class, 'finished'], $batch['finished']);
  }

  /**
   * ProcessChunk() resolves the import service from the container by id.
   *
   * @covers ::processChunk
   */
  public function testProcessChunkAccumulatesAcrossCalls() {
    $importService = $this->createMock(CsvImportServiceInterface::class);
    $importService->method('processImport')->willReturnOnConsecutiveCalls(
      ['created' => 2, 'published' => 2, 'errors' => ['Row 2: boom'], 'duplicates' => ['Already Here']],
      ['created' => 3, 'published' => 1, 'errors' => [], 'duplicates' => []],
    );

    $container = \Drupal::getContainer();
    $container->set('ys_migrate.profile_import', $importService);

    $context = [];
    CsvImportBatch::processChunk($this->options(), ['row1'], $context);
    CsvImportBatch::processChunk($this->options(), ['row2'], $context);

    $this->assertSame(5, $context['results']['created']);
    $this->assertSame(3, $context['results']['published']);
    // A chunk with no duplicates adds no empty sub-array.
    $this->assertSame([['Already Here']], $context['results']['duplicates']);
    // Each chunk's errors are kept as their own sub-array (not flattened
    // eagerly) so accumulation stays O(1) per chunk; finished() flattens
    // once, at the end.
    $this->assertSame([['Row 2: boom'], []], $context['results']['errors']);
    $this->assertSame('profile', $context['results']['entity_label']);
    $this->assertSame('profiles', $context['results']['entity_label_plural']);
    $this->assertSame([], $context['results']['needs_media']);
    $this->assertSame([], $context['results']['needs_images']);
  }

  /**
   * ProcessChunk() rejects a service that does not implement the contract.
   *
   * The service id is resolved from serialized batch options in a later
   * request, so nothing at the call site guarantees the type. Failing here
   * names the offending service instead of raising a fatal "call to undefined
   * method" from inside an editor's import.
   *
   * @covers ::processChunk
   */
  public function testProcessChunkRejectsServiceWithoutTheContract() {
    \Drupal::getContainer()->set('ys_migrate.not_an_importer', new \stdClass());

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('ys_migrate.not_an_importer');

    $context = [];
    CsvImportBatch::processChunk($this->options('ys_migrate.not_an_importer'), ['row1'], $context);
  }

  /**
   * ProcessChunk() accepts any service implementing the contract.
   *
   * @covers ::processChunk
   */
  public function testProcessChunkAcceptsAnyServiceImplementingTheContract() {
    $importService = $this->createMock(CsvImportServiceInterface::class);
    $importService->method('processImport')->willReturn([
      'created' => 1,
      'published' => 0,
      'errors' => [],
      'duplicates' => [],
    ]);

    \Drupal::getContainer()->set('ys_migrate.contract_importer', $importService);

    $context = [];
    CsvImportBatch::processChunk($this->options('ys_migrate.contract_importer'), ['row1'], $context);

    $this->assertSame(1, $context['results']['created']);
  }

  /**
   * ProcessChunk() collects 'needs_media' when the service returns it.
   *
   * @covers ::processChunk
   */
  public function testProcessChunkCollectsNeedsMedia() {
    $importService = $this->createMock(CsvImportServiceInterface::class);
    $importService->method('processImport')->willReturnOnConsecutiveCalls(
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_media' => ['Resource A']],
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_media' => ['Resource B']],
    );

    $container = \Drupal::getContainer();
    $container->set('ys_migrate.resource_import', $importService);

    $context = [];
    CsvImportBatch::processChunk($this->options('ys_migrate.resource_import', 'resource'), ['row1'], $context);
    CsvImportBatch::processChunk($this->options('ys_migrate.resource_import', 'resource'), ['row2'], $context);

    $this->assertSame([['Resource A'], ['Resource B']], $context['results']['needs_media']);
  }

  /**
   * ProcessChunk() collects 'needs_images' when the service returns it.
   *
   * @covers ::processChunk
   */
  public function testProcessChunkCollectsNeedsImages() {
    $importService = $this->createMock(CsvImportServiceInterface::class);
    $importService->method('processImport')->willReturnOnConsecutiveCalls(
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_images' => ['Post A']],
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_images' => []],
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_images' => ['Post C']],
    );

    \Drupal::getContainer()->set('ys_migrate.post_import', $importService);

    $context = [];
    foreach (['row1', 'row2', 'row3'] as $row) {
      CsvImportBatch::processChunk($this->options('ys_migrate.post_import', 'post'), [$row], $context);
    }

    // A chunk with nothing to flag adds no empty sub-array.
    $this->assertSame([['Post A'], ['Post C']], $context['results']['needs_images']);
    $this->assertSame([], $context['results']['needs_media']);
  }

  /**
   * ProcessChunk() collects 'needs_body' when the service returns it.
   *
   * @covers ::processChunk
   */
  public function testProcessChunkCollectsNeedsBody() {
    $importService = $this->createMock(CsvImportServiceInterface::class);
    $importService->method('processImport')->willReturnOnConsecutiveCalls(
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_body' => ['Post A']],
      ['created' => 1, 'published' => 0, 'errors' => [], 'duplicates' => [], 'needs_body' => []],
    );

    \Drupal::getContainer()->set('ys_migrate.post_import', $importService);

    $context = [];
    foreach (['row1', 'row2'] as $row) {
      CsvImportBatch::processChunk($this->options('ys_migrate.post_import', 'post'), [$row], $context);
    }

    $this->assertSame([['Post A']], $context['results']['needs_body']);
  }

  /**
   * DeleteUploadedFile() deletes the file entity when it still exists.
   *
   * @covers ::deleteUploadedFile
   */
  public function testDeleteUploadedFileDeletesWhenFileExists() {
    $file = $this->getMockBuilder(\stdClass::class)->addMethods(['delete'])->getMock();
    $file->expects($this->once())->method('delete');
    $this->mockFileStorage($file);

    $context = [];
    CsvImportBatch::deleteUploadedFile(99, $context);
  }

  /**
   * DeleteUploadedFile() does nothing if the file was already removed.
   *
   * @covers ::deleteUploadedFile
   */
  public function testDeleteUploadedFileSkipsMissingFile() {
    $this->mockFileStorage(NULL);

    // No exception, nothing to assert beyond "this does not throw".
    $context = [];
    CsvImportBatch::deleteUploadedFile(99, $context);
    $this->addToAssertionCount(1);
  }

  /**
   * Registers an entity_type.manager mock whose file storage load(99) => $file.
   */
  protected function mockFileStorage($file): void {
    $storage = $this->getMockBuilder(\stdClass::class)->addMethods(['load'])->getMock();
    $storage->method('load')->with(99)->willReturn($file);

    $entityTypeManager = $this->getMockBuilder(\stdClass::class)->addMethods(['getStorage'])->getMock();
    $entityTypeManager->method('getStorage')->with('file')->willReturn($storage);

    \Drupal::getContainer()->set('entity_type.manager', $entityTypeManager);
  }

  /**
   * Builds results for buildSummary(), defaulting to an empty post import.
   */
  protected function summaryResults(array $overrides = []): array {
    return $overrides + [
      'entity_label' => 'post',
      'entity_label_plural' => 'posts',
      'created' => 0,
      'published' => 0,
      'duplicates' => [],
      'errors' => [],
    ];
  }

  /**
   * BuildSummary() says what was created, skipped and failed, in one line.
   *
   * @covers ::buildSummary
   * @dataProvider summaryCases
   */
  public function testBuildSummaryWording(array $results, string $method, string $expected) {
    [$actual_method, $message] = CsvImportBatch::buildSummary($this->summaryResults($results));

    $this->assertSame($method, $actual_method);
    $this->assertSame($expected, strip_tags((string) $message));
  }

  /**
   * Import results and the summary each should produce.
   *
   * @return array
   *   Each case holds result overrides, the messenger method and the text.
   */
  public static function summaryCases(): array {
    return [
      'drafts' => [
        ['created' => 3],
        'addStatus',
        'Created 3 draft posts.',
      ],
      'one draft' => [
        ['created' => 1],
        'addStatus',
        'Created 1 draft post.',
      ],
      'published' => [
        ['created' => 3, 'published' => 3],
        'addStatus',
        'Created 3 posts and published them.',
      ],
      'one published' => [
        ['created' => 1, 'published' => 1],
        'addStatus',
        'Created 1 post and published it.',
      ],
      'mixed, said as both' => [
        ['created' => 5, 'published' => 2],
        'addStatus',
        'Created 3 draft posts. Created 2 posts and published them.',
      ],
      'every row a duplicate' => [
        ['duplicates' => ['A', 'B', 'C', 'D', 'E']],
        'addStatus',
        'No new posts. 5 rows were duplicates and were skipped: A, B, C, D, E.',
      ],
      'one duplicate' => [
        ['created' => 2, 'duplicates' => ['Spring Gala']],
        'addStatus',
        'Created 2 draft posts. 1 row was a duplicate and was skipped: Spring Gala.',
      ],
      'failed rows make it a warning' => [
        ['created' => 2, 'errors' => ['Row 3: boom', 'Row 7: boom']],
        'addWarning',
        'Created 2 draft posts. 2 rows failed.',
      ],
      'one failed row' => [
        ['errors' => ['Row 3: boom']],
        'addWarning',
        'No new posts. 1 row failed.',
      ],
      'everything at once' => [
        ['created' => 4, 'published' => 4, 'duplicates' => ['Spring Gala', 'Fall Lecture'], 'errors' => ['Row 9: boom']],
        'addWarning',
        'Created 4 posts and published them. 2 rows were duplicates and were skipped: Spring Gala, Fall Lecture. 1 row failed.',
      ],
      'nothing in the file' => [
        [],
        'addStatus',
        'No new posts.',
      ],
      "another importer's nouns" => [
        ['entity_label' => 'resource', 'entity_label_plural' => 'resources', 'created' => 2],
        'addStatus',
        'Created 2 draft resources.',
      ],
    ];
  }

  /**
   * BuildSummary() marks the line out for import-summary.js to announce.
   *
   * @covers ::buildSummary
   */
  public function testBuildSummaryMarksTheLineForAnnouncement() {
    [, $message] = CsvImportBatch::buildSummary($this->summaryResults(['created' => 1]));

    $this->assertSame('<span data-ys-migrate-import-summary>Created 1 draft post.</span>', (string) $message);
  }

  /**
   * BuildSummary() escapes the duplicate titles it names.
   *
   * The titles come from CSV cells, and the summary is printed without being
   * escaped again, so markup in a title must arrive as text.
   *
   * @covers ::buildSummary
   */
  public function testBuildSummaryEscapesDuplicateTitles() {
    [, $message] = CsvImportBatch::buildSummary($this->summaryResults([
      'duplicates' => ['<img src=x onerror=alert(1)> & Co'],
    ]));

    $this->assertSame(
      '<span data-ys-migrate-import-summary>No new posts. 1 row was a duplicate and was skipped: &lt;img src=x onerror=alert(1)&gt; &amp; Co.</span>',
      (string) $message
    );
  }

  /**
   * BuildMessages() opens with the summary, ahead of every other message.
   *
   * @covers ::buildMessages
   */
  public function testBuildMessagesOpensWithTheSummary() {
    $messages = CsvImportBatch::buildMessages($this->summaryResults([
      'created' => 4,
      'duplicates' => ['Post Y', 'Post Z'],
      'needs_body' => ['Post A'],
    ]));

    $this->assertCount(2, $messages);
    $this->assertSame('addStatus', $messages[0][0]);
    $this->assertSame(
      'Created 4 draft posts. 2 rows were duplicates and were skipped: Post Y, Post Z.',
      strip_tags((string) $messages[0][1])
    );
    $this->assertStringContainsString('no Body', (string) $messages[1][1]);
  }

  /**
   * BuildMessages() surfaces the needs_media titles as a warning.
   *
   * @covers ::buildMessages
   */
  public function testBuildMessagesReportsNeedsMedia() {
    $messages = CsvImportBatch::buildMessages([
      'entity_label' => 'resource',
      'created' => 1,
      'errors' => [],
      'needs_media' => ['Resource A', 'Resource B'],
    ]);

    $needsMediaMessages = array_values(array_filter($messages, fn($m) => str_contains((string) $m[1], 'Resource Media')));
    $this->assertCount(1, $needsMediaMessages);
    $this->assertSame('addWarning', $needsMediaMessages[0][0]);
    $this->assertStringContainsString('Resource A, Resource B', (string) $needsMediaMessages[0][1]);
  }

  /**
   * BuildMessages() surfaces the needs_images titles as a warning.
   *
   * @covers ::buildMessages
   */
  public function testBuildMessagesReportsNeedsImages() {
    $messages = CsvImportBatch::buildMessages([
      'entity_label' => 'post',
      'created' => 2,
      'errors' => [],
      'needs_media' => [],
      'needs_images' => ['Post A', 'Post B'],
    ]);

    $needsImages = array_values(array_filter($messages, fn($m) => str_contains((string) $m[1], 'Layout Builder')));
    $this->assertCount(1, $needsImages);
    $this->assertSame('addWarning', $needsImages[0][0]);
    $this->assertStringContainsString('2 imported post(s) had images, video or embeds', (string) $needsImages[0][1]);
    $this->assertStringContainsString('Post A, Post B', (string) $needsImages[0][1]);
  }

  /**
   * BuildMessages() sends editors to the Description for event images.
   *
   * Events keep their rich text in a field, not in Layout Builder, so the post
   * wording would send the editor to the wrong place.
   *
   * @covers ::buildMessages
   */
  public function testBuildMessagesReportsEventsNeedingImages() {
    $messages = CsvImportBatch::buildMessages([
      'entity_label' => 'event',
      'created' => 1,
      'errors' => [],
      'needs_media' => [],
      'needs_images' => ['Event A'],
    ]);

    $needsImages = array_values(array_filter($messages, fn($m) => str_contains((string) $m[1], 'had images')));
    $this->assertCount(1, $needsImages);
    $this->assertSame('addWarning', $needsImages[0][0]);
    $this->assertSame(
      '1 imported event(s) had images, video or embeds in the Description that could not be imported. Edit each one and add them: Event A',
      (string) $needsImages[0][1]
    );
  }

  /**
   * BuildMessages() surfaces the needs_body titles as a warning.
   *
   * @covers ::buildMessages
   */
  public function testBuildMessagesReportsNeedsBody() {
    $messages = CsvImportBatch::buildMessages([
      'entity_label' => 'post',
      'created' => 2,
      'errors' => [],
      'needs_media' => [],
      'needs_images' => [],
      'needs_body' => ['Post A', 'Post B'],
    ]);

    $needsBody = array_values(array_filter($messages, fn($m) => str_contains((string) $m[1], 'no Body')));
    $this->assertCount(1, $needsBody);
    $this->assertSame('addWarning', $needsBody[0][0]);
    $this->assertStringContainsString('2 imported post(s) have no Body and no External Source', (string) $needsBody[0][1]);
    $this->assertStringContainsString('Post A, Post B', (string) $needsBody[0][1]);
  }

  /**
   * BuildMessages() forwards each error as its own addError entry, verbatim.
   *
   * @covers ::buildMessages
   */
  public function testBuildMessagesForwardsErrorsVerbatim() {
    $messages = CsvImportBatch::buildMessages([
      'entity_label' => 'profile',
      'created' => 0,
      'errors' => ['Row 2: Something went wrong.', 'Row 5: Also wrong.'],
      'needs_media' => [],
    ]);

    // The summary that counts them comes first.
    $this->assertCount(3, $messages);
    $this->assertSame('addError', $messages[1][0]);
    $this->assertSame('Row 2: Something went wrong.', $messages[1][1]);
    $this->assertSame('addError', $messages[2][0]);
    $this->assertSame('Row 5: Also wrong.', $messages[2][1]);
  }

  /**
   * Finished() dispatches buildMessages() output through the messenger.
   *
   * @covers ::finished
   */
  public function testFinishedDispatchesMessagesThroughMessenger() {
    $messenger = $this->createMock(MessengerInterface::class);
    // Created items and duplicates share the one summary line.
    $messenger->expects($this->once())->method('addStatus');
    $messenger->expects($this->never())->method('addWarning');
    $messenger->expects($this->never())->method('addError');

    $container = \Drupal::getContainer();
    $container->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'profile',
      'created' => 3,
      'duplicates' => [['Ada Lovelace']],
      'errors' => [],
      'needs_media' => [],
    ], []);
  }

  /**
   * Finished() flattens the per-chunk 'errors' sub-arrays before reporting.
   *
   * @covers ::finished
   */
  public function testFinishedFlattensChunkedErrors() {
    $reported = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addError')->willReturnCallback(function ($message) use (&$reported) {
      $reported[] = $message;
    });

    $container = \Drupal::getContainer();
    $container->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'profile',
      'created' => 0,
      'errors' => [['Row 2: boom'], [], ['Row 9: also boom']],
      'needs_media' => [],
    ], []);

    $this->assertSame(['Row 2: boom', 'Row 9: also boom'], $reported);
  }

  /**
   * Finished() counts failed rows across every chunk in the summary.
   *
   * @covers ::finished
   */
  public function testFinishedCountsFailedRowsAcrossChunks() {
    $warnings = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addWarning')->willReturnCallback(function ($message) use (&$warnings) {
      $warnings[] = strip_tags((string) $message);
    });

    \Drupal::getContainer()->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'event',
      'entity_label_plural' => 'events',
      'created' => 50,
      'published' => 50,
      'errors' => [['Row 2: boom'], [], ['Row 60: boom', 'Row 61: boom']],
      'needs_media' => [],
    ], []);

    $this->assertSame(['Created 50 events and published them. 3 rows failed.'], $warnings);
  }

  /**
   * Finished() names the duplicates from every chunk in the summary.
   *
   * @covers ::finished
   */
  public function testFinishedNamesDuplicatesAcrossChunks() {
    $statuses = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addStatus')->willReturnCallback(function ($message) use (&$statuses) {
      $statuses[] = strip_tags((string) $message);
    });

    \Drupal::getContainer()->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'post',
      'entity_label_plural' => 'posts',
      'created' => 0,
      'published' => 0,
      'errors' => [[], []],
      'duplicates' => [['Post A'], ['Post B', 'Post C']],
    ], []);

    $this->assertSame(['No new posts. 3 rows were duplicates and were skipped: Post A, Post B, Post C.'], $statuses);
  }

  /**
   * Finished() flattens the per-chunk 'needs_media' sub-arrays too.
   *
   * @covers ::finished
   */
  public function testFinishedFlattensChunkedNeedsMedia() {
    $reported = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addWarning')->willReturnCallback(function ($message) use (&$reported) {
      $reported[] = (string) $message;
    });

    $container = \Drupal::getContainer();
    $container->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'resource',
      'created' => 2,
      'errors' => [],
      'needs_media' => [['Resource A'], ['Resource B']],
    ], []);

    $this->assertStringContainsString('Resource A, Resource B', implode(' ', $reported));
  }

  /**
   * Finished() flattens the per-chunk 'needs_images' sub-arrays too.
   *
   * @covers ::finished
   */
  public function testFinishedFlattensChunkedNeedsImages() {
    $reported = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addWarning')->willReturnCallback(function ($message) use (&$reported) {
      $reported[] = (string) $message;
    });

    \Drupal::getContainer()->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'post',
      'created' => 2,
      'errors' => [],
      'needs_media' => [],
      'needs_images' => [['Post A'], ['Post B']],
    ], []);

    $this->assertStringContainsString('Post A, Post B', implode(' ', $reported));
  }

  /**
   * Finished() flattens the per-chunk 'needs_body' sub-arrays too.
   *
   * @covers ::finished
   */
  public function testFinishedFlattensChunkedNeedsBody() {
    $reported = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addWarning')->willReturnCallback(function ($message) use (&$reported) {
      $reported[] = (string) $message;
    });

    \Drupal::getContainer()->set('messenger', $messenger);

    CsvImportBatch::finished(TRUE, [
      'entity_label' => 'post',
      'created' => 2,
      'errors' => [],
      'needs_media' => [],
      'needs_images' => [],
      'needs_body' => [['Post A'], ['Post B']],
    ], []);

    $this->assertStringContainsString('Post A, Post B', implode(' ', $reported));
  }

  /**
   * Finished() reports a single error and does not attempt to build messages.
   *
   * $success is FALSE when the batch itself did not complete (e.g. a PHP
   * fatal partway through), and $results may not have the expected shape.
   *
   * @covers ::finished
   */
  public function testFinishedReportsBatchFailure() {
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addError');
    $messenger->expects($this->never())->method('addStatus');

    $container = \Drupal::getContainer();
    $container->set('messenger', $messenger);

    CsvImportBatch::finished(FALSE, [], []);
  }

  /**
   * Finished() still reports chunks that completed before a later failure.
   *
   * A batch failure (e.g. a PHP fatal in a later chunk) must not discard the
   * created, duplicate and failed rows from chunks that already ran -- those
   * rows are already saved in the database, so hiding them risks a re-run
   * duplicating work the editor believes never happened.
   *
   * @covers ::finished
   */
  public function testFinishedReportsPartialResultsOnBatchFailure() {
    $statusMessages = [];
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->method('addStatus')->willReturnCallback(function ($m) use (&$statusMessages) {
      $statusMessages[] = (string) $m;
    });
    $messenger->expects($this->once())->method('addError');

    $container = \Drupal::getContainer();
    $container->set('messenger', $messenger);

    CsvImportBatch::finished(FALSE, [
      'entity_label' => 'profile',
      'created' => 40,
      'errors' => [],
      'duplicates' => [['Post A'], ['Post B']],
      'needs_media' => [],
    ], []);

    $this->assertNotEmpty($statusMessages);
    $this->assertStringContainsString('40', $statusMessages[0]);
    $this->assertStringContainsString('skipped: Post A, Post B.', $statusMessages[0]);
  }

  /**
   * Finished() deletes the uploaded file even when the batch failed early.
   *
   * DeleteUploadedFile() is normally the batch's own trailing operation, so
   * it never runs if an earlier chunk aborts the batch; finished() has to
   * find it among the operations that were queued but not reached and run
   * it itself, or the upload is left behind.
   *
   * @covers ::finished
   */
  public function testFinishedCleansUpFileOnBatchFailure() {
    $file = $this->getMockBuilder(\stdClass::class)->addMethods(['delete'])->getMock();
    $file->expects($this->once())->method('delete');
    $this->mockFileStorage($file);

    $messenger = $this->createMock(MessengerInterface::class);
    \Drupal::getContainer()->set('messenger', $messenger);

    $remaining_operations = [
      [[CsvImportBatch::class, 'deleteUploadedFile'], [99]],
    ];

    CsvImportBatch::finished(FALSE, [], $remaining_operations);
  }

}
