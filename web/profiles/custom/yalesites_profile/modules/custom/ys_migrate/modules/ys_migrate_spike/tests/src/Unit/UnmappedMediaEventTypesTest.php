<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\State\StateInterface;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use Drupal\Tests\UnitTestCase;
use Drupal\ys_embed\Plugin\EmbedSource\SoundCloud;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\SmartDate;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap;
use Drupal\ys_migrate_spike\Plugin\migrate\source\SpikeEvents;

/**
 * Media items and event-like types (ruling 2026-12-18, d7-migration#44).
 *
 * Fixtures are the types and real D7 fields the unmigrated-content audit
 * counted as media items and event-like items on the moving sites, and
 * look-alikes from other kinds.
 *
 * @group ys_migrate_spike
 */
class UnmappedMediaEventTypesTest extends UnitTestCase {

  /**
   * The audit's media types land in the media rule, by kind.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::mediaKind
   */
  public function testAuditMediaTypes(): void {
    $video = ['body' => 'text_with_summary', 'field_date' => 'datetime', 'field_video' => 'video_embed_field', 'field_featured' => 'list_boolean'];
    $this->assertSame('video', TypeMap::recoveryRule('video', $video));
    $this->assertSame('video', TypeMap::recoveryRule('multimedia', ['body' => 'text_with_summary', 'field_media' => 'text_long', 'field_video' => 'video_embed_field']));
    // yalesite373: SoundCloud and YouTube items in one type are videos (the
    // audio still comes, per item).
    $this->assertSame('video', TypeMap::recoveryRule('multimedia', ['field_soundcloud_embed_file' => 'soundcloud', 'field_video' => 'video_embed_field']));
    $this->assertSame('video', TypeMap::recoveryRule('ej_videos', ['field_embed_youtube' => 'video_embed_field', 'field_podcast' => 'file']));
    $this->assertSame('video', TypeMap::recoveryRule('faculty_video', ['body' => 'text_with_summary']));
    $this->assertSame('video', TypeMap::recoveryRule('video_files', ['body' => 'text_with_summary', 'field_video_file' => 'file']));
    $this->assertSame('video', TypeMap::recoveryRule('recording_classroom_sessions', ['body' => 'text_with_summary', 'field_subtitle' => 'text']));
    $this->assertSame('podcast', TypeMap::recoveryRule('podcast', ['body' => 'text_with_summary', 'field_soundcloud_url' => 'soundcloud', 'field_photo_thumbnail' => 'image']));
    foreach ([
      'image_upload' => ['field_image' => 'image'],
      'gallery_image' => ['field_my_gallery_image' => 'image'],
      'group_photo' => ['body' => 'text_with_summary', 'field_photo' => 'image', 'field_year' => 'text'],
      'image' => ['field_image_upload' => 'image'],
      'ej_conference_gallery' => ['field_images' => 'image', 'field_gallery_link' => 'link_field'],
      'digital_display_flyer' => ['field_flyer_image' => 'image'],
      'upload_colorbox_images_pdfs' => ['field_event_image' => 'image', 'field_pdf_upload' => 'file'],
      'poster_upload' => [],
      'slideshow_image' => ['field_image' => 'image'],
      'image_gallery' => ['field_image_gallery_image' => 'image'],
      'image_for_colorbox' => ['field_image' => 'image'],
      'budget_gallery' => ['field_budget_image' => 'image'],
    ] as $type => $fields) {
      $this->assertSame('photo', TypeMap::recoveryRule($type, $fields), $type);
    }
  }

  /**
   * Homepage image pieces are fragments, not photo items.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   */
  public function testFragmentsAreNotMedia(): void {
    foreach (['slider_image', 'cover_image', 'signage_image_slide', 'image_grid_items', 'parallax_bg_image', 'carousel_image',
      'home_page_slideshow', 'header_image', 'feature_carousel', 'instagram_media_item',
    ] as $type) {
      $this->assertNotContains(TypeMap::recoveryRule($type, ['field_image' => 'image']), ['video', 'podcast', 'photo'], $type);
    }
  }

  /**
   * Event-like types with a real date field are events; free text stays pages.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRule
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::eventDateField
   */
  public function testEventLikeTypes(): void {
    $talk = ['body' => 'text_with_summary', 'field_speaker' => 'text', 'field_date_time_of_talk' => 'datetime', 'field_date_time_of_talk_2' => 'datetime'];
    $this->assertSame('event', TypeMap::recoveryRule('talk', $talk));
    $this->assertSame('field_date_time_of_talk', TypeMap::eventDateField($talk));
    $family = ['body' => 'text_with_summary', 'field_event_time_0' => 'datetime', 'field_location' => 'location'];
    $this->assertSame('event', TypeMap::recoveryRule('family_event', $family));
    $this->assertSame('field_event_time_0', TypeMap::eventDateField($family));
    // yalesite695: a text date beside a real one; the real one wins.
    $lecture = ['field_human_readable_date' => 'text', 'field_human_readable_time' => 'text', 'field_event_lecture_date' => 'datetime'];
    $this->assertSame('event', TypeMap::recoveryRule('event_lecture_', $lecture));
    $this->assertSame('field_event_lecture_date', TypeMap::eventDateField($lecture));
    $this->assertSame('field_start_date', TypeMap::eventDateField(['field_end_date' => 'datetime', 'field_start_date' => 'datetime']));
    foreach ([
      'lectures_colloquium' => ['field_lecture_colloquium_date' => 'datetime', 'field_lecture_colloquium_time' => 'text'],
      'talks' => ['field_talks_date_and_time' => 'datetime'],
      'er_m_events' => ['field_event_time' => 'datetime'],
      'affiliated_events' => ['field_event_time' => 'datetime'],
      'event_around_town' => ['field_start_date' => 'datetime'],
      'new_event' => ['field_event_time' => 'datetime'],
      'conference_breakout_session' => ['field_time' => 'datetime'],
    ] as $type => $fields) {
      $this->assertSame('event', TypeMap::recoveryRule($type, $fields), $type);
    }
    // The date as text, or inside a field collection: pages, as catalog
    // records (an event-like name never falls to "no rule").
    foreach ([
      'speaker_series' => ['field_series_dates' => 'text'],
      'seminars_lectures_events' => ['field_event_information' => 'field_collection'],
      'conferences' => ['field_link_to_external_story' => 'link_field'],
      'series' => ['field_news_image' => 'image'],
    ] as $type => $fields) {
      $this->assertSame('catalog', TypeMap::recoveryRule($type, $fields), $type);
    }
    $this->assertTrue(TypeMap::eventLike('speaker_series'));
    $this->assertFalse(TypeMap::eventLike('home_page_event_block'));
  }

  /**
   * Each type lands in one rule; earlier rules keep theirs.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\TypeMap::recoveryRules
   */
  public function testPrecedence(): void {
    $types = ['speaker' => 201, 'elti_news' => 207, 'video' => 20, 'podcast' => 45, 'image_upload' => 9, 'talks' => 68,
      'speaker_series' => 17, 'publication' => 40, 'organization' => 10, 'event' => 5,
    ];
    $fields = ['video' => ['field_video' => 'video_embed_field'], 'talks' => ['field_talks_date_and_time' => 'datetime']];
    $this->assertSame([
      'speaker' => 'people',
      'elti_news' => 'news',
      'video' => 'video',
      'podcast' => 'podcast',
      'image_upload' => 'photo',
      'talks' => 'event',
      'speaker_series' => 'catalog',
      'publication' => 'resource',
      'organization' => 'catalog',
    ], TypeMap::recoveryRules($types, $fields, ['event']));
  }

  /**
   * Audio files go in an Audio Player, video files are listed, others not.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::mediaFileKind
   */
  public function testMediaFileKind(): void {
    $this->assertSame('audio', D7Context::mediaFileKind('public://podcasts/Episode 1.MP3'));
    $this->assertSame('audio', D7Context::mediaFileKind('public://a/b.m4a'));
    $this->assertSame('video', D7Context::mediaFileKind('public://videos/talk.mp4'));
    $this->assertSame('video', D7Context::mediaFileKind('public://videos/old.mov'));
    $this->assertNull(D7Context::mediaFileKind('public://docs/slides.pdf'));
    $this->assertNull(D7Context::mediaFileKind('public://img/photo.jpg'));
  }

  /**
   * A SoundCloud link becomes the embed code ys_embed's SoundCloud takes.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::soundcloudTrack
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\D7Context::soundcloudEmbedCode
   */
  public function testSoundcloudEmbed(): void {
    // SoundCloud's oEmbed answer encodes the API URL.
    $oembed = '<iframe width="100%" height="400" scrolling="no" frameborder="no" src="https://w.soundcloud.com/player/?visual=true&url=https%3A%2F%2Fapi.soundcloud.com%2Ftracks%2F574203321&show_artwork=true"></iframe>';
    $this->assertSame(['tracks', '574203321'], D7Context::soundcloudTrack($oembed));
    $this->assertSame(['playlists', '12'], D7Context::soundcloudTrack('src="https://w.soundcloud.com/player/?url=https://api.soundcloud.com/playlists/12"'));
    $this->assertNull(D7Context::soundcloudTrack('<p>No player</p>'));
    $code = D7Context::soundcloudEmbedCode('tracks', '574203321', 'What are "opportunity zones"?');
    $pattern = (new \ReflectionClass(SoundCloud::class))->getStaticPropertyValue('pattern');
    $this->assertSame(1, preg_match($pattern, $code, $m));
    $this->assertSame('574203321', $m['track_id']);
    $this->assertSame('tracks', $m['track_or_playlist']);
  }

  /**
   * The events source reads D7 events plus the types mapped to events.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\source\SpikeEvents::nodeTypes
   */
  public function testEventsSourceTypes(): void {
    $this->assertSame(['event'], SpikeEvents::nodeTypes(['news' => 'post', 'course' => 'page']));
    $this->assertSame(['event', 'family_event', 'talks'], SpikeEvents::nodeTypes(['family_event' => 'event', 'video' => 'page', 'talks' => 'event']));
  }

  /**
   * An event-like item starts at its type's own date field.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\SmartDate::transform
   */
  public function testEventLikeStartsAtItsDateField(): void {
    $state = $this->createMock(StateInterface::class);
    $state->method('get')->willReturnCallback(static fn($key, $default = NULL) => $key === 'ys_migrate_spike.event_date_fields' ? ['talk' => 'field_date_time_of_talk'] : $default);
    $container = new ContainerBuilder();
    $container->set('state', $state);
    \Drupal::setContainer($container);
    $row = $this->createMock(Row::class);
    $row->method('getSourceProperty')->willReturnMap([
      ['type', 'talk'],
      ['field_date_time_of_talk', [['value' => '2021-02-01 16:00:00', 'value2' => '2021-02-01 17:30:00']]],
      ['field_event_time', NULL],
    ]);
    $plugin = new SmartDate(['timezone' => 'America/New_York', 'field' => 'field_event_time', 'fields' => ['field_event_time', 'field_date'], 'type_date_field' => TRUE], 'spike_smartdate', []);
    $out = $plugin->transform(NULL, $this->createMock(MigrateExecutableInterface::class), $row, 'field_event_date');
    $this->assertCount(1, $out);
    $this->assertSame((new \DateTime('2021-02-01 16:00:00', new \DateTimeZone('America/New_York')))->getTimestamp(), $out[0]['value']);
    $this->assertSame(90, $out[0]['duration']);
  }

  /**
   * A list of video or podcast pages is a Pages View of their Category.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::mediaListParams
   */
  public function testMediaListParams(): void {
    $p = json_decode(HtmlToLayoutBuilder::mediaListParams('7', 268), TRUE);
    $this->assertSame(['page'], $p['filters']['types']);
    $this->assertSame([7], $p['filters']['terms_include']);
    $this->assertSame('card', $p['view_mode']);
    $this->assertSame('pager', $p['display']);
    $this->assertSame(20, $p['limit']);
    $this->assertSame('title:ASC', $p['sort_by']);
    $this->assertSame('all', json_decode(HtmlToLayoutBuilder::mediaListParams('7', 6), TRUE)['display']);
  }

}
