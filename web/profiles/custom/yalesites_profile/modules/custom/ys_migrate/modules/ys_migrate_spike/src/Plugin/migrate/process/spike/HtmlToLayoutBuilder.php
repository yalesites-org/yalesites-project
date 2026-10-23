<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

use Drupal\block_content\BlockContentInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * SPIKE: turns D7 body HTML into a YaleSites page layout.
 *
 * Throwaway code for the rotc.yale.edu migration spike and the HTML pattern
 * board. It is not a decision on migration mechanism
 * (yalesites-org/YaleSites-Internal#1561) or on converter architecture.
 *
 * The body is cleaned (h1 shift, bold-only paragraphs to headings, definition
 * lists, accordion shortcodes) and then split, in document order, into parts.
 * Each part becomes one or more blocks; layout tables and div columns become
 * column sections between one-column sections. Every rule below cites the
 * ruling that set it: "spike" (rotc review board) or "pattern" (HTML pattern
 * board, 2026-10-23). Anything it can't place is a migrate message, never a
 * silent drop.
 *
 * Usage:
 * @code
 * layout_builder__layout:
 *   plugin: spike_html_to_layout_builder
 *   source: body/0/value
 *   file_dest_dir: d7
 *   front_page_nid: 1
 * @endcode
 */
#[MigrateProcess(id: 'spike_html_to_layout_builder')]
class HtmlToLayoutBuilder extends ProcessPluginBase implements ContainerFactoryPluginInterface {

  /**
   * Tags kept inside text blocks; everything else is unwrapped (content kept).
   *
   * Mirrors what basic_html allows, so what the migration writes is what an
   * editor would see after saving.
   */
  private const KEEP_TAGS = [
    'p', 'br', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'a', 'strong',
    'em', 'b', 'i', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'th', 'td',
    'span', 'sup', 'sub', 'cite', 'code', 'pre', 'caption',
  ];

  /**
   * Elements that can't be carried over. Pattern ruling: drop and report.
   */
  private const UNSUPPORTED_TAGS = ['script', 'object', 'embed', 'video', 'audio', 'form', 'noscript'];

  /**
   * Embed hosts YaleSites' ys_embed sources accept (YouTube/Vimeo go to video).
   */
  private const EMBED_HOSTS = [
    'google.com', 'calendar.google.com', 'forms.office.com', 'forms.microsoft.com', 'qualtrics.com',
    'powerbi.com', 'soundcloud.com', 'jwplayer.com', 'jwplatform.com', 'instagram.com', 'twitter.com',
    'x.com', 'bsky.app', 'localist.com', 'events.yale.edu', '25live.collegenet.com', 'github.com',
  ];

  /**
   * Document extensions that ys_core's getUrlType() shows as downloads.
   */
  private const DOC_EXT = 'pdf|docx?|xlsx?|pptx?|zip|csv|rtf|xml';

  /**
   * Blocks the column layouts accept (page allow-lists); others are downgraded.
   */
  private const COLUMN_SAFE = ['text', 'image', 'embed', 'video', 'divider', 'unsupported', 'embed_unsupported'];

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly UuidInterface $uuid,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self($configuration, $plugin_id, $plugin_definition,
      $container->get('entity_type.manager'), $container->get('uuid'));
  }

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property): array {
    $this->executable = $migrate_executable;
    $parts = self::splitHtml((string) $value, $this->destDir());
    $content_sections = [];
    $current = [];
    foreach ($parts as $part) {
      $cells = $part['type'] === 'columns' ? $part['cells'] : NULL;
      if ($cells && in_array(count($cells), [2, 3], TRUE)) {
        // Pattern ruling: layout tables and div columns become column sections.
        if ($current) {
          $content_sections[] = ['layout' => 'layout_onecol', 'regions' => ['content' => $current]];
          $current = [];
        }
        $names = ['content_primary', 'content_secondary', 'content_tertiary'];
        $regions = [];
        foreach ($cells as $i => $cell_parts) {
          $regions[$names[$i]] = [];
          foreach ($cell_parts as $cp) {
            array_push($regions[$names[$i]], ...$this->blocksFor($cp, TRUE));
          }
        }
        $content_sections[] = [
          'layout' => count($cells) === 2 ? 'ys_layout_two_column_50_50' : 'ys_layout_three_column_33_33_33',
          'regions' => $regions,
        ];
        continue;
      }
      if ($cells) {
        // One cell, or more than three: flatten in order.
        foreach ($cells as $cell_parts) {
          foreach ($cell_parts as $cp) {
            array_push($current, ...$this->blocksFor($cp, FALSE));
          }
        }
        continue;
      }
      array_push($current, ...$this->blocksFor($part, FALSE));
    }
    if ($current || !$content_sections) {
      $content_sections[] = ['layout' => 'layout_onecol', 'regions' => ['content' => $current]];
    }
    // Spike ruling: a page that ends on text gets bottom padding (text blocks
    // default to no padding and crowd the footer).
    $last_section = end($content_sections);
    $last_region = end($last_section['regions']);
    $last = $last_region ? end($last_region) : NULL;
    if ($last && $last->bundle() === 'text') {
      $last->set('field_padding_options', 'no_top');
      $last->save();
    }
    $is_front = ((string) $row->getSourceProperty('nid')) === (string) ($this->configuration['front_page_nid'] ?? '');
    return $this->pageSections($content_sections, $is_front);
  }

  /**
   * The executable, for migrate messages.
   */
  private ?MigrateExecutableInterface $executable = NULL;

  /**
   * Reports something the converter couldn't place (shown in migrate:messages).
   */
  private function report(string $message): void {
    $this->executable?->saveMessage($message, 3);
  }

  /**
   * The destination folder (under public://) migrated files live in.
   */
  private function destDir(): string {
    return trim($this->configuration['file_dest_dir'] ?? 'd7', '/');
  }

  /**
   * Turns one part into blocks. In columns, one-column-only blocks downgrade.
   *
   * @return \Drupal\block_content\BlockContentInterface[]
   *   The blocks, in order.
   */
  private function blocksFor(array $part, bool $in_columns): array {
    $type = $part['type'];
    if ($in_columns && !in_array($type, self::COLUMN_SAFE, TRUE)) {
      // Wrapped images, galleries and accordions only fit one-column sections.
      $part = match ($type) {
        'wrapped' => ['type' => 'flat_wrapped'] + $part,
        'gallery' => ['type' => 'flat_gallery'] + $part,
        'accordion' => ['type' => 'flat_accordion'] + $part,
        default => $part,
      };
      $type = $part['type'];
    }
    $blocks = [];
    switch ($type) {
      case 'text':
        $this->ensureDocuments($part['html']);
        $blocks[] = $this->textBlock($part['html']);
        break;

      case 'image':
        if ($media = $this->mediaForSrc($part['src'], $part['alt'])) {
          $fields = ['field_media' => ['target_id' => $media->id()]];
          if (!empty($part['caption'])) {
            $fields['field_text'] = [
              'value' => '<p>' . htmlspecialchars($part['caption'], ENT_NOQUOTES) . '</p>',
              'format' => 'restricted_html',
            ];
          }
          $blocks[] = $this->block('image', 'Image', $fields);
          if (!empty($part['link'])) {
            // Pattern ruling: a linked image becomes an Image plus a link.
            $label = $part['link_text'] ?: ($part['alt'] ?: 'Learn more');
            $blocks[] = $this->textBlock('<p><a href="' . htmlspecialchars($part['link'], ENT_QUOTES) . '">' . htmlspecialchars($label, ENT_NOQUOTES) . '</a></p>');
          }
        }
        else {
          $this->report("Image not found among migrated media: {$part['src']}");
        }
        break;

      case 'wrapped':
        // Spike + pattern rulings: floated images become Wrapped Image. The
        // block has no size dial, so small images can't be kept small (noted).
        if ($media = $this->mediaForSrc($part['src'], $part['alt'])) {
          $blocks[] = $this->block('wrapped_image', 'Wrapped Image', [
            'field_media' => ['target_id' => $media->id()],
            'field_text' => ['value' => $part['html'], 'format' => 'basic_html'],
            'field_style_position' => $part['position'] === 'right' ? 'right' : 'left',
            'field_style_variation' => 'floated',
          ]);
        }
        else {
          $this->report("Wrapped image not found among migrated media: {$part['src']}");
          if ($part['html'] !== '') {
            $blocks[] = $this->textBlock($part['html']);
          }
        }
        break;

      case 'flat_wrapped':
        array_push($blocks, ...$this->blocksFor(['type' => 'image', 'src' => $part['src'], 'alt' => $part['alt']], TRUE));
        if ($part['html'] !== '') {
          $blocks[] = $this->textBlock($part['html']);
        }
        break;

      case 'gallery':
        // Pattern ruling: several images together become a Gallery block.
        $items = [];
        foreach ($part['images'] as $img) {
          if ($media = $this->mediaForSrc($img['src'], $img['alt'])) {
            $items[] = $this->paragraph('gallery_item', ['field_media' => ['target_id' => $media->id()]]);
          }
          else {
            $this->report("Gallery image not found among migrated media: {$img['src']}");
          }
        }
        if ($items) {
          $blocks[] = $this->block('gallery', 'Gallery', ['field_gallery_items' => $items]);
        }
        break;

      case 'flat_gallery':
        foreach ($part['images'] as $img) {
          array_push($blocks, ...$this->blocksFor(['type' => 'image'] + $img, TRUE));
        }
        break;

      case 'accordion':
      case 'flat_accordion':
        // Pattern ruling: accordion shortcodes become an Accordion block.
        if ($type === 'flat_accordion') {
          foreach ($part['items'] as $item) {
            $blocks[] = $this->textBlock('<h3>' . htmlspecialchars($item['heading'], ENT_NOQUOTES) . '</h3>' . $item['html']);
          }
          break;
        }
        $items = [];
        foreach ($part['items'] as $item) {
          $text = $this->paragraph('text', ['field_text' => ['value' => $item['html'], 'format' => 'basic_html']]);
          $items[] = $this->paragraph('accordion_item', [
            'field_heading' => ['value' => $item['heading'], 'format' => 'heading_html'],
            'field_content' => [$text],
          ]);
        }
        if ($items) {
          $blocks[] = $this->block('accordion', 'Accordion', ['field_accordion_items' => $items]);
        }
        break;

      case 'divider':
        // Pattern ruling: <hr> becomes a Divider block.
        $blocks[] = $this->block('divider', 'Divider', []);
        break;

      case 'video':
        if (!self::videoExists($part['url'])) {
          // Spike ruling: dead videos are skipped and reported.
          $this->report("Video no longer exists, skipped: {$part['url']}");
          break;
        }
        $blocks[] = $this->videoBlock($part['url']);
        break;

      case 'embed':
        // Pattern ruling: supported embeds become an Embed block.
        if ($block = $this->embedBlock($part['code'])) {
          $blocks[] = $block;
          break;
        }
        $this->report("Embed didn't match a ys_embed source, flagged for the embed audit: {$part['src']}");
        $blocks[] = $this->placeholder($part['src']);
        break;

      case 'embed_unsupported':
        // Pattern ruling: unsupported embeds are flagged for the embed audit.
        $this->report("Unsupported embed flagged for the embed audit ({$part['host']}): {$part['src']}");
        $blocks[] = $this->placeholder($part['src']);
        break;

      case 'unsupported':
        // Pattern ruling: scripts, Flash and objects are dropped and reported.
        $this->report("Dropped <{$part['tag']}>: {$part['detail']}");
        break;
    }
    return $blocks;
  }

  /**
   * Splits body HTML into ordered parts.
   *
   * @return array<int, array<string, mixed>>
   *   Parts: text, image, wrapped, gallery, video, embed, embed_unsupported,
   *   divider, accordion, columns (cells of parts) or unsupported.
   */
  public static function splitHtml(string $html, string $dest_dir = 'd7'): array {
    if (trim($html) === '') {
      return [];
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="spike-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('spike-root') ?? $doc->documentElement;

    self::shiftH1($doc, $root);
    self::boldParagraphsToHeadings($doc, $root);
    self::definitionLists($doc, $root);

    $pieces = [];
    $children = iterator_to_array($root->childNodes);
    for ($i = 0; $i < count($children); $i++) {
      $child = $children[$i];
      // Pattern ruling: [accordion] ... [/accordion] shortcodes become an
      // Accordion block, one item per <h3>.
      if ($child instanceof \DOMElement && preg_match('/^\[accordion[^\]]*\]$/i', trim($child->textContent))) {
        $items = [];
        for ($i++; $i < count($children); $i++) {
          $node = $children[$i];
          if ($node instanceof \DOMElement && preg_match('/^\[\/accordion\]$/i', trim($node->textContent))) {
            break;
          }
          if ($node instanceof \DOMElement && in_array(strtolower($node->tagName), ['h2', 'h3', 'h4'], TRUE)) {
            $items[] = ['heading' => trim(preg_replace('/\s+/u', ' ', $node->textContent)), 'html' => ''];
            continue;
          }
          if (!$items) {
            $items[] = ['heading' => 'More', 'html' => ''];
          }
          foreach (self::walk($node, $dest_dir) as $p) {
            if ($p['type'] === 'text') {
              $items[count($items) - 1]['html'] .= $p['html'];
            }
          }
        }
        $items = array_map(static fn($it) => [
          'heading' => $it['heading'],
          'html' => trim($it['html']),
        ], $items);
        $items = array_values(array_filter($items, static fn($it) => $it['heading'] !== '' || $it['html'] !== ''));
        $pieces[] = ['type' => 'accordion', 'items' => $items];
        continue;
      }
      array_push($pieces, ...self::walk($child, $dest_dir));
    }
    return self::mergeText($pieces);
  }

  /**
   * Merges neighbouring text pieces; floated images absorb the text after them.
   */
  private static function mergeText(array $pieces): array {
    $parts = [];
    $text = '';
    $flush = static function () use (&$text, &$parts): void {
      $clean = trim(preg_replace('/(<p>\s*(&nbsp;|\x{00a0})?\s*<\/p>\s*)+/u', '', $text) ?? '');
      if ($clean !== '' && trim(html_entity_decode(strip_tags($clean)), " \t\n\r\0\x0B\u{00a0}") !== '') {
        $parts[] = ['type' => 'text', 'html' => $clean];
      }
      $text = '';
    };
    $wrap = NULL;
    foreach ($pieces as $piece) {
      if ($wrap !== NULL) {
        // Spike ruling: text after a wrapped image keeps wrapping until the
        // next heading or non-text piece.
        if ($piece['type'] === 'text' && !preg_match('/^\s*<h[2-6]/', $piece['html'])) {
          $wrap['html'] .= $piece['html'];
          continue;
        }
        $wrap['html'] = trim($wrap['html']);
        $parts[] = $wrap;
        $wrap = NULL;
      }
      if ($piece['type'] === 'text') {
        $text .= $piece['html'];
        continue;
      }
      $flush();
      if ($piece['type'] === 'wrapped') {
        $wrap = $piece;
        continue;
      }
      unset($piece['float']);
      $parts[] = $piece;
    }
    if ($wrap !== NULL) {
      $wrap['html'] = trim($wrap['html']);
      $parts[] = $wrap;
    }
    $flush();
    return $parts;
  }

  /**
   * Turns a DOM node into ordered pieces.
   *
   * @return array<int, array<string, mixed>>
   *   Pieces (text pieces carry an html fragment).
   */
  private static function walk(\DOMNode $node, string $dest_dir): array {
    if ($node instanceof \DOMText) {
      // Spike ruling: collapse whitespace; basic_html's filter_autop would
      // turn D7's "<br />\n" into two breaks.
      $text = preg_replace('/\s+/u', ' ', $node->wholeText);
      return [['type' => 'text', 'html' => htmlspecialchars($text, ENT_NOQUOTES)]];
    }
    if (!$node instanceof \DOMElement) {
      return [];
    }
    $tag = strtolower($node->tagName);

    if ($tag === 'hr') {
      return [['type' => 'divider']];
    }
    if ($tag === 'img') {
      return [self::imagePiece($node)];
    }
    if ($tag === 'iframe') {
      return [self::iframePiece($node)];
    }
    if (in_array($tag, self::UNSUPPORTED_TAGS, TRUE)) {
      return [[
        'type' => 'unsupported',
        'tag' => $tag,
        'detail' => (string) ($node->getAttribute('src') ?: $node->getAttribute('data') ?: substr(trim($node->textContent), 0, 80)),
      ],
      ];
    }
    if ($tag === 'br') {
      return [['type' => 'text', 'html' => '<br>']];
    }
    // Pattern ruling: several images together (3+, little text) -> Gallery.
    if (in_array($tag, ['p', 'div', 'td', 'figure'], TRUE) && ($gallery = self::galleryPiece($node))) {
      return [$gallery];
    }
    // Pattern ruling: layout tables and div columns -> column sections.
    if ($tag === 'table' && self::isLayoutTable($node)) {
      return self::tableColumns($node, $dest_dir);
    }
    if (in_array($tag, ['div', 'section'], TRUE) && ($cols = self::columnChildren($node))) {
      return [[
        'type' => 'columns',
        'cells' => array_map(
        static fn(\DOMElement $c) => self::mergeText(self::walkChildren($c, $dest_dir)), $cols),
      ],
      ];
    }
    // Pattern ruling: image with a caption -> Image block with its caption.
    if ($caption = self::captionPiece($node)) {
      return [$caption];
    }
    // Pattern ruling: a linked image -> Image block + a link below it.
    if ($tag === 'a' && ($img = self::soleImage($node)) && trim($node->textContent) === '') {
      return [
        self::imagePiece($img) + [
          'link' => (string) $node->getAttribute('href'),
          'link_text' => trim((string) $node->getAttribute('title')),
        ],
      ];
    }

    $children = self::walkChildren($node, $dest_dir);
    if (!in_array($tag, self::KEEP_TAGS, TRUE)) {
      return $children;
    }
    $attrs = '';
    if ($tag === 'a' && $node->hasAttribute('href')) {
      $attrs = ' href="' . htmlspecialchars(self::documentHref((string) $node->getAttribute('href'), $dest_dir), ENT_QUOTES) . '"';
    }
    if (in_array($tag, ['th', 'td'], TRUE)) {
      foreach (['colspan', 'rowspan'] as $a) {
        if ($node->hasAttribute($a)) {
          $attrs .= " $a=\"" . (int) $node->getAttribute($a) . '"';
        }
      }
    }
    // A floated image inside a paragraph: the paragraph wraps around it.
    $non_text = array_values(array_filter($children, static fn($c) => $c['type'] !== 'text'));
    if (count($non_text) === 1 && $non_text[0]['type'] === 'image' && !empty($non_text[0]['float'])) {
      $inner = trim(implode('', array_map(static fn($c) => $c['html'], array_filter($children, static fn($c) => $c['type'] === 'text'))));
      $img = $non_text[0];
      return [[
        'type' => 'wrapped',
        'src' => $img['src'],
        'alt' => $img['alt'],
        'position' => $img['float'],
        'html' => $inner === '' ? '' : "<$tag$attrs>$inner</$tag>",
      ],
      ];
    }
    // Wrap each run of text in this tag; other pieces pass through between.
    $out = [];
    $run = '';
    foreach ($children as $child) {
      if ($child['type'] === 'text') {
        $run .= $child['html'];
        continue;
      }
      if ($run !== '') {
        $out[] = ['type' => 'text', 'html' => "<$tag$attrs>$run</$tag>"];
        $run = '';
      }
      $out[] = $child;
    }
    if ($run !== '' || !$out) {
      $out[] = ['type' => 'text', 'html' => "<$tag$attrs>$run</$tag>"];
    }
    return $out;
  }

  /**
   * Walks an element's children.
   */
  private static function walkChildren(\DOMNode $node, string $dest_dir): array {
    $out = [];
    foreach (iterator_to_array($node->childNodes) as $child) {
      array_push($out, ...self::walk($child, $dest_dir));
    }
    return $out;
  }

  /**
   * An image piece, with float (left/right) when it floats.
   */
  private static function imagePiece(\DOMElement $img): array {
    $piece = [
      'type' => 'image',
      'src' => (string) $img->getAttribute('src'),
      'alt' => trim((string) $img->getAttribute('alt')),
    ];
    if ($float = self::floatOf($img)) {
      $piece['float'] = $float;
    }
    return $piece;
  }

  /**
   * An iframe piece: video, supported embed, or unsupported embed.
   */
  private static function iframePiece(\DOMElement $frame): array {
    $src = (string) $frame->getAttribute('src');
    if ($video = self::videoUrl($src)) {
      return ['type' => 'video', 'url' => $video];
    }
    $host = self::hostOf($src);
    foreach (self::EMBED_HOSTS as $ok) {
      if ($host === $ok || str_ends_with($host, '.' . $ok)) {
        return ['type' => 'embed', 'src' => $src, 'code' => $frame->ownerDocument->saveHTML($frame)];
      }
    }
    return ['type' => 'embed_unsupported', 'src' => $src, 'host' => $host];
  }

  /**
   * A gallery piece if the element holds 3+ images and little text.
   */
  private static function galleryPiece(\DOMElement $el): ?array {
    $imgs = iterator_to_array($el->getElementsByTagName('img'));
    if (count($imgs) < 3 || mb_strlen(trim($el->textContent)) >= 80) {
      return NULL;
    }
    foreach ($el->childNodes as $child) {
      if ($child instanceof \DOMElement && $child->getElementsByTagName('img')->length >= 3) {
        // A child holds the images itself; let that child be the gallery.
        return NULL;
      }
    }
    return [
      'type' => 'gallery',
      'images' => array_map(
      static fn(\DOMElement $i) => [
        'src' => (string) $i->getAttribute('src'),
        'alt' => trim((string) $i->getAttribute('alt')),
      ], $imgs),
    ];
  }

  /**
   * Whether a table is used for layout rather than data.
   *
   * Layout tables hold images or nested tables, or a single row of cells
   * without headers.
   */
  public static function isLayoutTable(\DOMElement $table): bool {
    $rows = $table->getElementsByTagName('tr')->length;
    $cells = $table->getElementsByTagName('td')->length;
    return $table->getElementsByTagName('table')->length > 0
      || $table->getElementsByTagName('img')->length > 0
      || ($rows <= 2 && $cells >= 2 && $table->getElementsByTagName('th')->length === 0);
  }

  /**
   * One columns piece per layout-table row (single cells are flattened later).
   */
  private static function tableColumns(\DOMElement $table, string $dest_dir): array {
    $out = [];
    foreach (iterator_to_array($table->getElementsByTagName('tr')) as $tr) {
      // Only direct rows of this table, not of nested tables.
      $parent = $tr->parentNode;
      while ($parent && strtolower($parent->nodeName) !== 'table') {
        $parent = $parent->parentNode;
      }
      if ($parent !== $table) {
        continue;
      }
      $cells = [];
      foreach ($tr->childNodes as $td) {
        if ($td instanceof \DOMElement && in_array(strtolower($td->tagName), ['td', 'th'], TRUE)) {
          $parts = self::mergeText(self::walkChildren($td, $dest_dir));
          if ($parts) {
            $cells[] = $parts;
          }
        }
      }
      if ($cells) {
        $out[] = ['type' => 'columns', 'cells' => $cells];
      }
    }
    return $out;
  }

  /**
   * The column children of a div laid out as columns, or NULL.
   *
   * @return \DOMElement[]|null
   *   Two or more child divs.
   */
  private static function columnChildren(\DOMElement $el): ?array {
    $kids = [];
    foreach ($el->childNodes as $k) {
      if ($k instanceof \DOMElement && in_array(strtolower($k->tagName), ['div', 'section'], TRUE)) {
        $kids[] = $k;
      }
    }
    if (count($kids) < 2) {
      return NULL;
    }
    $class = strtolower((string) $el->getAttribute('class'));
    if (preg_match('/\b(col-|col\b|span\d|column|grid|two-col|three-col|row\b|flex)/', $class)) {
      return $kids;
    }
    $styled = array_filter($kids, static fn($k) => preg_match('/float:\s*(left|right)|width:\s*\d+%|display:\s*inline-block/', strtolower((string) $k->getAttribute('style'))));
    return count($styled) >= 2 ? $kids : NULL;
  }

  /**
   * An image-with-caption piece, or NULL.
   *
   * A <figure> with <figcaption>, or a paragraph that starts with one
   * unfloated image followed by a short line of text.
   */
  private static function captionPiece(\DOMElement $el): ?array {
    $tag = strtolower($el->tagName);
    if ($tag === 'figure') {
      $img = $el->getElementsByTagName('img')->item(0);
      $cap = $el->getElementsByTagName('figcaption')->item(0);
      if ($img) {
        return self::imagePiece($img) + ['caption' => $cap ? trim(preg_replace('/\s+/u', ' ', $cap->textContent)) : ''];
      }
      return NULL;
    }
    if ($tag !== 'p' || $el->getElementsByTagName('img')->length !== 1) {
      return NULL;
    }
    $img = $el->getElementsByTagName('img')->item(0);
    if (self::floatOf($img)) {
      return NULL;
    }
    // The image has to come first: text before it is not a caption.
    $before = '';
    for ($n = $el->firstChild; $n && $n !== $img && !($n instanceof \DOMElement && $n->getElementsByTagName('img')->length); $n = $n->nextSibling) {
      $before .= $n->textContent;
    }
    $text = trim(preg_replace('/\s+/u', ' ', $el->textContent));
    if (trim($before) !== '' || $text === '' || mb_strlen($text) > 220) {
      return NULL;
    }
    return self::imagePiece($img) + ['caption' => $text];
  }

  /**
   * The only element child of an <a> when it's an image (possibly wrapped).
   */
  private static function soleImage(\DOMElement $a): ?\DOMElement {
    $imgs = $a->getElementsByTagName('img');
    return $imgs->length === 1 ? $imgs->item(0) : NULL;
  }

  /**
   * Pattern ruling: an <h1> in the body becomes h2, and lower headings shift.
   */
  private static function shiftH1(\DOMDocument $doc, \DOMElement $root): void {
    if ($root->getElementsByTagName('h1')->length === 0) {
      return;
    }
    foreach (['h5', 'h4', 'h3', 'h2', 'h1'] as $h) {
      foreach (iterator_to_array($root->getElementsByTagName($h)) as $el) {
        self::rename($doc, $el, 'h' . ((int) $h[1] + 1));
      }
    }
  }

  /**
   * Pattern ruling: short bold-only paragraphs become headings.
   *
   * The level is one below the last real heading (h2 when there is none).
   */
  private static function boldParagraphsToHeadings(\DOMDocument $doc, \DOMElement $root): void {
    $last = 0;
    $walk = static function (\DOMElement $el) use (&$walk, &$last, $doc): void {
      foreach (iterator_to_array($el->childNodes) as $child) {
        if (!$child instanceof \DOMElement) {
          continue;
        }
        $tag = strtolower($child->tagName);
        if (preg_match('/^h([2-6])$/', $tag, $m)) {
          $last = (int) $m[1];
          continue;
        }
        if ($tag === 'p' && self::isBoldOnly($child)) {
          self::rename($doc, $child, 'h' . min(4, $last ? $last + 1 : 2), TRUE);
          continue;
        }
        if (in_array($tag, ['div', 'section', 'article'], TRUE)) {
          $walk($child);
        }
      }
    };
    $walk($root);
  }

  /**
   * A paragraph that's only one <strong>/<b>, short, with content after it.
   */
  private static function isBoldOnly(\DOMElement $p): bool {
    $elements = [];
    foreach ($p->childNodes as $n) {
      if ($n instanceof \DOMText && trim($n->wholeText, " \t\n\r\0\x0B\u{00a0}") !== '') {
        return FALSE;
      }
      if ($n instanceof \DOMElement) {
        $elements[] = $n;
      }
    }
    if (count($elements) !== 1 || !in_array(strtolower($elements[0]->tagName), ['strong', 'b'], TRUE)) {
      return FALSE;
    }
    $len = mb_strlen(trim($p->textContent));
    $next = $p->nextSibling;
    while ($next && $next instanceof \DOMText && trim($next->wholeText) === '') {
      $next = $next->nextSibling;
    }
    return $len > 3 && $len < 90 && $next !== NULL;
  }

  /**
   * Pattern ruling: <dl> becomes bold terms with their text.
   */
  private static function definitionLists(\DOMDocument $doc, \DOMElement $root): void {
    foreach (iterator_to_array($root->getElementsByTagName('dl')) as $dl) {
      foreach (iterator_to_array($dl->childNodes) as $item) {
        if (!$item instanceof \DOMElement) {
          continue;
        }
        $p = $doc->createElement('p');
        if (strtolower($item->tagName) === 'dt') {
          $strong = $doc->createElement('strong');
          while ($item->firstChild) {
            $strong->appendChild($item->firstChild);
          }
          $p->appendChild($strong);
        }
        else {
          while ($item->firstChild) {
            $p->appendChild($item->firstChild);
          }
        }
        $dl->parentNode->insertBefore($p, $dl);
      }
      $dl->parentNode->removeChild($dl);
    }
  }

  /**
   * Renames an element, keeping its children. Optionally unwraps one <strong>.
   */
  private static function rename(\DOMDocument $doc, \DOMElement $el, string $tag, bool $unwrap_bold = FALSE): void {
    $new = $doc->createElement($tag);
    $source = $el;
    if ($unwrap_bold) {
      foreach ($el->childNodes as $n) {
        if ($n instanceof \DOMElement) {
          $source = $n;
        }
      }
    }
    while ($source->firstChild) {
      $new->appendChild($source->firstChild);
    }
    $el->parentNode->replaceChild($new, $el);
  }

  /**
   * Pattern ruling: document links point at the migrated file itself.
   *
   * Ys_core's getUrlType() shows the download icon for URLs ending in a
   * document extension, so the link has to be the file URL, not /media/N.
   */
  public static function documentHref(string $href, string $dest_dir): string {
    if (preg_match('#^(?:https?://[^/]+)?/sites/default/files/(?!' . preg_quote($dest_dir, '#') . '/)(.+\.(?:' . self::DOC_EXT . '))$#i', $href, $m)) {
      return '/sites/default/files/' . $dest_dir . '/' . $m[1];
    }
    return $href;
  }

  /**
   * Left or right if an <img> floats (style, align or a left/right class).
   */
  private static function floatOf(\DOMElement $img): ?string {
    $style = strtolower((string) $img->getAttribute('style'));
    if (preg_match('/float\s*:\s*(left|right)/', $style, $m)) {
      return $m[1];
    }
    $align = strtolower((string) $img->getAttribute('align'));
    if (in_array($align, ['left', 'right'], TRUE)) {
      return $align;
    }
    if (preg_match('/\b(?:image-|img-|align-|float-|pull-)?(left|right)\b/', strtolower((string) $img->getAttribute('class')), $m)) {
      return $m[1];
    }
    return NULL;
  }

  /**
   * The host of a URL, without www.
   */
  private static function hostOf(string $src): string {
    if (str_starts_with($src, '//')) {
      $src = 'https:' . $src;
    }
    return preg_replace('/^www\./', '', strtolower((string) parse_url($src, PHP_URL_HOST)));
  }

  /**
   * Turns a YouTube or Vimeo embed URL into an oEmbed watch URL, or NULL.
   */
  public static function videoUrl(string $src): ?string {
    if (str_starts_with($src, '//')) {
      $src = 'https:' . $src;
    }
    if (preg_match('#(?:youtube(?:-nocookie)?\.com/(?:embed/|v/|watch\?v=)|youtu\.be/)([A-Za-z0-9_-]{11})#', $src, $m)) {
      return 'https://www.youtube.com/watch?v=' . $m[1];
    }
    if (preg_match('#vimeo\.com/(?:video/)?(\d+)#', $src, $m)) {
      return 'https://vimeo.com/' . $m[1];
    }
    return NULL;
  }

  /**
   * Maps an <img src> to the public:// URI the migrated file lives at.
   */
  public static function srcToUri(string $src, string $dest_dir): ?string {
    $path = parse_url($src, PHP_URL_PATH) ?: $src;
    if (preg_match('#/files/styles/[^/]+/public/(.+)$#', $path, $m)) {
      $rel = $m[1];
    }
    elseif (preg_match('#/files/(.+)$#', $path, $m)) {
      $rel = $m[1];
    }
    else {
      return NULL;
    }
    return 'public://' . trim($dest_dir, '/') . '/' . rawurldecode($rel);
  }

  /**
   * Creates a non-reusable block.
   */
  private function block(string $type, string $info, array $fields): BlockContentInterface {
    $block = $this->entityTypeManager->getStorage('block_content')->create([
      'type' => $type,
      'info' => $info,
      'reusable' => FALSE,
    ] + $fields);
    $block->save();
    return $block;
  }

  /**
   * Creates a text block.
   */
  private function textBlock(string $html): BlockContentInterface {
    return $this->block('text', 'Text', ['field_text' => ['value' => $html, 'format' => 'basic_html']]);
  }

  /**
   * A visible placeholder for an embed that can't come over yet.
   */
  private function placeholder(string $src): BlockContentInterface {
    return $this->textBlock('<p><a href="' . htmlspecialchars($src, ENT_QUOTES) . '">View this embedded content</a></p>');
  }

  /**
   * Creates and saves a paragraph, returning a reference value for a field.
   */
  private function paragraph(string $type, array $fields): array {
    $paragraph = $this->entityTypeManager->getStorage('paragraph')->create(['type' => $type] + $fields);
    $paragraph->save();
    return ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
  }

  /**
   * Whether an oEmbed video still exists (YouTube or Vimeo answer 200).
   */
  public static function videoExists(string $url): bool {
    $endpoint = str_contains($url, 'vimeo.com')
      ? 'https://vimeo.com/api/oembed.json?url=' . rawurlencode($url)
      : 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode($url);
    try {
      return \Drupal::httpClient()->get($endpoint, ['timeout' => 10, 'http_errors' => FALSE])->getStatusCode() === 200;
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Creates a video block on a (reused) oEmbed video media item.
   */
  private function videoBlock(string $url): BlockContentInterface {
    $storage = $this->entityTypeManager->getStorage('media');
    $existing = $storage->loadByProperties(['bundle' => 'video', 'field_media_oembed_video' => $url]);
    $media = reset($existing) ?: $storage->create([
      'bundle' => 'video',
      'name' => $url,
      'field_media_oembed_video' => $url,
      'status' => 1,
    ]);
    if ($media->isNew()) {
      $media->save();
    }
    return $this->block('video', 'Video', ['field_media' => ['target_id' => $media->id()]]);
  }

  /**
   * Creates an Embed block, or NULL when no ys_embed source matches the code.
   */
  private function embedBlock(string $code): ?BlockContentInterface {
    $manager = \Drupal::service('plugin.manager.embed_source');
    $source = $manager->loadPluginByCode($code);
    if (!$source || $source->getPluginId() === 'broken') {
      return NULL;
    }
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => 'embed',
      'name' => 'Embed: ' . $source->getPluginId(),
      'status' => 1,
      'field_media_embed' => [
        'input' => $code,
        'embed_source' => $source->getPluginId(),
        'params' => $source->getParams($code),
        'title' => '',
      ],
    ]);
    $media->save();
    return $this->block('embed', 'Embed', ['field_media' => ['target_id' => $media->id()]]);
  }

  /**
   * The image media for an <img src>, migrated or made from an upload.
   */
  private function mediaForSrc(string $src, string $alt): ?object {
    $uri = self::srcToUri($src, $this->destDir());
    if (!$uri) {
      return NULL;
    }
    $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri]);
    $file = reset($files);
    $media = NULL;
    if ($file) {
      $found = $this->entityTypeManager->getStorage('media')->loadByProperties(['field_media_image.target_id' => $file->id()]);
      $media = reset($found) ?: NULL;
    }
    $media = $media ?? $this->mediaFromStaged($uri, 'image', 'field_media_image', $alt);
    if ($media && $alt !== '' && !$media->get('field_media_image')->alt) {
      $media->get('field_media_image')->alt = $alt;
      $media->save();
    }
    return $media;
  }

  /**
   * Makes sure every migrated document a text block links to exists.
   *
   * Pattern ruling: documents migrate as Document media, and the link points
   * at the file URL (that's what shows the download icon).
   */
  private function ensureDocuments(string $html): void {
    $dest = preg_quote($this->destDir(), '#');
    if (!preg_match_all('#href="/sites/default/files/' . $dest . '/([^"]+\.(?:' . self::DOC_EXT . '))"#i', $html, $m)) {
      return;
    }
    foreach (array_unique($m[1]) as $rel) {
      $uri = 'public://' . $this->destDir() . '/' . html_entity_decode($rel);
      $files = $this->entityTypeManager->getStorage('file')->loadByProperties(['uri' => $uri]);
      $file = reset($files);
      if ($file) {
        $has = $this->entityTypeManager->getStorage('media')->loadByProperties(['field_media_file.target_id' => $file->id()]);
        if (!$has) {
          $this->entityTypeManager->getStorage('media')->create([
            'bundle' => 'document',
            'name' => basename($uri),
            'status' => 1,
            'field_media_file' => ['target_id' => $file->id()],
          ])->save();
        }
        continue;
      }
      if (!$this->mediaFromStaged($uri, 'document', 'field_media_file', '')) {
        $this->report("Linked document not found in the D7 files: $rel");
      }
    }
  }

  /**
   * Creates file + media from the staged D7 files.
   *
   * Covers editor uploads D7 never tracked in file_managed, and documents
   * linked from text.
   */
  private function mediaFromStaged(string $uri, string $bundle, string $field, string $alt): ?object {
    $staged = str_replace('public://' . $this->destDir() . '/', 'public://d7_source/', $uri);
    $file_system = \Drupal::service('file_system');
    if (!file_exists($file_system->realpath($staged) ?: $staged)) {
      return NULL;
    }
    $dir = dirname($uri);
    $file_system->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY);
    $file_system->copy($staged, $uri, FileExists::Replace);
    $file = $this->entityTypeManager->getStorage('file')->create(['uri' => $uri, 'status' => 1, 'uid' => 1]);
    $file->save();
    $value = ['target_id' => $file->id()] + ($bundle === 'image' ? ['alt' => $alt ?: basename($uri)] : []);
    $media = $this->entityTypeManager->getStorage('media')->create([
      'bundle' => $bundle,
      'name' => basename($uri),
      'status' => 1,
      $field => $value,
    ]);
    $media->save();
    return $media;
  }

  /**
   * The node.page default sections, then the content sections.
   *
   * @param array $content_sections
   *   Each ['layout' => id, 'regions' => [region => blocks]].
   * @param bool $is_front
   *   Whether this was the D7 front page.
   *
   * @return \Drupal\layout_builder\Section[]
   *   Banner, Title and Metadata, then the content sections.
   */
  private function pageSections(array $content_sections, bool $is_front = FALSE): array {
    $sections = [
      new Section('ys_layout_banner', ['label' => 'Banner Section'], [
        new SectionComponent($this->uuid->generate(), 'content', [
          'id' => 'extra_field_block:node:page:content_moderation_control',
          'label_display' => '0',
          'context_mapping' => ['entity' => 'layout_builder.entity'],
        ]),
      ], ['layout_builder_lock' => ['lock' => [2 => 2, 5 => 5, 6 => 6, 7 => 7, 8 => 8]]]),
      new Section('ys_layout_page_meta', ['label' => 'Title and Metadata'], [
        new SectionComponent($this->uuid->generate(), 'page_meta', [
          'id' => 'page_meta_block',
          'label' => 'Page Meta Block',
          'label_display' => '',
          'provider' => 'ys_layouts',
          'context_mapping' => [],
          // Spike ruling: the D7 front page didn't show its title; visually
          // hidden keeps the H1 for screen readers.
          'page_title_display' => $is_front ? 'visually-hidden' : 'visible',
          'breadcrumb_display' => 'visible',
        ]),
      ], ['layout_builder_lock' => ['lock' => [2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 8 => 8]]]),
    ];
    foreach ($content_sections as $i => $cs) {
      $components = [];
      foreach ($cs['regions'] as $region => $blocks) {
        foreach ($blocks as $block) {
          $components[] = new SectionComponent($this->uuid->generate(), $region, [
            'id' => 'inline_block:' . $block->bundle(),
            'label' => $block->label(),
            'provider' => 'layout_builder',
            'label_display' => FALSE,
            'view_mode' => 'full',
            'block_revision_id' => $block->getRevisionId(),
            'context_mapping' => [],
          ]);
        }
      }
      $label = $cs['layout'] === 'layout_onecol' ? ($i === 0 ? 'Content Section' : 'Content Section ' . ($i + 1)) : 'Columns';
      $sections[] = new Section($cs['layout'], ['label' => $label], $components, ['layout_builder_lock' => ['lock' => []]]);
    }
    return $sections;
  }

}
