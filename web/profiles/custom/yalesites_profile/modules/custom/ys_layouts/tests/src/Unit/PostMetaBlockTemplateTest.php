<?php

namespace Drupal\Tests\ys_layouts\Unit;

use Drupal\Tests\UnitTestCase;
use Twig\Environment;
use Twig\Loader\ChainLoader;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * Tests that the Post byline template escapes plain-text author names.
 *
 * The template joins author names with the raw filter. Linked authors come
 * from an atomic component that returns safe markup, but the plain-text
 * Author field is typed by editors and must be escaped before the join.
 *
 * @group ys_layouts
 */
class PostMetaBlockTemplateTest extends UnitTestCase {

  /**
   * Renders the real template with atomic includes stubbed out.
   */
  protected function render(array $post_authors): string {
    $stubs = new ArrayLoader([
      '@atoms/controls/text-link/yds-text-link.twig' => '<a href="{{ link__url }}" data-linked-author="true">{{ link__content }}</a>',
      '@atoms/date-time/yds-date-time.twig' => '',
      '@molecules/read-time/yds-read-time.twig' => '',
      '@molecules/page-title/yds-page-title.twig' => '<div class="meta">{{ page_title__meta|raw }}</div>',
    ]);
    $files = new FilesystemLoader([dirname(__DIR__, 3) . '/templates']);
    $twig = new Environment(new ChainLoader([$stubs, $files]), ['autoescape' => 'html']);
    $twig->addFunction(new TwigFunction('attach_library', fn () => ''));
    $twig->addFunction(new TwigFunction('drupal_entity', fn ($type = NULL, $id = NULL, $checkAccess = TRUE) => ''));

    return $twig->render('ys-post-meta-block.html.twig', [
      'label' => 'A post',
      'post_authors' => $post_authors,
      'date_formatted' => '2023-05-24',
      'show_read_time' => FALSE,
      'show_social_media_sharing_links' => FALSE,
    ]);
  }

  /**
   * Plain-text authors containing HTML are printed as text.
   */
  public function testPlainTextAuthorIsEscaped(): void {
    $html = $this->render([
      ['title' => '<b id="xss">x</b>', 'url' => NULL, 'isLink' => FALSE],
    ]);
    $this->assertStringNotContainsString('<b id="xss">', $html);
    $this->assertStringContainsString('&lt;b id=&quot;xss&quot;&gt;x&lt;/b&gt;', $html);
  }

  /**
   * Escaping applies on the two-author and many-author branches too.
   */
  public function testEveryJoinBranchEscapes(): void {
    $evil = ['title' => '<i>y</i>', 'url' => NULL, 'isLink' => FALSE];
    $link = ['title' => 'Ann', 'url' => '/ann', 'isLink' => TRUE];
    foreach ([[$evil, $link], [$evil, $link, $link]] as $authors) {
      $html = $this->render($authors);
      $this->assertStringNotContainsString('<i>y</i>', $html);
      $this->assertStringContainsString('&lt;i&gt;y&lt;/i&gt;', $html);
    }
  }

  /**
   * Linked authors keep their link markup.
   */
  public function testLinkedAuthorsStillRenderAsLinks(): void {
    $html = $this->render([
      ['title' => 'Ann', 'url' => '/ann', 'isLink' => TRUE],
      ['title' => 'Bo', 'url' => '/bo', 'isLink' => TRUE],
    ]);
    $this->assertStringContainsString('<a href="/ann" data-linked-author="true">Ann</a>', $html);
    $this->assertStringContainsString('<a href="/bo" data-linked-author="true">Bo</a>', $html);
  }

}
