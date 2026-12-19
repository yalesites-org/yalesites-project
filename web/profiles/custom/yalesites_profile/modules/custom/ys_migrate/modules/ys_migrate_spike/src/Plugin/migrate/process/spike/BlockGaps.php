<?php

declare(strict_types=1);

namespace Drupal\ys_migrate_spike\Plugin\migrate\process\spike;

/**
 * Block playbook gap rules (yalesites-org/d7-migration#12), overnight Dec 15.
 *
 * Proposed rules, all waiting on Michael's review board. Each one only
 * re-labels parts the converter already found; no words are added, and a
 * part that doesn't match cleanly is left exactly as it was.
 *
 * - gap-faq-accordion: a run of 3+ question headings, each followed by its
 *   answer, inside one text part becomes an Accordion (one item per
 *   question). Questions are h2 to h5 headings or bold-only paragraphs that
 *   end in "?", or paragraphs that start "Q:". Plain question sentences
 *   (interviews, "YOUNG: ...?") never match.
 * - gap-quote-callout: a pull quote that names its speaker, with an
 *   unlinked, uncaptioned image right before or after it, becomes a Quote
 *   Callout with that image. The builder checks the image is portrait or
 *   square before using it. Held (Michael, gap-rules board 2026-12-16) and
 *   tightened the same day to require a named speaker; still off until he
 *   reviews the rerun.
 * - gap-media-grid was dropped on the same board: galleries stay Galleries.
 *
 * Block gaps board (Michael, 2026-12-19), built for
 * yalesites-org/d7-migration#12. Each rule is block-gap-* in the
 * d7-migration repo's poc/rulings.json:
 * - block-gap-divider: a typed line of dashes, an empty box with a top or
 *   bottom border, or a line image becomes an <hr> (so a Divider).
 * - block-gap-accordion: the question-run Accordion above, on FAQ pages
 *   only (faqPage()).
 * - block-gap-spotlight-portrait: a floated tall photo with text that fits
 *   beside it is a Spotlight - Portrait (portraitSpotlights()); not when the
 *   text is about a person (that waits on the Reference Card call).
 * - block-gap-quote-classed: a quote-styled or italic quoted paragraph that
 *   reads as a quote becomes a <blockquote> (so a Quote block).
 * - block-gap-inline-message: a short "Note:" paragraph is an In-Line
 *   Message (notePiece()).
 * - block-gap-video-heading: a heading right above a video and an italic
 *   caption right below it move into the Video block (videoTitles()).
 * - block-gap-link-grid-multi: back-to-back headed link lists are one Link
 *   Grid, a column per list (markLinkGrids()).
 */
final class BlockGaps {

  /**
   * FAQ accordions only on pages: news posts with Q&A are interviews.
   *
   * HtmlToLayoutBuilder::transform() sets this for each node's body.
   */
  public static bool $faqAllowed = TRUE;

  /**
   * Quote Callout rule: held until tightened (gap-rules board, 2026-12-16).
   */
  public const QUOTE_CALLOUTS_ON = FALSE;

  /**
   * Applies the gap rules to a page's top-level parts.
   */
  public static function apply(array $parts, array &$notes = [], bool $faq_page = FALSE): array {
    if (self::off()) {
      return $parts;
    }
    $out = [];
    foreach ($parts as $part) {
      // Block gaps board (Michael, 2026-12-19, block-gap-accordion): FAQ
      // pages only; Q&A on other pages stays headings and text.
      if (($part['type'] ?? '') === 'text' && self::$faqAllowed && $faq_page && ($split = self::faqSplit((string) $part['html']))) {
        array_push($out, ...$split);
        $notes[] = 'FAQ questions and answers became an Accordion (block-gap-accordion)';
        continue;
      }
      $out[] = $part;
    }
    if (self::QUOTE_CALLOUTS_ON) {
      $out = self::quoteCallouts($out, $notes);
    }
    $out = self::videoTitles($out, $notes);
    return self::portraitSpotlights($out, $notes);
  }

  /**
   * Whether the gap rules are off.
   *
   * Overnight before/after runs: a gap_rules_off file in the module folder
   * turns these rules off, so the same converter can make the "before".
   */
  public static function off(): bool {
    return file_exists(dirname(__DIR__, 5) . '/gap_rules_off');
  }

  /**
   * Plain text of an HTML fragment, spaces collapsed.
   */
  private static function plain(string $html): string {
    $t = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/li|/h[1-6]|/div)\b[^>]*>#i', '$0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $t));
  }

  /**
   * Text of a DOM node, spaces (and no-break spaces) collapsed.
   */
  private static function nodeText(\DOMNode $n): string {
    return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $n->textContent));
  }

  /**
   * FAQ page titles and headings: "FAQ", "FAQs", "Frequently Asked ...".
   */
  public const FAQ_NAME = '/\bfaqs?\b|frequently asked|common questions/i';

  /**
   * Whether a page is an FAQ page (block-gap-accordion).
   *
   * Its title names it an FAQ, or one of its own short headings does (a page
   * titled "Admissions" that opens "Frequently Asked Questions").
   */
  public static function faqPage(string $title, string $html): bool {
    if (preg_match(self::FAQ_NAME, $title)) {
      return TRUE;
    }
    if (preg_match_all('#<h([1-4])\b[^>]*>(.*?)</h\1>#is', $html, $m)) {
      foreach ($m[2] as $h) {
        $t = self::plain($h);
        if (mb_strlen($t) <= 60 && preg_match(self::FAQ_NAME, $t)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Fewest dash or rule characters a typed line needs.
   */
  public const DASH_LINE_MIN = 5;

  /**
   * Whether text is only a typed line ("-----", "_____", "* * * * *").
   */
  public static function dashLine(string $text): bool {
    $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
    return $text !== '' && (bool) preg_match('/^[_\-\x{2013}\x{2014}=*~\x{00B7}\x{2022} ]+$/u', $text)
      && mb_strlen(str_replace(' ', '', $text)) >= self::DASH_LINE_MIN;
  }

  /**
   * Whether an inline style draws a top or bottom border line.
   */
  public static function borderLine(string $style): bool {
    return (bool) preg_match('/border-(?:top|bottom)\s*:\s*(?!none|0\b|hidden)[^;]*(?:[1-9]\d*(?:\.\d+)?px|\b(?:solid|dotted|dashed|double|thin|medium|thick)\b)/i', $style);
  }

  /**
   * Whether an image is a drawn line (a divider image).
   *
   * Its file is named for a line (line, divider, rule, hr, separator) and it
   * is drawn flat (12 pixels tall or less, or 10 times wider than tall), or
   * its name says divider or separator outright.
   */
  public static function lineImage(\DOMElement $img): bool {
    $name = strtolower(basename((string) parse_url((string) $img->getAttribute('src'), PHP_URL_PATH)));
    if (!preg_match('/(^|[-_])(line|divider|rule|hr|separator)([-_.\d]|$)/', $name)) {
      return FALSE;
    }
    $style = (string) $img->getAttribute('style');
    $num = static function (string $key) use ($img, $style): ?int {
      if (preg_match('/(?:^|;)\s*' . $key . '\s*:\s*(\d+)px/i', $style, $m)) {
        return (int) $m[1];
      }
      $v = rtrim(trim((string) $img->getAttribute($key)), 'px');
      return ctype_digit($v) ? (int) $v : NULL;
    };
    [$w, $h] = [$num('width'), $num('height')];
    if ($h !== NULL && ($h <= 12 || ($w && $w >= 10 * $h))) {
      return TRUE;
    }
    return $h === NULL && (bool) preg_match('/divider|separator/', $name);
  }

  /**
   * Turns D7's drawn lines into <hr> (block-gap-divider).
   *
   * Runs before divParagraphs(), which drops the style a border line lives
   * in. An <hr> becomes a Divider (pattern ruling).
   *
   * @return int
   *   How many lines were found.
   */
  public static function drawnLines(\DOMDocument $doc, \DOMElement $root): int {
    if (self::off()) {
      return 0;
    }
    $n = 0;
    foreach (['p', 'div'] as $tag) {
      foreach (iterator_to_array($root->getElementsByTagName($tag)) as $el) {
        if (!$el->parentNode) {
          continue;
        }
        // Only text and inline formatting inside: an empty box can still hold
        // an image, a video, a form or a drawing.
        $inline = ['br', 'span', 'p', 'div', 'strong', 'b', 'em', 'i', 'u', 'font', 'small'];
        foreach ($el->getElementsByTagName('*') as $d) {
          if (!in_array(strtolower($d->tagName), $inline, TRUE)) {
            continue 2;
          }
        }
        $text = self::nodeText($el);
        if (self::dashLine($text) || ($text === '' && self::borderLine((string) $el->getAttribute('style')))) {
          $el->parentNode->replaceChild($doc->createElement('hr'), $el);
          $n++;
        }
      }
    }
    // A dash line on its own line inside a paragraph ("Record the date.<br>
    // ________"): the paragraph splits around a Divider.
    foreach (iterator_to_array($root->getElementsByTagName('p')) as $p) {
      $n += self::splitAtDashLine($doc, $p);
    }
    foreach (iterator_to_array($root->getElementsByTagName('img')) as $img) {
      if ($img->parentNode && self::lineImage($img)) {
        $img->parentNode->replaceChild($doc->createElement('hr'), $img);
        $n++;
      }
    }
    return $n;
  }

  /**
   * Splits a paragraph at dash lines that sit on their own line (<br>).
   *
   * @return int
   *   How many lines became <hr>.
   */
  private static function splitAtDashLine(\DOMDocument $doc, \DOMElement $p): int {
    if (!$p->parentNode) {
      return 0;
    }
    $isBr = static fn($x) => $x instanceof \DOMElement && strtolower($x->tagName) === 'br';
    $blank = static fn($x) => $x instanceof \DOMText && trim(str_replace("\xC2\xA0", ' ', $x->textContent)) === '';
    foreach (iterator_to_array($p->childNodes) as $c) {
      $wrapper = $c instanceof \DOMElement && in_array(strtolower($c->tagName), ['span', 'strong', 'b'], TRUE);
      if (!$c instanceof \DOMText && !$wrapper) {
        continue;
      }
      if (!self::dashLine($c->textContent)) {
        continue;
      }
      // Its own line: a <br> or the paragraph's edge on both sides.
      $prev = $c->previousSibling;
      while ($prev && $blank($prev)) {
        $prev = $prev->previousSibling;
      }
      $next = $c->nextSibling;
      while ($next && $blank($next)) {
        $next = $next->nextSibling;
      }
      if (($prev && !$isBr($prev)) || ($next && !$isBr($next)) || (!$prev && !$next)) {
        continue;
      }
      $after = $doc->createElement('p');
      while ($c->nextSibling) {
        $after->appendChild($c->nextSibling);
      }
      $p->removeChild($c);
      // Drop the line breaks around the line.
      while ($p->lastChild && ($isBr($p->lastChild) || $blank($p->lastChild))) {
        $p->removeChild($p->lastChild);
      }
      while ($after->firstChild && ($isBr($after->firstChild) || $blank($after->firstChild))) {
        $after->removeChild($after->firstChild);
      }
      $hr = $doc->createElement('hr');
      $p->parentNode->insertBefore($hr, $p->nextSibling);
      if ($after->firstChild) {
        $p->parentNode->insertBefore($after, $hr->nextSibling);
        return 1 + self::splitAtDashLine($doc, $after);
      }
      return 1;
    }
    return 0;
  }

  /**
   * A speaker named at the end: "... - Jane Doe" with a dash or tilde.
   */
  private const ATTRIBUTION = '/(?:\x{2014}|\x{2013}|--|~)\s*\p{Lu}/u';

  /**
   * Whether text reads as a quote, not a title in quotation marks.
   *
   * Michael's option: "Only when it opens with a quotation mark or ends with
   * who said it." A talk title or a quoted name opens with a quotation mark
   * too, so an opening mark also needs a spoken sentence: it closes with
   * . ! ? or an ellipsis next to the closing mark, or names its speaker.
   */
  public static function readsAsQuote(string $text, bool $styled = FALSE): bool {
    $open = (bool) preg_match('/^[\x{201C}"\x{2018}\x{00AB}\']/u', $text);
    $named = (bool) preg_match(self::ATTRIBUTION, mb_substr($text, -120));
    $spoken = (bool) preg_match('/(?:[.!?\x{2026}]\s*[\x{201D}"\x{2019}\x{00BB}\']|[\x{201D}"\x{2019}\x{00BB}\'][.!?])\s*$/u', $text);
    return ($open && ($spoken || $named)) || ($styled && $named);
  }

  /**
   * Turns quote-styled and italic quoted paragraphs into <blockquote>.
   *
   * Block gaps board (Michael, 2026-12-19, block-gap-quote-classed): a box
   * with a quote class (pullquote, quote, testimonial) or a paragraph that
   * is all italics in quotation marks becomes a Quote block, only when it
   * reads as a quote (readsAsQuote()). Runs before divParagraphs(), which
   * drops classes. The blockquote holds the plain quote and a <footer> with
   * the speaker, which quotePiece() reads. Anything with a link, an image,
   * a heading, a list or a table inside is left alone.
   *
   * @return int
   *   How many quotes were found.
   */
  public static function styledQuotes(\DOMDocument $doc, \DOMElement $root): int {
    if (self::off()) {
      return 0;
    }
    $n = 0;
    foreach (['p', 'div', 'aside', 'section'] as $tag) {
      foreach (iterator_to_array($root->getElementsByTagName($tag)) as $el) {
        if (!$el->parentNode || self::inside($el, 'blockquote')) {
          continue;
        }
        $inner = ['a', 'img', 'iframe', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table'];
        foreach ($inner as $t) {
          if ($el->getElementsByTagName($t)->length) {
            continue 2;
          }
        }
        $text = self::nodeText($el);
        $classed = (bool) preg_match('/(?:^|[\s_-])(pull-?quote|quote|quotation|testimonial)(?:$|[\s_-])/i', (string) $el->getAttribute('class'));
        $len = mb_strlen($text);
        if ($classed ? ($len < 20 || $len > 600 || !self::readsAsQuote($text, TRUE)) : (!self::italicQuote($el) || $len < 80 || $len > 600 || !self::readsAsQuote($text))) {
          continue;
        }
        // Paragraphs inside a quote box; a last one that is a dash line is
        // the speaker. A box with loose text beside its paragraphs is left
        // alone, so no page text is dropped (Dave, yalesites-org/d7-migration#64).
        $paras = [];
        $loose = FALSE;
        foreach ($el->childNodes as $c) {
          if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['p', 'div'], TRUE)) {
            if (($t = self::nodeText($c)) !== '') {
              $paras[] = $t;
            }
          }
          elseif (trim(str_replace("\xC2\xA0", ' ', $c->textContent)) !== '') {
            $loose = TRUE;
          }
        }
        if ($paras && $loose) {
          continue;
        }
        $paras = $paras ?: [$text];
        $cite = '';
        if (count($paras) > 1 && preg_match('/^[\x{2014}\x{2013}~-]+\s*(\S.*)$/u', end($paras), $m)) {
          $cite = $m[1];
          array_pop($paras);
        }
        elseif (preg_match('/^(.*?[.!?\x{2026}\x{201D}"\x{2019}])\s*(?:\x{2014}|\x{2013}|--|~)\s*(\p{Lu}.{1,150})$/us', end($paras), $m)) {
          $paras[count($paras) - 1] = trim($m[1]);
          $cite = trim($m[2]);
        }
        $bq = $doc->createElement('blockquote');
        $bq->setAttribute('data-spike-gap', 'quote');
        foreach ($paras as $t) {
          $p = $doc->createElement('p');
          $p->appendChild($doc->createTextNode($t));
          $bq->appendChild($p);
        }
        if ($cite !== '') {
          $f = $doc->createElement('footer');
          $f->appendChild($doc->createTextNode($cite));
          $bq->appendChild($f);
        }
        $el->parentNode->replaceChild($bq, $el);
        $n++;
      }
    }
    return $n;
  }

  /**
   * Whether a paragraph is all one italic run (line breaks aside).
   */
  private static function italicQuote(\DOMElement $p): bool {
    if (strtolower($p->tagName) !== 'p') {
      return FALSE;
    }
    $em = NULL;
    foreach ($p->childNodes as $c) {
      if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['em', 'i'], TRUE) && !$em) {
        $em = $c;
      }
      elseif ($c instanceof \DOMElement && strtolower($c->tagName) === 'br') {
        continue;
      }
      elseif (trim(str_replace("\xC2\xA0", ' ', $c->textContent)) !== '') {
        return FALSE;
      }
    }
    return $em !== NULL;
  }

  /**
   * Whether a node sits inside an element with this tag.
   */
  private static function inside(\DOMNode $n, string $tag): bool {
    for ($up = $n->parentNode; $up; $up = $up->parentNode) {
      if ($up instanceof \DOMElement && strtolower($up->tagName) === $tag) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Longest "Note:" paragraph that becomes an In-Line Message, in characters.
   *
   * Michael's option: "Under about 250 characters."
   */
  public const NOTE_MAX_CHARS = 250;

  /**
   * Whether a paragraph is a short note (block-gap-inline-message).
   *
   * It starts "Note:" or "Please note:" (any case), is at most
   * NOTE_MAX_CHARS long, holds only text and links, and sits in the page
   * body, not in a list, a table or a quote.
   */
  public static function shortNote(\DOMElement $p): bool {
    if (self::off() || strtolower($p->tagName) !== 'p') {
      return FALSE;
    }
    $text = self::nodeText($p);
    if (!preg_match('/^(?:please\s+)?note\s*:/i', $text) || mb_strlen($text) > self::NOTE_MAX_CHARS) {
      return FALSE;
    }
    foreach (['img', 'iframe', 'ul', 'ol', 'table'] as $t) {
      if ($p->getElementsByTagName($t)->length) {
        return FALSE;
      }
    }
    foreach (['li', 'td', 'th', 'blockquote', 'table'] as $t) {
      if (self::inside($p, $t)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * A heading or bold-only label at the very end of a text part.
   */
  private const TRAILING_HEADING = '#(<h([2-6])\b[^>]*>((?:(?!</?h[2-6]\b).)*)</h\2>|<p\b[^>]*>\s*<(strong|b)>([^<]{1,150})</\4>\s*</p>)\s*$#s';

  /**
   * An italic-only paragraph at the very start of a text part.
   */
  private const LEADING_CAPTION = '#^\s*(<p>\s*<(em|i)>((?:(?!</?\2\b).)*)</\2>\s*</p>)#s';

  /**
   * Moves a video's heading and caption into the Video block.
   *
   * Block gaps board (Michael, 2026-12-19, block-gap-video-heading): "both
   * a heading directly above a video and a caption directly below it move
   * into the Video block". The caption is an italic-only paragraph of 15 to
   * 250 characters right after the video; it goes in Video Description. The
   * heading (an h2 to h6, or a bold-only line) goes in Video Component Title,
   * but only when the video is all that sits under it: the next thing is
   * another heading, a divider or the end. A heading over two videos, or
   * over a video and more text, names a section and stays.
   */
  public static function videoTitles(array $parts, array &$notes = []): array {
    $out = [];
    $n = count($parts);
    for ($i = 0; $i < $n; $i++) {
      $p = $parts[$i];
      if (($p['type'] ?? '') !== 'video' || isset($p['heading'])) {
        $out[] = $p;
        continue;
      }
      $moved = FALSE;
      $next = $parts[$i + 1] ?? NULL;
      if (($next['type'] ?? '') === 'text' && preg_match(self::LEADING_CAPTION, (string) $next['html'], $m)
        && ($len = mb_strlen(self::plain($m[3]))) >= 15 && $len <= 250) {
        $p['caption_html'] = $m[1];
        $rest = trim(substr((string) $next['html'], strlen($m[0])));
        if ($rest === '' || self::plain($rest) === '') {
          $i++;
          $next = $parts[$i + 1] ?? NULL;
        }
        else {
          $parts[$i + 1]['html'] = $rest;
          $next = $parts[$i + 1];
        }
        $moved = TRUE;
      }
      $prev = $out ? $out[count($out) - 1] : NULL;
      if (($prev['type'] ?? '') === 'text' && preg_match(self::TRAILING_HEADING, (string) $prev['html'], $m, PREG_OFFSET_CAPTURE)
        && ($title = self::plain($m[1][0])) !== '' && mb_strlen($title) <= 150 && self::endsSection($next)) {
        $p['heading'] = $title;
        $p['heading_html'] = $m[1][0];
        $rest = trim(substr((string) $prev['html'], 0, $m[0][1]));
        if ($rest === '' || self::plain($rest) === '') {
          array_pop($out);
        }
        else {
          $out[count($out) - 1]['html'] = $rest;
        }
        $moved = TRUE;
      }
      if ($moved) {
        $notes[] = 'A video\'s heading or caption moved into its Video block (block-gap-video-heading)';
      }
      $out[] = $p;
    }
    return $out;
  }

  /**
   * Whether a part closes the section a heading opened (or there is none).
   */
  private static function endsSection(?array $part): bool {
    if ($part === NULL) {
      return TRUE;
    }
    if (($part['type'] ?? '') === 'divider') {
      return TRUE;
    }
    return ($part['type'] ?? '') === 'text' && (bool) preg_match('#^\s*(<h[2-6]\b|<p\b[^>]*>\s*<(strong|b)>[^<]{1,150}</\2>\s*</p>)#', (string) $part['html']);
  }

  /**
   * Characters on one line of Spotlight - Portrait text (desktop estimate).
   */
  public const SPOTLIGHT_CHARS_PER_LINE = 100;

  /**
   * Most lines of text a Spotlight - Portrait takes.
   *
   * The block shows the photo cropped 2:3 in a fifth of its width, so the
   * photo is about 12 lines of text tall beside the other four fifths.
   * Michael: "the text doesnt need to be 'that' short. as long as the text
   * doesnt go much farther than the image portion of the spotlight". 15
   * lines is about a quarter past the photo.
   */
  public const SPOTLIGHT_MAX_LINES = 15;

  /**
   * Fewest characters of text (heading aside) beside the photo.
   */
  public const SPOTLIGHT_MIN_CHARS = 80;

  /**
   * Whether text fits beside the photo in a Spotlight - Portrait.
   *
   * Each paragraph, list item or heading takes its length over
   * SPOTLIGHT_CHARS_PER_LINE lines (at least one), plus half a line of space
   * after it; the block's own heading takes two.
   */
  public static function portraitTextFits(string $heading, string $html): bool {
    $lines = $heading !== '' ? 2.0 : 0.0;
    foreach (preg_split('#</(?:p|li|h[2-6]|div)>|<br\s*/?>#i', $html) as $seg) {
      $len = mb_strlen(self::plain($seg));
      if ($len > 0) {
        $lines += max(1, ceil($len / self::SPOTLIGHT_CHARS_PER_LINE)) + 0.5;
      }
    }
    return $lines <= self::SPOTLIGHT_MAX_LINES;
  }

  /**
   * Whether text beside a photo is about a person.
   *
   * Michael's note: content that fits a content type (a profile) may be a
   * Reference Card instead, which waits on its own call
   * (yalesites-org/d7-migration#62). Signals, any one: an email address or
   * phone number; "headshot" or "portrait" in the photo's name or alt text;
   * a bio sentence (a pronoun with "is", "joined" or "research"); or a name
   * (as the heading,
   * the alt text or the first words) with a capitalized job title
   * (Professor, Director, Ph.D., Student) near the start of the text.
   */
  public static function aboutPerson(string $heading, string $text, string $alt = '', string $src = ''): bool {
    if (preg_match('/[\w.+-]+@[\w-]+\.[\w.]+|\(?\b\d{3}\)?[\s.-]\d{3}[\s.-]\d{4}\b/', $text)) {
      return TRUE;
    }
    if (preg_match('/head-?shot|portrait|bio[-_ ]?photo/i', $alt . ' ' . basename($src))) {
      return TRUE;
    }
    if (preg_match('/\b(?:she|he)\s+(?:is|was|has|received|joined|earned|holds|serves|teaches|studies|completed|graduated|went|worked|died|attended)\b|\b(?:his|her)\s+(?:research|work|dissertation|ph\.?d|doctorate|degree|career|scholarship|lab|family)\b/i', $text)) {
      return TRUE;
    }
    // A bio names its subject again and again: three or more of one set of
    // third-person pronouns (cie.research's memorial note for a student).
    if (preg_match_all('/\b(?:he|him|his)\b/i', $text) >= 3 || preg_match_all('/\b(?:she|her|hers)\b/i', $text) >= 3) {
      return TRUE;
    }
    $name = '/^(?:(?:Dr|Prof|Professor|Rev|Mr|Ms|Mrs)\.?\s+)?\p{Lu}[\p{L}\'\x{2019}-]+(?:\s+\p{Lu}\.)?(?:\s+\p{Lu}[\p{L}\'\x{2019}-]+){1,2}(?=\s*(?:,|\(|$)|\s+(?:is|was|has|joined|received|earned|holds|serves|teaches)\b)/u';
    $named = preg_match($name, trim($heading)) || preg_match($name, trim($alt)) || preg_match($name, $text);
    // Job titles as titles, capitalized ("Assistant Professor"), so "the
    // student books" in a book blurb isn't a role.
    $role = '/\b(?:Professor|Lecturer|Instructor|Director|Dean|Chair|Ph\.?\s?D|Postdoc\w*|Fellow|Curator|Librarian|Coordinator|Administrator|Manager|Researcher|Scientist|Student|Candidate|M\.D|Associate|Assistant|President|Officer|Advis[eo]r)\b/';
    return $named && preg_match($role, mb_substr($text, 0, 200));
  }

  /**
   * Marks floated tall photos with text that fits as Spotlight - Portrait.
   *
   * Block gaps board (Michael, 2026-12-19, block-gap-spotlight-portrait): a
   * tall photo beside text, general content only. A Wrapped Image part (a
   * floated photo and the text that wraps it) becomes a portrait_spotlight
   * part when its text is SPOTLIGHT_MIN_CHARS or more, fits beside the photo
   * (portraitTextFits()), isn't about a person (aboutPerson()), and has no
   * caption (the block's caption is the photo credit line). A heading or
   * bold label at the top is the block's heading. The builder checks the
   * photo is clearly tall (portrait()) and 120 pixels or wider, else builds
   * the Wrapped Image it was ('fallback').
   */
  public static function portraitSpotlights(array $parts, array &$notes = []): array {
    foreach ($parts as $i => $p) {
      if (($p['type'] ?? '') !== 'wrapped' || ($p['caption'] ?? '') !== '' || preg_match('#<(table|iframe|img|blockquote)\b#i', (string) $p['html'])) {
        continue;
      }
      $html = trim((string) $p['html']);
      $heading = '';
      if (preg_match('#^(<h([2-6])\b[^>]*>((?:(?!</?h[2-6]\b).)*)</h\2>|<p\b[^>]*>\s*<(strong|b)>([^<]{1,150})</\4>\s*</p>)#s', $html, $m)) {
        $heading = self::plain($m[1]);
        $html = trim(substr($html, strlen($m[0])));
      }
      $text = self::plain($html);
      if (mb_strlen($text) < self::SPOTLIGHT_MIN_CHARS || !self::portraitTextFits($heading, $html)) {
        continue;
      }
      if (self::aboutPerson($heading, $text, (string) ($p['alt'] ?? ''), (string) ($p['src'] ?? ''))) {
        $notes[] = 'Tall photo beside text about a person kept as a Wrapped Image (Spotlight - Portrait is for general content; people wait on the Reference Card call)';
        continue;
      }
      $parts[$i] = [
        'type' => 'portrait_spotlight',
        'src' => $p['src'],
        'alt' => $p['alt'] ?? '',
        'position' => ($p['position'] ?? 'left') === 'right' ? 'right' : 'left',
        'heading' => $heading,
        'html' => $html,
        'fallback' => $p,
      ];
    }
    return $parts;
  }

  /**
   * Fewest links in each list of a multi-list Link Grid.
   */
  public const LINK_GRID_MIN_LINKS = 3;

  /**
   * Most lists in one Link Grid (field_link_lists holds 4).
   */
  public const LINK_GRID_MAX_LISTS = 4;

  /**
   * Links of a list whose items are each just one link, or NULL.
   */
  public static function linkOnlyList(\DOMElement $list): ?array {
    if (!in_array(strtolower($list->tagName), ['ul', 'ol'], TRUE)) {
      return NULL;
    }
    $links = [];
    foreach ($list->childNodes as $li) {
      if ($li instanceof \DOMText && trim($li->textContent) === '') {
        continue;
      }
      if (!$li instanceof \DOMElement || strtolower($li->tagName) !== 'li' || $li->getElementsByTagName('ul')->length || $li->getElementsByTagName('ol')->length) {
        return NULL;
      }
      $as = $li->getElementsByTagName('a');
      $text = self::nodeText($li);
      $href = $as->length === 1 ? trim((string) $as->item(0)->getAttribute('href')) : '';
      if ($as->length !== 1 || $href === '' || str_starts_with($href, '#') || $text === '' || self::nodeText($as->item(0)) !== $text) {
        return NULL;
      }
      $links[] = ['title' => $text, 'url' => $href];
    }
    return count($links) >= self::LINK_GRID_MIN_LINKS ? $links : NULL;
  }

  /**
   * Heading text of an h2 to h5, or a bold-only paragraph, else NULL.
   */
  private static function listHeading(\DOMElement $el): ?string {
    $tag = strtolower($el->tagName);
    $text = self::nodeText($el);
    if ($text === '' || mb_strlen($text) > 120) {
      return NULL;
    }
    if (in_array($tag, ['h2', 'h3', 'h4', 'h5'], TRUE)) {
      return $text;
    }
    if ($tag !== 'p') {
      return NULL;
    }
    $bold = '';
    foreach ($el->childNodes as $c) {
      if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['strong', 'b'], TRUE)) {
        $bold .= $c->textContent;
      }
      elseif (trim(str_replace("\xC2\xA0", ' ', $c->textContent)) !== '') {
        return NULL;
      }
    }
    return trim($bold) !== '' ? $text : NULL;
  }

  /**
   * Wraps back-to-back headed link lists for one Link Grid.
   *
   * Block gaps board (Michael, 2026-12-19, block-gap-link-grid-multi): two
   * or more (up to LINK_GRID_MAX_LISTS) heading-and-list pairs in a row,
   * each list LINK_GRID_MIN_LINKS or more items that are each one link,
   * become one Link Grid with a column per list, the heading as the list's
   * heading. They're wrapped in <div data-spike-linkgrid> for walk(). A
   * longer run is left as it was.
   *
   * @return int
   *   How many grids were marked.
   */
  public static function markLinkGrids(\DOMDocument $doc, \DOMElement $root): int {
    if (self::off()) {
      return 0;
    }
    $boxes = [$root];
    foreach (['div', 'section', 'article', 'td'] as $t) {
      foreach ($root->getElementsByTagName($t) as $el) {
        $boxes[] = $el;
      }
    }
    $marked = 0;
    foreach ($boxes as $box) {
      $seq = [];
      foreach ($box->childNodes as $c) {
        if ($c instanceof \DOMElement) {
          $seq[] = $c;
        }
        elseif ($c instanceof \DOMText && trim(str_replace("\xC2\xA0", ' ', $c->textContent)) !== '') {
          $seq[] = NULL;
        }
      }
      $runs = [];
      $run = [];
      $count = count($seq);
      for ($i = 0; $i < $count; $i++) {
        $h = $seq[$i];
        $list = $seq[$i + 1] ?? NULL;
        if ($h && $list && self::listHeading($h) !== NULL && self::linkOnlyList($list) !== NULL) {
          $run[] = [$h, $list];
          $i++;
          continue;
        }
        if (count($run) >= 2) {
          $runs[] = $run;
        }
        $run = [];
      }
      if (count($run) >= 2) {
        $runs[] = $run;
      }
      foreach ($runs as $run) {
        if (count($run) > self::LINK_GRID_MAX_LISTS) {
          continue;
        }
        $wrap = $doc->createElement('div');
        $wrap->setAttribute('data-spike-linkgrid', (string) count($run));
        $box->insertBefore($wrap, $run[0][0]);
        foreach ($run as [$h, $list]) {
          $wrap->appendChild($h);
          $wrap->appendChild($list);
        }
        $marked++;
      }
    }
    return $marked;
  }

  /**
   * The Link Grid part from a marked run (markLinkGrids()).
   */
  public static function linkGridLists(\DOMElement $wrap): array {
    $lists = [];
    $heading = '';
    foreach ($wrap->childNodes as $c) {
      if (!$c instanceof \DOMElement) {
        continue;
      }
      if (($links = self::linkOnlyList($c)) !== NULL) {
        $lists[] = ['heading' => $heading, 'links' => $links];
        $heading = '';
      }
      else {
        $heading = (string) self::listHeading($c);
      }
    }
    return ['type' => 'link_grid', 'links' => [], 'lists' => $lists];
  }

  /**
   * Pairs a pull quote that names its speaker with the plain image beside it.
   *
   * Tightened after the gap-rules board (2026-12-16): the quote must name
   * who said it, either in the quote itself (a <cite>, <footer> or trailing
   * dash line) or in a short dash line right after it ("-Amber Griffo, ...").
   * That line moves into the callout. The photo must stand alone, not end a
   * row of photos. Linguistics example boxes and quotes
   * shown next to someone else's photo name no speaker, so they stay as a
   * pull quote and an image. No note here: the builder reports a callout
   * only when it actually builds one.
   */
  public static function quoteCallouts(array $parts, array &$notes = []): array {
    $plain = static fn($p) => ($p['type'] ?? '') === 'image' && empty($p['link']) && ($p['caption'] ?? '') === '' && ($p['src'] ?? '') !== '';
    $out = [];
    $n = count($parts);
    for ($i = 0; $i < $n; $i++) {
      $p = $parts[$i];
      if (($p['type'] ?? '') !== 'quote') {
        $out[] = $p;
        continue;
      }
      $prev = $out ? $out[count($out) - 1] : NULL;
      $next = $parts[$i + 1] ?? NULL;
      // The photo must stand alone: the last of a row of photos is a photo
      // set, not a headshot (conservationscholars field trips).
      $is_image = static fn($q) => ($q['type'] ?? '') === 'image';
      $image_left = $prev && $plain($prev) && !$is_image($out[count($out) - 2] ?? NULL);
      $image_right = !$image_left && $next && $plain($next) && !$is_image($parts[$i + 2] ?? NULL);
      if (!$image_left && !$image_right) {
        $out[] = $p;
        continue;
      }
      // The attribution line, when the quote has none, sits right after the
      // quote (image on the left) or right after the image (image on the
      // right).
      $after = $i + ($image_left ? 1 : 2);
      $cite = trim((string) ($p['cite'] ?? ''));
      $took_line = FALSE;
      if ($cite === '' && ($line = self::attributionLine($parts[$after] ?? NULL)) !== NULL) {
        $cite = $line;
        $took_line = TRUE;
      }
      if ($cite === '') {
        $out[] = $p;
        continue;
      }
      if ($image_left) {
        array_pop($out);
      }
      $out[] = ['type' => 'quote_callout', 'image' => $image_left ? $prev : $next, 'position' => $image_left ? 'left' : 'right', 'cite' => $cite] + $p;
      $i = $took_line ? $after : $i + ($image_right ? 1 : 0);
    }
    return $out;
  }

  /**
   * The speaker from a text part that is only a short dash line, or NULL.
   *
   * "-Amber Griffo, Psychiatric Mental Health Nurse Practitioner program"
   * gives "Amber Griffo, Psychiatric Mental Health Nurse Practitioner
   * program". One paragraph, at most 150 characters, starting with a hyphen,
   * en dash or em dash.
   */
  public static function attributionLine(?array $part): ?string {
    if (($part['type'] ?? '') !== 'text') {
      return NULL;
    }
    $html = (string) ($part['html'] ?? '');
    if (preg_match_all('/<(p|div|li|h[1-6])\b/i', $html) > 1) {
      return NULL;
    }
    $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    if (mb_strlen($text) > 150 || !preg_match('/^[\x{2014}\x{2013}-]+\s*(\S.*)$/u', $text, $m)) {
      return NULL;
    }
    return trim($m[1]);
  }

  /**
   * Whether an image is portrait or close to square (fits a quote callout).
   */
  public static function portraitish(int $w, int $h, float $max_ratio = 1.25): bool {
    return $w > 0 && $h > 0 && $w <= $max_ratio * $h;
  }

  /**
   * Whether an image is clearly taller than wide (Spotlight - Portrait).
   */
  public static function portrait(int $w, int $h): bool {
    return $w > 0 && $h >= 1.15 * $w;
  }

  /**
   * Splits a text part around a run of question-and-answer pairs.
   *
   * @return array|null
   *   [text?, accordion, text?] parts, or NULL when there is no clean run.
   */
  public static function faqSplit(string $html): ?array {
    if (substr_count($html, '?') < 3 || preg_match('/\[\/?accordion/i', $html)) {
      return NULL;
    }
    $doc = new \DOMDocument();
    libxml_use_internal_errors(TRUE);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="faq-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('faq-root');
    if (!$root) {
      return NULL;
    }
    $nodes = [];
    foreach ($root->childNodes as $c) {
      if ($c instanceof \DOMText && trim(str_replace("\xC2\xA0", ' ', $c->textContent)) === '') {
        continue;
      }
      $nodes[] = $c;
    }
    // Classify: q = question, h = other heading, a = anything else.
    $kind = [];
    $qstyle = NULL;
    foreach ($nodes as $i => $node) {
      [$k, $style] = self::questionKind($node);
      $kind[$i] = $k;
      if ($k === 'q') {
        $qstyle = $qstyle ?? $style;
        if ($style !== $qstyle) {
          // One FAQ uses one question style; a mix is a page, not an FAQ.
          $kind[$i] = 'h';
        }
      }
    }
    // The longest run: q a+ q a+ q a+ ..., stopping at another heading.
    $best = NULL;
    $count = count($nodes);
    for ($s = 0; $s < $count; $s++) {
      if ($kind[$s] !== 'q') {
        continue;
      }
      $items = [];
      $i = $s;
      while ($i < $count && $kind[$i] === 'q') {
        $answer = [];
        $j = $i + 1;
        while ($j < $count && $kind[$j] === 'a') {
          $answer[] = $nodes[$j];
          $j++;
        }
        $answer_text = trim(str_replace("\xC2\xA0", ' ', implode(' ', array_map(static fn($n) => $n->textContent, $answer))));
        if ($answer_text === '') {
          break;
        }
        $items[] = [$nodes[$i], $answer, $j];
        $i = $j;
      }
      if (count($items) >= 3 && (!$best || count($items) > count($best['items']))) {
        $best = ['start' => $s, 'end' => $items[count($items) - 1][2], 'items' => $items];
      }
    }
    if (!$best) {
      return NULL;
    }
    // An interview, not an FAQ: a speaker label ("YNM:", "KEETER:",
    // "Dr. Nelson:") leads a question or an answer, or the questions are long
    // conversational ones.
    $label = '/^(?!Q\s*[:.]|A\s*[:.])[\p{Lu}][\p{L}.\'\x{2019}&\- ]{0,40}:\s/u';
    $qlen = 0;
    foreach ($best['items'] as [$q, $answer]) {
      $qt = trim(str_replace("\xC2\xA0", ' ', $q->textContent));
      $at = $answer ? trim(str_replace("\xC2\xA0", ' ', $answer[0]->textContent)) : '';
      if (preg_match($label, $qt) || preg_match($label, $at)) {
        return NULL;
      }
      $qlen += mb_strlen($qt);
    }
    if ($qlen / count($best['items']) > 110) {
      return NULL;
    }
    // Checked against 90 fleet matches (overnight Dec 15): numbered or
    // lettered questions are interviews, statements or reading lists; "you"
    // questions with first-person answers are interviews; an answer that is
    // only a link isn't an FAQ answer.
    $you = $me = $first_person = $thin = 0;
    foreach ($best['items'] as [$q, $answer]) {
      $qt = trim(str_replace("\xC2\xA0", ' ', $q->textContent));
      if (preg_match('/^(?:Q\s*[:.]\s*)?(?:\d{1,2}|[A-Z])[.)]\s/u', $qt)) {
        return NULL;
      }
      $you += (int) preg_match('/\b(you|your)\b/i', $qt);
      $me += (int) preg_match('/\b(I|my|me|we|our)\b/', $qt);
      $at = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', implode(' ', array_map(static fn($n) => $n->textContent, $answer)))));
      $at = preg_replace('/^A\s*[:.]\s*/i', '', $at);
      $first_person += (int) preg_match("/^(I|I'm|I\x{2019}m|I've|I\x{2019}ve)\b/u", $at);
      $link_text = '';
      foreach ($answer as $n) {
        if ($n instanceof \DOMElement) {
          foreach ($n->getElementsByTagName('a') as $a) {
            $link_text .= $a->textContent;
          }
        }
      }
      $thin += (int) ((trim($link_text) !== '' && mb_strlen($at) - mb_strlen(trim($link_text)) < 15) || preg_match('/\bpp\.\s*\d/', $at));
    }
    $n_items = count($best['items']);
    if ($first_person * 2 > $n_items || $thin * 2 > $n_items) {
      return NULL;
    }
    $save = static function (array $list) use ($doc): string {
      $h = '';
      foreach ($list as $n) {
        $h .= $doc->saveHTML($n);
      }
      return trim($h);
    };
    $acc = [];
    foreach ($best['items'] as [$q, $answer]) {
      $question = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $q->textContent)));
      $question = preg_replace('/^Q\s*[:.]\s*/i', '', $question);
      $a_html = $save($answer);
      $a_html = preg_replace('#^((?:<(?:p|div|span|strong|b|em)\b[^>]*>\s*)*)(?:&nbsp;|\s)*A\s*[:.](?:&nbsp;|\s)*((?:</(?:strong|b|span|em)>\s*)*)#i', '$1$2', $a_html);
      $acc[] = ['heading' => $question, 'html' => $a_html];
    }
    $out = [];
    $before = $save(array_slice($nodes, 0, $best['start']));
    if ($before !== '') {
      $out[] = ['type' => 'text', 'html' => $before];
    }
    $out[] = ['type' => 'accordion', 'items' => $acc, 'rule' => 'gap-faq-accordion'];
    $after = $save(array_slice($nodes, $best['end']));
    if ($after !== '') {
      $out[] = ['type' => 'text', 'html' => $after];
    }
    return $out;
  }

  /**
   * [kind, style] for one node: kind q (question), h (heading) or a.
   */
  private static function questionKind(\DOMNode $node): array {
    if (!$node instanceof \DOMElement) {
      return ['a', NULL];
    }
    $tag = strtolower($node->tagName);
    $text = trim(preg_replace('/\s+/u', ' ', str_replace("\xC2\xA0", ' ', $node->textContent)));
    $is_q = $text !== '' && mb_strlen($text) <= 250 && str_ends_with($text, '?');
    if (in_array($tag, ['h2', 'h3', 'h4', 'h5', 'h6'], TRUE)) {
      return [$is_q ? 'q' : 'h', $tag];
    }
    if ($tag === 'p') {
      if (preg_match('/^Q\s*[:.]\s*\S/i', $text) && mb_strlen($text) <= 300) {
        return ['q', 'qprefix'];
      }
      // A paragraph that is only bold text ending in "?".
      $bold = '';
      $other = FALSE;
      foreach ($node->childNodes as $c) {
        if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['strong', 'b'], TRUE)) {
          $bold .= $c->textContent;
        }
        elseif ($c instanceof \DOMElement && strtolower($c->tagName) === 'br') {
          continue;
        }
        elseif (trim(str_replace("\xC2\xA0", ' ', $c->textContent)) !== '') {
          $other = TRUE;
        }
      }
      if (!$other && $is_q && trim($bold) !== '') {
        return ['q', 'bold'];
      }
    }
    return ['a', NULL];
  }

}
