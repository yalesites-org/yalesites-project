<?php

namespace Drupal\Tests\ys_content_export\Unit;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Url;
use Drupal\Tests\UnitTestCase;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Drupal\ys_content_export\ContentExportBuilder;

/**
 * Unit tests for ContentExportBuilder.
 *
 * @coversDefaultClass \Drupal\ys_content_export\ContentExportBuilder
 * @group ys_content_export
 * @group yalesites
 */
class ContentExportBuilderTest extends UnitTestCase {

  /**
   * Tests that sanitizeCell neutralises CSV formula injection.
   *
   * @param string $value
   *   The raw cell value.
   * @param string $expected
   *   The expected safe value.
   *
   * @dataProvider sanitizeProvider
   * @covers ::sanitizeCell
   */
  public function testSanitizeCell(string $value, string $expected): void {
    $this->assertSame($expected, ContentExportBuilder::sanitizeCell($value));
  }

  /**
   * Provides cell values and their expected sanitised form.
   *
   * @return array
   *   Cases: [value, expected].
   */
  public static function sanitizeProvider(): array {
    return [
      'equals formula' => ['=1+1', "'=1+1"],
      'plus formula' => ['+1', "'+1"],
      'minus formula' => ['-1', "'-1"],
      'at formula' => ['@SUM(A1)', "'@SUM(A1)"],
      'tab prefix' => ["\tvalue", "'\tvalue"],
      'carriage return prefix' => ["\rvalue", "'\rvalue"],
      'newline prefix' => ["\n=1", "'\n=1"],
      'leading space then formula' => [' =1+1', "' =1+1"],
      'ordinary text' => ['Hello world', 'Hello world'],
      'comma text safe' => ['normal, text', 'normal, text'],
      'leading space without formula safe' => [' hello', ' hello'],
      'whitespace only safe' => ['   ', '   '],
      'multibyte safe' => ["\u{00e9}=1", "\u{00e9}=1"],
      'internal equals safe' => ['a=b', 'a=b'],
      'empty' => ['', ''],
    ];
  }

  /**
   * Tests that a value cannot break out of its own CSV field.
   *
   * The sanitizeCell() guard only inspects the start of each value, which is
   * only safe if every value stays inside its own field. PHP's default
   * backslash escape breaks that: a value containing \" is written with an
   * un-doubled quote, which ends the field early for an RFC 4180 reader and
   * lets the remainder be re-parsed as extra cells that never saw
   * sanitizeCell(). Parsing here uses an empty $escape, which is how Excel,
   * Numbers and Google Sheets read a CSV. Restoring the default escape in
   * writeRow() fails this test.
   *
   * @covers ::writeRow
   */
  public function testWriteRowKeepsValuesInTheirOwnField(): void {
    $payload = '\\",=1+1,"x';
    $handle = fopen('php://temp', 'r+');
    ContentExportBuilder::writeRow($handle, [$payload, '/node/1', 'Yes']);
    rewind($handle);
    $parsed = fgetcsv($handle, 0, ',', '"', '');
    fclose($handle);

    $this->assertSame([$payload, '/node/1', 'Yes'], $parsed);
    foreach ($parsed as $field) {
      $this->assertNotSame('=', $field[0], 'No field may start a live formula.');
    }
  }

  /**
   * Tests the column map for each bundle.
   *
   * @covers ::getColumns
   */
  public function testGetColumns(): void {
    $page = ContentExportBuilder::getColumns('page');
    $this->assertSame(
      [
        'title',
        'url',
        'published',
        'cas_protected',
        'field_tags',
        'field_audience',
        'field_custom_vocab',
        'field_category',
        'revision_timestamp',
        'revision_uid',
      ],
      array_keys($page)
    );
    $this->assertSame('Title', $page['title']);
    $this->assertSame('URL', $page['url']);
    $this->assertSame('Published', $page['published']);
    $this->assertSame('CAS Protected', $page['cas_protected']);
    $this->assertSame('Category', $page['field_category']);

    $this->assertSame('Event Category', ContentExportBuilder::getColumns('event')['field_category']);
    $this->assertSame('Resource Category', ContentExportBuilder::getColumns('resource')['field_category']);

    $profile = ContentExportBuilder::getColumns('profile');
    $this->assertArrayHasKey('field_affiliation', $profile);
    $this->assertSame('Affiliation', $profile['field_affiliation']);
    $this->assertArrayNotHasKey('field_category', $profile);

    // Shared taxonomy columns appear on every bundle.
    foreach (['page', 'post', 'event', 'profile', 'resource'] as $bundle) {
      $columns = ContentExportBuilder::getColumns($bundle);
      $this->assertArrayHasKey('field_tags', $columns);
      $this->assertArrayHasKey('field_audience', $columns);
      $this->assertArrayHasKey('field_custom_vocab', $columns);
    }

    // Only posts, events and resources carry a date column.
    $this->assertArrayNotHasKey('field_event_date', $page);
    $this->assertArrayNotHasKey('field_publish_date', $page);
    $profile = ContentExportBuilder::getColumns('profile');
    $this->assertArrayNotHasKey('field_event_date', $profile);
    $this->assertArrayNotHasKey('field_publish_date', $profile);
  }

  /**
   * Tests the date column sits immediately after Title, with the AC's header.
   *
   * The spreadsheet is meant to read in roughly the same order as the on-screen
   * Manage table, which puts the date next to the title.
   *
   * @param string $bundle
   *   The node bundle machine name.
   * @param string $key
   *   The expected date column key.
   * @param string $header
   *   The expected date column header.
   *
   * @dataProvider dateColumnProvider
   * @covers ::getColumns
   */
  public function testDateColumnFollowsTitle(string $bundle, string $key, string $header): void {
    $columns = ContentExportBuilder::getColumns($bundle);
    $this->assertSame(['title', $key], array_slice(array_keys($columns), 0, 2));
    $this->assertSame($header, $columns[$key]);
  }

  /**
   * Provides the bundles that gain a date column.
   *
   * @return array
   *   Cases: [bundle, column key, header].
   */
  public static function dateColumnProvider(): array {
    return [
      // The header the Post CSV importer reads, so an export can go back in.
      'posts' => ['post', 'field_publish_date', 'Publish Date'],
      'events' => ['event', 'field_event_date', 'Dates'],
      'resources' => ['resource', 'field_publish_date', 'Resource Publication Date'],
    ];
  }

  /**
   * Tests the Dates cell for an event.
   *
   * @param array $instances
   *   Stored field values, in delta order: each [value, end_value].
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider eventDatesProvider
   * @covers ::cellValue
   */
  public function testEventDatesCell(array $instances, string $expected): void {
    $items = [];
    foreach ($instances as [$start, $end]) {
      $items[] = (object) ['value' => $start, 'end_value' => $end];
    }

    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('field_event_date')->willReturn(TRUE);
    $node->method('get')->with('field_event_date')->willReturn($items);

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame(
      $expected,
      $method->invoke(NULL, $node, 'field_event_date', $this->dateFormatter())
    );
  }

  /**
   * Provides stored event date instances and their expected cell output.
   *
   * Timestamps are the real values pulled from node__field_event_date on a
   * local database, so the recurring case also covers the fact that stored
   * delta order is not chronological.
   *
   * @return array
   *   Cases: [instances, expected].
   */
  public static function eventDatesProvider(): array {
    return [
      'single timed instance' => [
        [[2125173600, 2125177200]],
        'Tuesday, May 5th, 2037 6:00 pm EDT - 7:00 pm EDT',
      ],
      'all day, single day' => [
        [[1818043200, 1818129540]],
        'Thursday, August 12th, 2027 (All day)',
      ],
      'all day, spanning several days' => [
        [[2098670400, 2098929540]],
        'Thursday, July 3rd, 2036 - Saturday, July 5th, 2036 (All day)',
      ],
      'recurring, stored out of chronological order' => [
        [
          [2112127200, 2112130800],
          [1875308940, 1875312540],
          [1707058800, 1707062400],
        ],
        'Sunday, February 4th, 2024 10:00 am EST - 11:00 am EST, '
          . 'Monday, June 4th, 2029 7:09 pm EDT - 8:09 pm EDT, '
          . 'Friday, December 5th, 2036 5:00 pm EST - 6:00 pm EST',
      ],
      'timed instance spanning midnight' => [
        [[2112127200, 2112156000]],
        'Friday, December 5th, 2036 5:00 pm EST - Saturday, December 6th, 2036 1:00 am EST',
      ],
      'zero duration instance' => [
        [[2112127200, 2112127200]],
        'Friday, December 5th, 2036 5:00 pm EST',
      ],
      'missing end falls back to the start' => [
        [[2112127200, 0]],
        'Friday, December 5th, 2036 5:00 pm EST',
      ],
      'instance with no start timestamp is skipped' => [
        [[0, 0]],
        '',
      ],
      'no instances at all' => [
        [],
        '',
      ],
    ];
  }

  /**
   * Tests an event whose date field is absent exports an empty cell.
   *
   * @covers ::cellValue
   */
  public function testEventDatesCellWithoutField(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('field_event_date')->willReturn(FALSE);
    $node->expects($this->never())->method('get');

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame(
      '',
      $method->invoke(NULL, $node, 'field_event_date', $this->dateFormatter())
    );
  }

  /**
   * Tests the event columns, which an Event CSV import reads back in.
   *
   * Start and End follow Dates, and the event content columns follow the
   * taxonomy, all under the headers the importer reads.
   *
   * @covers ::getColumns
   */
  public function testEventColumns(): void {
    $this->assertSame(
      [
        'Title',
        'Dates',
        'Start',
        'End',
        'URL',
        'Published',
        'CAS Protected',
        'Tags',
        'Audience',
        'Custom Vocab',
        'Event Category',
        'Description',
        'Location Details',
        'Event Experience',
        'Event Website',
        'Event Website Text',
        'Ticket Cost',
        'Ticket Registration URL',
        'Stream URL',
        'Updated',
        'Last Updated By',
      ],
      array_values(ContentExportBuilder::getColumns('event'))
    );

    // Other bundles gain none of the event columns.
    $this->assertArrayNotHasKey('event_start', ContentExportBuilder::getColumns('post'));
    $this->assertArrayNotHasKey('field_event_description', ContentExportBuilder::getColumns('page'));
  }

  /**
   * Tests the Start and End cells for an event.
   *
   * @param array $instances
   *   Stored field values, in delta order: each [value, end_value].
   * @param string $start
   *   The expected Start cell.
   * @param string $end
   *   The expected End cell.
   *
   * @dataProvider eventBoundaryProvider
   * @covers ::cellValue
   */
  public function testEventStartAndEndCells(array $instances, string $start, string $end): void {
    $items = [];
    foreach ($instances as [$value, $end_value]) {
      $items[] = (object) ['value' => $value, 'end_value' => $end_value];
    }

    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('field_event_date')->willReturn(TRUE);
    $node->method('get')->with('field_event_date')->willReturn($items);

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame($start, $method->invoke(NULL, $node, 'event_start', $this->dateFormatter()));
    $this->assertSame($end, $method->invoke(NULL, $node, 'event_end', $this->dateFormatter()));
  }

  /**
   * Provides stored event date instances and their Start and End cells.
   *
   * @return array
   *   Cases: [instances, start, end].
   */
  public static function eventBoundaryProvider(): array {
    return [
      'single timed instance' => [
        [[2125173600, 2125177200]],
        '2037-05-05 18:00',
        '2037-05-05 19:00',
      ],
      // A date alone is how the importer recognises an all-day event.
      'all day, single day' => [
        [[1818043200, 1818129540]],
        '2027-08-12',
        '2027-08-12',
      ],
      'all day, spanning several days' => [
        [[2098670400, 2098929540]],
        '2036-07-03',
        '2036-07-05',
      ],
      'recurring: only the earliest occurrence' => [
        [
          [2112127200, 2112130800],
          [1707058800, 1707062400],
        ],
        '2024-02-04 10:00',
        '2024-02-04 11:00',
      ],
      'no instances at all' => [
        [],
        '',
        '',
      ],
    ];
  }

  /**
   * Tests the event text and link cells.
   *
   * Paths on this site are written as the path, which the importer accepts,
   * rather than with the internal: or entity: scheme they are stored with.
   *
   * @param string $key
   *   The column key.
   * @param string $field
   *   The field the column reads.
   * @param object|null $value
   *   The field list's magic properties, or NULL when the node lacks the field.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider eventContentProvider
   * @covers ::cellValue
   */
  public function testEventContentCells(string $key, string $field, ?object $value, string $expected): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with($field)->willReturn($value !== NULL);
    if ($value !== NULL) {
      $node->method('get')->with($field)->willReturn($value);
    }

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke(NULL, $node, $key, $this->dateFormatter()));
  }

  /**
   * Provides event text and link fields and their expected cell output.
   *
   * @return array
   *   Cases: [column key, field name, field value, expected].
   */
  public static function eventContentProvider(): array {
    return [
      'description' => [
        'field_event_description', 'field_event_description',
        (object) ['value' => '<p>Talks.</p>'], '<p>Talks.</p>',
      ],
      'location details' => [
        'field_event_location_details', 'field_event_location_details',
        (object) ['value' => "Kroon Hall\n195 Prospect Street"], "Kroon Hall\n195 Prospect Street",
      ],
      'ticket cost' => [
        'field_ticket_cost', 'field_ticket_cost',
        (object) ['value' => 'Free'], 'Free',
      ],
      'empty text field' => [
        'field_ticket_cost', 'field_ticket_cost',
        (object) ['value' => NULL], '',
      ],
      'external link' => [
        'field_event_cta', 'field_event_cta',
        (object) ['uri' => 'https://example.com/rsvp'], 'https://example.com/rsvp',
      ],
      'path typed by an editor' => [
        'field_event_cta', 'field_event_cta',
        (object) ['uri' => 'internal:/events/register'], '/events/register',
      ],
      'link to a node' => [
        'field_ticket_registration_url', 'field_ticket_registration_url',
        (object) ['uri' => 'entity:node/5'], '/node/5',
      ],
      'empty link field' => [
        'field_stream_url', 'field_stream_url',
        (object) ['uri' => NULL], '',
      ],
      'event website text' => [
        'event_website_text', 'field_event_cta',
        (object) ['uri' => 'https://example.com/rsvp', 'title' => 'RSVP'], 'RSVP',
      ],
      'field absent' => [
        'field_event_description', 'field_event_description',
        NULL, '',
      ],
    ];
  }

  /**
   * Tests the profile columns, which a Profile CSV import reads back in.
   *
   * The columns earlier exports had keep their place; the importer's fields
   * follow them, under its headers and in its template's order.
   *
   * @covers ::getColumns
   */
  public function testProfileColumns(): void {
    $this->assertSame(
      [
        'Title',
        'URL',
        'Published',
        'CAS Protected',
        'Tags',
        'Audience',
        'Custom Vocab',
        'Affiliation',
        'Display Name',
        'First Name',
        'Last Name',
        'Honorific Prefix',
        'Pronouns',
        'Position',
        'Subtitle',
        'Department',
        'Email',
        'Telephone',
        'Address',
        'Teaser Title',
        'Teaser Text',
        'Updated',
        'Last Updated By',
      ],
      array_values(ContentExportBuilder::getColumns('profile'))
    );

    // Other bundles gain none of the profile columns.
    foreach (['page', 'post', 'event', 'resource'] as $bundle) {
      $columns = ContentExportBuilder::getColumns($bundle);
      $this->assertArrayNotHasKey('display_name', $columns);
      $this->assertArrayNotHasKey('field_email', $columns);
    }
  }

  /**
   * Tests the profile text cells.
   *
   * @param string $key
   *   The column key, which is also the field it reads.
   * @param object|null $value
   *   The field list's magic properties, or NULL when the node lacks the field.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider profileContentProvider
   * @covers ::cellValue
   */
  public function testProfileContentCells(string $key, ?object $value, string $expected): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with($key)->willReturn($value !== NULL);
    if ($value !== NULL) {
      $node->method('get')->with($key)->willReturn($value);
    }

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke(NULL, $node, $key, $this->dateFormatter()));
  }

  /**
   * Provides profile fields and their expected cell output.
   *
   * @return array
   *   Cases: [column key, field value, expected].
   */
  public static function profileContentProvider(): array {
    return [
      'first name' => ['field_first_name', (object) ['value' => 'Jane'], 'Jane'],
      'last name' => ['field_last_name', (object) ['value' => 'Smith'], 'Smith'],
      'honorific prefix' => ['field_honorific_prefix', (object) ['value' => 'Dr.'], 'Dr.'],
      'pronouns' => ['field_pronouns', (object) ['value' => 'she/her'], 'she/her'],
      'position' => ['field_position', (object) ['value' => 'Associate Professor'], 'Associate Professor'],
      'department' => ['field_department', (object) ['value' => 'Computer Science'], 'Computer Science'],
      'email' => ['field_email', (object) ['value' => 'jane.smith@yale.edu'], 'jane.smith@yale.edu'],
      'telephone' => ['field_telephone', (object) ['value' => '(203) 432-1234'], '(203) 432-1234'],
      'teaser title' => [
        'field_teaser_title',
        (object) ['value' => 'Computer Science Professor'],
        'Computer Science Professor',
      ],
      'empty field' => ['field_email', (object) ['value' => NULL], ''],
      'field absent' => ['field_pronouns', NULL, ''],
      // Real markup from a local site, as the node form's editor saves it.
      'address with a line break' => [
        'field_address',
        (object) ['value' => '<p>1111 Middle Dr.<br>New Haven, CT 06123</p>', 'format' => 'heading_html'],
        "1111 Middle Dr.\nNew Haven, CT 06123",
      ],
      'teaser text in a paragraph' => [
        'field_teaser_text',
        (object) ['value' => '<p>Maria Santos manages department operations.</p>', 'format' => 'heading_html'],
        'Maria Santos manages department operations.',
      ],
      'subtitle' => [
        'field_subtitle',
        (object) ['value' => 'Director of <em>Graduate</em> Studies', 'format' => 'heading_html'],
        'Director of Graduate Studies',
      ],
      'empty formatted field' => [
        'field_address',
        (object) ['value' => NULL, 'format' => NULL],
        '',
      ],
      'formatted field absent' => ['field_teaser_text', NULL, ''],
    ];
  }

  /**
   * Tests a formatted text field is written as plain text.
   *
   * @param string $value
   *   The stored value.
   * @param string|null $format
   *   The stored text format.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider plainTextProvider
   * @covers ::plainText
   */
  public function testPlainText(string $value, ?string $format, string $expected): void {
    $method = new \ReflectionMethod(ContentExportBuilder::class, 'plainText');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke(NULL, $value, $format));
  }

  /**
   * Provides stored text, its format, and the plain text written for it.
   *
   * @return array
   *   Cases: [value, format, expected].
   */
  public static function plainTextProvider(): array {
    return [
      'paragraphs become a blank line' => [
        '<p>Kroon Hall, Room 215</p><p>195 Prospect Street</p>',
        'heading_html',
        "Kroon Hall, Room 215\n\n195 Prospect Street",
      ],
      'self-closing line break' => [
        '<p>Kroon Hall<br />195 Prospect Street</p>',
        'heading_html',
        "Kroon Hall\n195 Prospect Street",
      ],
      'newlines in the markup source are spaces' => [
        "<p>\n  Kroon Hall,\n  Room 215\n</p>\n<p>195 Prospect Street</p>",
        'heading_html',
        "Kroon Hall, Room 215\n\n195 Prospect Street",
      ],
      'entities decoded' => [
        '<p>Smith &amp; Jones&nbsp;Hall, &quot;Room&quot; &lt;b&gt;</p>',
        'heading_html',
        'Smith & Jones Hall, "Room" <b>',
      ],
      'emphasis dropped' => [
        '<p><strong>Kroon</strong> <em>Hall</em></p>',
        'heading_html',
        'Kroon Hall',
      ],
      'empty paragraph' => ['<p>&nbsp;</p>', 'heading_html', ''],
      // How the Profile CSV importer saves a cell.
      'no format: already plain text' => [
        "51 Prospect Street\nNew Haven, CT <06511>",
        NULL,
        "51 Prospect Street\nNew Haven, CT <06511>",
      ],
      'plain text format' => ['A & B <c>', 'plain_text', 'A & B <c>'],
      'empty' => ['', 'heading_html', ''],
    ];
  }

  /**
   * Tests a whole profile row, as the importer will read it.
   *
   * Display Name repeats Title, an empty field is an empty cell, and the new
   * cells are sanitised like every other cell: a telephone number starting
   * with "+" would otherwise be read by Excel as a formula.
   *
   * @covers ::getRow
   */
  public function testProfileRow(): void {
    $values = [
      'field_first_name' => (object) ['value' => 'Jane'],
      'field_last_name' => (object) ['value' => 'Smith'],
      'field_honorific_prefix' => (object) ['value' => NULL],
      'field_pronouns' => (object) ['value' => NULL],
      'field_position' => (object) ['value' => 'Professor'],
      'field_subtitle' => (object) ['value' => NULL, 'format' => NULL],
      'field_department' => (object) ['value' => NULL],
      'field_email' => (object) ['value' => 'jane.smith@yale.edu'],
      'field_telephone' => (object) ['value' => '+1 203 432 1234'],
      'field_address' => (object) ['value' => '<p>51 Prospect Street</p>', 'format' => 'heading_html'],
      'field_teaser_title' => (object) ['value' => NULL],
      'field_teaser_text' => (object) ['value' => NULL, 'format' => NULL],
    ];

    $node = $this->createMock(NodeInterface::class);
    $node->method('label')->willReturn('Dr. Jane Smith');
    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn('/profile/jane-smith');
    $node->method('toUrl')->willReturn($url);
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('hasField')->willReturnCallback(fn ($field) => isset($values[$field]));
    $node->method('get')->willReturnCallback(fn ($field) => $values[$field]);

    $row = array_combine(
      array_values(ContentExportBuilder::getColumns('profile')),
      ContentExportBuilder::getRow($node, 'profile', $this->dateFormatter())
    );

    $this->assertSame([
      'Title' => 'Dr. Jane Smith',
      'URL' => '/profile/jane-smith',
      'Published' => 'Yes',
      'CAS Protected' => 'No',
      'Tags' => '',
      'Audience' => '',
      'Custom Vocab' => '',
      'Affiliation' => '',
      'Display Name' => 'Dr. Jane Smith',
      'First Name' => 'Jane',
      'Last Name' => 'Smith',
      'Honorific Prefix' => '',
      'Pronouns' => '',
      'Position' => 'Professor',
      'Subtitle' => '',
      'Department' => '',
      'Email' => 'jane.smith@yale.edu',
      'Telephone' => "'+1 203 432 1234",
      'Address' => '51 Prospect Street',
      'Teaser Title' => '',
      'Teaser Text' => '',
      'Updated' => '',
      'Last Updated By' => '',
    ], $row);
  }

  /**
   * Tests the Resource Publication Date cell.
   *
   * The field is date-only and stored as Y-m-d, which is already the format
   * the Manage Resources column renders, so the stored value is emitted as-is
   * with no timezone conversion that could shift the date by a day.
   *
   * @param bool $has_field
   *   Whether the node has the field.
   * @param string|null $value
   *   The stored date string, or NULL for an empty field.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider publishDateProvider
   * @covers ::cellValue
   */
  public function testPublishDateCell(bool $has_field, ?string $value, string $expected): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('field_publish_date')->willReturn($has_field);
    if ($has_field) {
      $node->method('get')->with('field_publish_date')->willReturn((object) ['value' => $value]);
    }

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame(
      $expected,
      $method->invoke(NULL, $node, 'field_publish_date', $this->dateFormatter())
    );
  }

  /**
   * Provides resource publication date states and expected cell output.
   *
   * @return array
   *   Cases: [has_field, stored value, expected].
   */
  public static function publishDateProvider(): array {
    return [
      'date present' => [TRUE, '2026-04-01', '2026-04-01'],
      'field empty' => [TRUE, NULL, ''],
      'field absent' => [FALSE, NULL, ''],
    ];
  }

  /**
   * Tests a date cell is sanitised like every other cell.
   *
   * Guards the AC that both new columns pass through sanitizeCell(), so a date
   * value can never be read as a spreadsheet formula.
   *
   * @covers ::getRow
   */
  public function testDateCellIsSanitised(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('label')->willReturn('A resource');
    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn('/resource/a-resource');
    $node->method('toUrl')->willReturn($url);
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('hasField')->willReturnMap([
      ['field_login_required', FALSE],
      ['field_publish_date', TRUE],
      ['field_tags', FALSE],
      ['field_audience', FALSE],
      ['field_custom_vocab', FALSE],
      ['field_category', FALSE],
    ]);
    // A leading "-" would otherwise be evaluated as a formula by Excel.
    $node->method('get')->with('field_publish_date')
      ->willReturn((object) ['value' => '-2026-04-01']);

    $row = ContentExportBuilder::getRow($node, 'resource', $this->dateFormatter());
    $this->assertSame("'-2026-04-01", $row[1]);
  }

  /**
   * Tests Updated and Last Updated By close every row, with the screen headers.
   *
   * They come after every column earlier exports already had, so a spreadsheet
   * built against those keeps its column positions.
   *
   * @param string $bundle
   *   The node bundle machine name.
   * @param string $updated_key
   *   The field the bundle's Manage screen renders its Updated column from.
   *
   * @dataProvider updatedColumnProvider
   * @covers ::getColumns
   */
  public function testUpdatedColumnsCloseEveryRow(string $bundle, string $updated_key): void {
    $columns = ContentExportBuilder::getColumns($bundle);
    $this->assertSame(
      [$updated_key => 'Updated', 'revision_uid' => 'Last Updated By'],
      array_slice($columns, -2, 2, TRUE)
    );
  }

  /**
   * Provides every bundle and the field its Updated column reads.
   *
   * Manage Profiles renders Updated from the node's changed time; the other
   * four Manage views render the current revision's creation time.
   *
   * @return array
   *   Cases: [bundle, Updated column key].
   */
  public static function updatedColumnProvider(): array {
    return [
      'pages' => ['page', 'revision_timestamp'],
      'posts' => ['post', 'revision_timestamp'],
      'events' => ['event', 'revision_timestamp'],
      'profiles' => ['profile', 'changed'],
      'resources' => ['resource', 'revision_timestamp'],
    ];
  }

  /**
   * Tests the Updated cell renders a sortable date and time.
   *
   * @param string $key
   *   The Updated column key.
   * @param int $timestamp
   *   The stored timestamp.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider updatedProvider
   * @covers ::cellValue
   * @covers ::updated
   */
  public function testUpdatedCell(string $key, int $timestamp, string $expected): void {
    $node = $this->createMock(NodeInterface::class);
    $getter = $key === 'changed' ? 'getChangedTime' : 'getRevisionCreationTime';
    $node->method($getter)->willReturn($timestamp);

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke(NULL, $node, $key, $this->dateFormatter()));
  }

  /**
   * Provides Updated timestamps and their expected cell output.
   *
   * @return array
   *   Cases: [column key, timestamp, expected].
   */
  public static function updatedProvider(): array {
    return [
      'revision time' => ['revision_timestamp', 1707058800, '2024-02-04 10:00'],
      'changed time' => ['changed', 1707058800, '2024-02-04 10:00'],
      'afternoon uses the 24-hour clock' => ['revision_timestamp', 2125173600, '2037-05-05 18:00'],
      // 04:59 UTC on 4 February, so a UTC render would land on the wrong day.
      'site timezone, not UTC' => ['revision_timestamp', 1707022740, '2024-02-03 23:59'],
      'unset revision time' => ['revision_timestamp', 0, ''],
      'unset changed time' => ['changed', 0, ''],
    ];
  }

  /**
   * Tests the Last Updated By cell, including a deleted account.
   *
   * @param string|null $display_name
   *   The revision author's display name, or NULL when the account no longer
   *   exists.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider lastUpdatedByProvider
   * @covers ::cellValue
   */
  public function testLastUpdatedByCell(?string $display_name, string $expected): void {
    $user = NULL;
    if ($display_name !== NULL) {
      $user = $this->createMock(UserInterface::class);
      $user->method('getDisplayName')->willReturn($display_name);
    }
    $node = $this->createMock(NodeInterface::class);
    $node->method('getRevisionUser')->willReturn($user);

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke(NULL, $node, 'revision_uid', $this->dateFormatter()));
  }

  /**
   * Provides revision authors and their expected cell output.
   *
   * @return array
   *   Cases: [display name or NULL, expected].
   */
  public static function lastUpdatedByProvider(): array {
    return [
      'account exists' => ['abc12', 'abc12'],
      'account deleted' => [NULL, ''],
    ];
  }

  /**
   * Tests both Updated cells are sanitised like every other cell.
   *
   * The display name is the realistic formula-injection vector: a name
   * beginning with "=" must reach the spreadsheet as text.
   *
   * @covers ::getRow
   */
  public function testUpdatedCellsAreSanitised(): void {
    $user = $this->createMock(UserInterface::class);
    $user->method('getDisplayName')->willReturn('=HYPERLINK("http://example.com")');

    $node = $this->createMock(NodeInterface::class);
    $node->method('label')->willReturn('A page');
    $url = $this->createMock(Url::class);
    $url->method('toString')->willReturn('/a-page');
    $node->method('toUrl')->willReturn($url);
    $node->method('isPublished')->willReturn(TRUE);
    $node->method('hasField')->willReturn(FALSE);
    $node->method('getRevisionCreationTime')->willReturn(1707058800);
    $node->method('getRevisionUser')->willReturn($user);

    $row = ContentExportBuilder::getRow($node, 'page', $this->dateFormatter());
    $this->assertSame(
      ['2024-02-04 10:00', '\'=HYPERLINK("http://example.com")'],
      array_slice($row, -2)
    );
  }

  /**
   * Builds a date formatter that renders in the site timezone.
   *
   * Mirrors the platform's system.date settings: America/New_York, with
   * per-user timezones off. Unit tests get no container, so the two event date
   * formats are resolved from their known config patterns.
   *
   * @return \Drupal\Core\Datetime\DateFormatterInterface
   *   A date formatter test double.
   */
  protected function dateFormatter(): DateFormatterInterface {
    $patterns = [
      'event_date_only' => 'l, F jS, Y',
      'event_time_only' => 'g:i a T',
    ];
    $formatter = $this->createMock(DateFormatterInterface::class);
    $formatter->method('format')->willReturnCallback(
      function ($timestamp, $type = 'medium', $format = '', $timezone = NULL) use ($patterns) {
        $date = new \DateTime('@' . $timestamp);
        $date->setTimezone(new \DateTimeZone($timezone ?? 'America/New_York'));
        return $date->format($patterns[$type] ?? $format);
      }
    );
    return $formatter;
  }

  /**
   * Tests the CAS Protected cell renders the login-required flag as Yes/No.
   *
   * @param bool $has_field
   *   Whether the node has the field_login_required field.
   * @param mixed $value
   *   The stored boolean value when the field is present.
   * @param string $expected
   *   The expected cell output.
   *
   * @dataProvider casProtectedProvider
   * @covers ::cellValue
   */
  public function testCasProtectedCell(bool $has_field, $value, string $expected): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('field_login_required')->willReturn($has_field);
    if ($has_field) {
      // NodeInterface::get() has no return-type declaration, so a lightweight
      // object exposing ->value is enough to exercise the cell logic.
      $node->method('get')->with('field_login_required')->willReturn((object) ['value' => $value]);
    }

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame($expected, $method->invoke(NULL, $node, 'cas_protected', $this->dateFormatter()));
  }

  /**
   * Tests taxonomy cells join term names with ", " (matches on-screen).
   *
   * The Manage views render multi-value taxonomy columns comma-separated, so
   * the CSV export uses the same separator instead of a semicolon.
   *
   * @covers ::cellValue
   */
  public function testTaxonomyCellJoinsTermsWithComma(): void {
    $term_a = $this->createMock(EntityInterface::class);
    $term_a->method('label')->willReturn('Alpha');
    $term_b = $this->createMock(EntityInterface::class);
    $term_b->method('label')->willReturn('Beta');

    $field_list = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $field_list->method('referencedEntities')->willReturn([$term_a, $term_b]);

    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('field_tags')->willReturn(TRUE);
    $node->method('get')->with('field_tags')->willReturn($field_list);

    $method = new \ReflectionMethod(ContentExportBuilder::class, 'cellValue');
    $method->setAccessible(TRUE);
    $this->assertSame('Alpha, Beta', $method->invoke(NULL, $node, 'field_tags', $this->dateFormatter()));
  }

  /**
   * Provides login-required states and their expected cell output.
   *
   * @return array
   *   Cases: [has_field, value, expected].
   */
  public static function casProtectedProvider(): array {
    return [
      'protected on' => [TRUE, '1', 'Yes'],
      'protected off' => [TRUE, '0', 'No'],
      'field absent' => [FALSE, NULL, 'No'],
    ];
  }

}
