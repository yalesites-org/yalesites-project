<?php

namespace Drupal\Tests\ys_migrate_spike\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder;

/**
 * Loop cycle 3 (EPE): a video's D7 thumbnail file as a site src.
 *
 * @group ys_migrate_spike
 */
class VideoThumbTeaserTest extends UnitTestCase {

  /**
   * Public D7 file URIs become /sites/default/files srcs.
   *
   * @covers \Drupal\ys_migrate_spike\Plugin\migrate\process\spike\HtmlToLayoutBuilder::publicUriSrc
   */
  public function testPublicUriSrc(): void {
    $this->assertSame('/sites/default/files/video_embed_field_thumbnails/youtube/45hMNGTlaIs.jpg', HtmlToLayoutBuilder::publicUriSrc('public://video_embed_field_thumbnails/youtube/45hMNGTlaIs.jpg'));
    $this->assertSame('/sites/default/files/a%20b/c.jpg', HtmlToLayoutBuilder::publicUriSrc('public://a b/c.jpg'));
    $this->assertNull(HtmlToLayoutBuilder::publicUriSrc('private://x.jpg'));
    $this->assertNull(HtmlToLayoutBuilder::publicUriSrc('public://../etc/passwd'));
    $this->assertNull(HtmlToLayoutBuilder::publicUriSrc(''));
  }

}
