<?php

namespace Drupal\Tests\ys_migrate\Unit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_content_export\ContentExportBuilder;
use Drupal\ys_migrate\Service\CsvValidatorService;
use Drupal\ys_migrate\Service\ProfileImportService;
use Drupal\ys_migrate\Service\TaxonomyResolverService;

/**
 * A Manage Profiles export read back through the Profile CSV import.
 *
 * Files are built with ys_content_export's own ContentExportBuilder, so the
 * importer is tested against the export's real header row and formula guard
 * rather than a hand-written copy of them. Only the class is needed; the
 * module does not have to be enabled.
 *
 * @group ys_migrate
 * @group yalesites
 */
class ProfileExportRoundTripTest extends UnitTestCase {

  /**
   * The CSV validator under test.
   *
   * @var \Drupal\ys_migrate\Service\CsvValidatorService
   */
  protected $csvValidator;

  /**
   * The profile import service under test.
   *
   * @var \Drupal\ys_migrate\Service\ProfileImportService
   */
  protected $profileImport;

  /**
   * Paths of temporary CSV files created during a test, for cleanup.
   *
   * @var string[]
   */
  protected $tempFiles = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->csvValidator = new CsvValidatorService();
    $this->csvValidator->setStringTranslation($this->getStringTranslationStub());

    $taxonomy_resolver = $this->createMock(TaxonomyResolverService::class);
    $taxonomy_resolver->method('parseCommaSeparatedValues')
      ->willReturnCallback(fn ($value) => $value === '' ? [] : array_map('trim', explode(',', $value)));

    $this->profileImport = new ProfileImportService(
      $this->createMock(AccountInterface::class),
      $taxonomy_resolver,
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(LoggerChannelFactoryInterface::class)
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->tempFiles as $path) {
      if (file_exists($path)) {
        unlink($path);
      }
    }
    parent::tearDown();
  }

  /**
   * A profile export carries every column of the importer's template.
   *
   * @covers \Drupal\ys_migrate\Service\CsvValidatorService::validateCsvStructure
   */
  public function testExportCarriesEveryImporterColumn() {
    $path = $this->exportFile([['title' => 'Dr. Jane Smith', 'display_name' => 'Dr. Jane Smith']]);

    $result = $this->csvValidator->validateCsvStructure($path);

    $this->assertTrue($result['valid'], (string) $result['message']);
    $this->assertSame([], array_keys(array_diff_key(CsvValidatorService::EXPECTED_COLUMNS, $result['headers'])));
  }

  /**
   * Every exported value reaches the importer as it was stored.
   *
   * @covers \Drupal\ys_migrate\Service\CsvValidatorService::validateCsvStructure
   * @covers \Drupal\ys_migrate\Service\ProfileImportService::prepareProfileData
   */
  public function testExportedValuesReachTheImporter() {
    $path = $this->exportFile([
      [
        'title' => 'Dr. Jane Smith',
        'url' => '/profile/jane-smith',
        'published' => 'Yes',
        'cas_protected' => 'No',
        'field_tags' => 'AI, Research',
        'field_audience' => 'Students',
        'field_custom_vocab' => 'Engineering, Science',
        'field_affiliation' => 'Faculty',
        'display_name' => 'Dr. Jane Smith',
        'field_first_name' => 'Jane',
        'field_last_name' => 'Smith',
        'field_honorific_prefix' => 'Dr.',
        'field_pronouns' => 'she/her',
        'field_position' => 'Associate Professor',
        'field_subtitle' => 'Director of Graduate Studies',
        'field_department' => 'Computer Science',
        'field_email' => 'jane.smith@yale.edu',
        // Guarded by the export, since Excel reads a leading "+" as a formula.
        'field_telephone' => '+1 203 432 1234',
        'field_address' => "51 Prospect Street\nNew Haven, CT 06511",
        'field_teaser_title' => 'Computer Science Professor',
        // 150 characters, three of them curly quotes.
        'field_teaser_text' => "\u{201C}AI\u{201D} isn\u{2019}t magic." . str_repeat('x', 133),
      ],
    ]);

    $result = $this->csvValidator->validateCsvStructure($path);
    $this->assertTrue($result['valid'], (string) $result['message']);
    $this->assertCount(1, $result['data']);

    $this->assertSame([
      'display_name' => 'Dr. Jane Smith',
      'first_name' => 'Jane',
      'last_name' => 'Smith',
      'honorific_prefix' => 'Dr.',
      'pronouns' => 'she/her',
      'position' => 'Associate Professor',
      'subtitle' => 'Director of Graduate Studies',
      'department' => 'Computer Science',
      'email' => 'jane.smith@yale.edu',
      'telephone' => '+1 203 432 1234',
      'address' => "51 Prospect Street\nNew Haven, CT 06511",
      'teaser_title' => 'Computer Science Professor',
      'teaser_text' => "\u{201C}AI\u{201D} isn\u{2019}t magic." . str_repeat('x', 133),
      'affiliation' => ['Faculty'],
      'audience' => ['Students'],
      'tags' => ['AI', 'Research'],
      'custom_vocab' => ['Engineering', 'Science'],
    ], $this->profileImport->prepareProfileData($result['data'][0]));
  }

  /**
   * A profile with only a name exports empty cells that import as empty.
   *
   * @covers \Drupal\ys_migrate\Service\CsvValidatorService::validateCsvStructure
   * @covers \Drupal\ys_migrate\Service\ProfileImportService::prepareProfileData
   */
  public function testEmptyCellsImportAsEmpty() {
    $path = $this->exportFile([['title' => 'Jane Smith', 'display_name' => 'Jane Smith']]);

    $result = $this->csvValidator->validateCsvStructure($path);
    $this->assertTrue($result['valid'], (string) $result['message']);

    $data = $this->profileImport->prepareProfileData($result['data'][0]);
    $this->assertSame('Jane Smith', $data['display_name']);
    $this->assertSame('', $data['email']);
    $this->assertSame('', $data['teaser_text']);
    $this->assertSame([], $data['custom_vocab']);
  }

  /**
   * A profile saved with no name and nothing else does not block the file.
   *
   * The auto_entitylabel module leaves such a profile's title empty, so the
   * export writes only its URL, Published and CAS Protected cells. The
   * importer skips the row and reads the rest of the file.
   *
   * @covers \Drupal\ys_migrate\Service\CsvValidatorService::validateCsvStructure
   */
  public function testProfileWithNoNameIsSkipped() {
    $path = $this->exportFile([
      ['title' => 'Jane Smith', 'display_name' => 'Jane Smith'],
      ['url' => '/node/120', 'published' => 'No', 'cas_protected' => 'No'],
      ['title' => 'John Doe', 'display_name' => 'John Doe'],
    ]);

    $result = $this->csvValidator->validateCsvStructure($path);

    $this->assertTrue($result['valid'], (string) $result['message']);
    $this->assertSame(['Jane Smith', 'John Doe'], array_column($result['data'], 'display name'));
  }

  /**
   * Writes a profile export the way ys_content_export does.
   *
   * Every cell goes through sanitizeCell() and every line through writeRow(),
   * under the export's real header row and with its trailing summary row.
   *
   * @param array $rows
   *   Rows keyed by ContentExportBuilder column key; missing keys are empty.
   *
   * @return string
   *   The path of the temporary file.
   */
  protected function exportFile(array $rows): string {
    $columns = ContentExportBuilder::getColumns('profile');
    $path = tempnam(sys_get_temp_dir(), 'ys_migrate_profile_round_trip_');
    $this->tempFiles[] = $path;

    $handle = fopen($path, 'w');
    ContentExportBuilder::writeRow($handle, array_values($columns));
    foreach ($rows as $row) {
      ContentExportBuilder::writeRow($handle, array_map(
        fn ($key) => ContentExportBuilder::sanitizeCell($row[$key] ?? ''),
        array_keys($columns)
      ));
    }
    ContentExportBuilder::writeRow($handle, [sprintf('Export complete: %1$d of %1$d rows exported (0 failed, 0 skipped)', count($rows))]);
    fclose($handle);

    return $path;
  }

}
