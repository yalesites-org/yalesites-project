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
  public static function apply(array $parts, array &$notes = []): array {
    // Overnight before/after runs: a gap_rules_off file in the module folder
    // turns these rules off, so the same converter can make the "before".
    if (file_exists(dirname(__DIR__, 5) . '/gap_rules_off')) {
      return $parts;
    }
    $out = [];
    foreach ($parts as $part) {
      if (($part['type'] ?? '') === 'text' && self::$faqAllowed && ($split = self::faqSplit((string) $part['html']))) {
        array_push($out, ...$split);
        $notes[] = 'Question headings became an Accordion (gap-faq-accordion)';
        continue;
      }
      $out[] = $part;
    }
    if (self::QUOTE_CALLOUTS_ON) {
      $out = self::quoteCallouts($out, $notes);
    }
    return $out;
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
