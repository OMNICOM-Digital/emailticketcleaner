<?php

/**
 * -------------------------------------------------------------------------
 * Email Ticket Cleaner plugin for GLPI
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2026 OMNICOM s.r.o.
 * @license   GPL-3.0-or-later https://www.gnu.org/licenses/gpl-3.0.html
 * @link      https://github.com/OMNICOM-Digital/emailticketcleaner
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Emailticketcleaner;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use RuntimeException;

/**
 * Pure cleaning logic: no GLPI calls, no writes, identical on GLPI 11 and 12 (context/02).
 *
 * Input at hook time (PROJECT-REFERENCE §7):
 * - HTML mails: raw HTML of the <body> part, <style>/<script>/MSO conditionals already removed by core (M4, M5);
 *   inline images appear as `<img id="<uuid>" width height>` when attachments are enabled (M6).
 * - Plain-text mails: raw text (M9) — stays plain text; only sign-off phrases and regex rules apply.
 *
 * Order (HTML): 1. block removal  2. cut at the earliest signature / quote marker  3. sign-off cut
 *               4. regex rules on text  5. formatting strip  6. trim empty leading/trailing blocks.
 *               With quote removal off, 2. and 3. are made in each message of the thread and stop where the next
 *               quoted message starts (F-08).
 *
 * Security (04): output is a subset of the input — nodes, attributes and text are removed, never added (P1);
 * regex errors abort the whole clean so the caller keeps the original (P2, P3); work is bounded by input size,
 * the libxml defaults (no network, no external entities — LIBXML_NONET) and a lowered PCRE backtrack limit (P7).
 */
final class Cleaner
{
    /** 04 P7: larger bodies are not cleaned. */
    public const MAX_INPUT_BYTES = 2_000_000;

    /** 04 P2: backtracking bound for admin regexes while cleaning (PHP default is 1 000 000). */
    private const PCRE_BACKTRACK_LIMIT = '100000';

    private const ROOT_ID = 'etc-root-9f3a';

    /** Tags kept by the formatting strip; any other element is unwrapped (its content stays). */
    private const KEEP_TAGS = [
        'a', 'b', 'strong', 'i', 'em', 'u', 's', 'sub', 'sup', 'br', 'p', 'div', 'blockquote', 'pre', 'code',
        'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'img', 'hr',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    ];

    /** Attributes kept by the formatting strip, per tag. `img id` is GLPI's document tag (§7 M6). */
    private const KEEP_ATTRIBUTES = [
        'a'   => ['href', 'title'],
        'img' => ['id', 'src', 'alt', 'width', 'height'],
        'td'  => ['colspan', 'rowspan'],
        'th'  => ['colspan', 'rowspan'],
        'ol'  => ['start', 'type'],
    ];

    /** Removed together with their content. */
    /** id of the block that holds new Outlook's / Outlook on the web's signature template (F-07). */
    private const OUTLOOK_SIGNATURE_ID = 'Signature';

    private const DROP_TAGS = ['script', 'style', 'head', 'meta', 'title', 'link', 'object', 'embed', 'iframe', 'form'];

    private const BLOCK_TAGS = [
        'p', 'div', 'blockquote', 'pre', 'ul', 'ol', 'li', 'table', 'tr', 'td', 'th', 'hr', 'h1', 'h2', 'h3', 'h4',
        'h5', 'h6', 'tbody', 'thead', 'tfoot',
    ];

    /** @var list<string> */
    private array $applied = [];

    /** @var list<string> */
    private array $removed_image_tags = [];

    /** 04 P7: with quote removal off, emails with more signature or quote markers than this get no thread cuts. */
    private const MAX_THREAD_MARKERS = 500;

    /**
     * Header labels that start the header block of a quoted message ("From:" in the languages of the default
     * sign-off list, plus Nordic and German as mail clients write them).
     */
    private const QUOTE_HEADER_LABELS = [
        'From', 'Fra', 'Från', 'Von', 'De', 'Da', 'Van', 'Od', 'Feladó', 'Lähettäjä', 'Šalje', 'Pošiljatelj', 'Од',
    ];

    /**
     * Quote removal off: where a quoted message starts even without a quote marker (finding F-08). A mail client
     * that receives a quote can drop its marker (Outlook removes Gmail's "gmail_quote" class), leaving a bare
     * blockquote, often after a short attribution line ending in ":" ("On ..., ... wrote:"). These only stop a
     * signature or sign-off cut, they never start one, so they can only keep more of the email (04 P6).
     */
    private const THREAD_BOUNDARY_QUERIES = [
        './/blockquote',
        // From each blockquote one element back (not every element forward: that is quadratic in siblings, 04 P7).
        './/blockquote/preceding-sibling::*[1][string-length(normalize-space(.)) <= 300]'
            . '[substring(normalize-space(.), string-length(normalize-space(.))) = ":"]',
        // A separator line: <hr>, or a text line of dashes or underscores ("-----Original Message-----").
        './/hr',
        './/text()[string-length(normalize-space(.)) <= 80]'
            . '[starts-with(normalize-space(.), "-----") or starts-with(normalize-space(.), "_____")]',
        // The header block of a quoted message: a text node starting with a header label (classic Outlook,
        // plain headers). Text nodes, not elements: an element's string value would be computed per ancestor.
        // Built from QUOTE_HEADER_LABELS in threadBoundaryQueries().
    ];

    /** Visible text or image known to come before the cut points: lets hasEnoughBefore() answer without a scan. */
    private ?DOMNode $content_anchor = null;

    /**
     * @param array<string, string>                                 $settings Settings::getAll()
     * @param list<array{id: int, pattern: string, target: string}> $rules    active rules in order
     */
    public function __construct(
        private readonly array $settings,
        private readonly array $rules,
    ) {}

    /**
     * @throws RuntimeException on a regex runtime error (caller keeps the original, 04 P3)
     */
    public function clean(string $content, bool $is_html, ?string $title): CleanResult
    {
        if (strlen($content) > self::MAX_INPUT_BYTES) {
            return CleanResult::unchanged($content);
        }

        $this->applied            = [];
        $this->removed_image_tags = [];
        $this->content_anchor     = null;

        $previous_limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', self::PCRE_BACKTRACK_LIMIT);
        try {
            $new_content = $is_html ? $this->cleanHtml($content) : $this->cleanText($content);
            $new_title   = $title !== null ? $this->applyRules($title, Pattern::TARGET_TITLE) : null;
        } finally {
            ini_set('pcre.backtrack_limit', $previous_limit === false ? '1000000' : $previous_limit);
        }

        $title_changed = $title !== null && $new_title !== null && $new_title !== $title && trim($new_title) !== '';
        if ($title_changed) {
            $this->applied[] = 'title-rules';
        }

        return new CleanResult(
            content: $new_content ?? $content,
            title: $title_changed ? trim($new_title) : null,
            removed_image_tags: array_values(array_unique($this->removed_image_tags)),
            applied: array_values(array_unique($this->applied)),
            content_changed: $new_content !== null,
        );
    }

    // ---------------------------------------------------------------------------------------------------------
    // Plain text
    // ---------------------------------------------------------------------------------------------------------

    /**
     * Plain text with quote removal off (finding F-08): cut from a sign-off line only up to the next line that
     * starts a quoted message, in each message of the thread. Like the HTML boundaries, these lines only stop a
     * cut, so a wrong match keeps more text, never less.
     *
     * @param list<string> $lines
     * @param array<string, true> $phrases
     * @return list<string>|null the kept lines, or null when nothing was cut
     */
    private function cutTextAtSignoffKeepingQuotes(array $lines, array $phrases): ?array
    {
        $kept    = [];
        $cutting = false;
        $cut     = false;
        foreach ($lines as $index => $line) {
            if ($cutting && !$this->isTextQuoteStart($lines, $index)) {
                continue;
            }
            $cutting = false;
            if ($index > 0 && isset($phrases[self::normalisePhrase($line)])) {
                $cutting = $cut = true;
                continue;
            }
            $kept[] = $line;
        }
        return $cut ? $kept : null;
    }

    /**
     * Whether this plain-text line starts a quoted message: a ">" quote line, a separator line of dashes or
     * underscores, a header line ("From: ...", QUOTE_HEADER_LABELS), or a short line ending in ":" that is followed
     * by a ">" quote line ("On ..., ... wrote:").
     *
     * @param list<string> $lines
     */
    private function isTextQuoteStart(array $lines, int $index): bool
    {
        $line = trim($lines[$index]);
        if ($line === '') {
            return false;
        }
        if (str_starts_with($line, '>') || preg_match('/^(?:-{5,}|_{5,})/u', $line) === 1) {
            return true;
        }
        foreach (self::QUOTE_HEADER_LABELS as $label) {
            if (str_starts_with($line, $label . ':')) {
                return true;
            }
        }
        if (mb_strlen($line) <= 300 && str_ends_with($line, ':')) {
            for ($next = $index + 1, $total = count($lines); $next < $total; $next++) {
                $following = trim($lines[$next]);
                if ($following !== '') {
                    return str_starts_with($following, '>');
                }
            }
        }
        return false;
    }

    /** @return string|null cleaned text, or null when nothing changed */
    private function cleanText(string $content): ?string
    {
        $text = $content;

        if (Settings::isEnabled($this->settings, Settings::SIGNOFF_RULES)) {
            $lines  = preg_split('/\R/u', $text);
            if ($lines === false) {
                throw new RuntimeException('pcre');
            }
            $phrases = $this->signoffPhrases();
            if (!Settings::isEnabled($this->settings, Settings::QUOTE_MARKERS)) {
                $kept = $this->cutTextAtSignoffKeepingQuotes($lines, $phrases);
                if ($kept !== null) {
                    $text            = implode("\n", $kept);
                    $this->applied[] = 'signoff';
                }
            } else {
                foreach ($lines as $index => $line) {
                    if ($index > 0 && isset($phrases[self::normalisePhrase($line)])) {
                        $text            = implode("\n", array_slice($lines, 0, $index));
                        $this->applied[] = 'signoff';
                        break;
                    }
                }
            }
        }

        $text = $this->applyRules($text, Pattern::TARGET_BODY);
        $text = rtrim($text);

        return $text === rtrim($content) ? null : $text;
    }

    // ---------------------------------------------------------------------------------------------------------
    // HTML
    // ---------------------------------------------------------------------------------------------------------

    /** @return string|null cleaned HTML, or null when nothing changed */
    private function cleanHtml(string $content): ?string
    {
        if (!mb_check_encoding($content, 'UTF-8')) {
            return null;
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
            . '<body><div id="' . self::ROOT_ID . '">' . $content . '</div></body></html>';
        $previous = libxml_use_internal_errors(true);
        try {
            // 04 P7: LIBXML_NONET — no network access; HTML parsing never loads external entities.
            $loaded = $doc->loadHTML($wrapped, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $loaded ? $doc->getElementById(self::ROOT_ID) : null;
        if (!$root instanceof DOMElement) {
            return null;
        }
        $xpath   = new DOMXPath($doc);
        $changed = false;

        if (Settings::isEnabled($this->settings, Settings::BLOCK_MARKERS)) {
            $changed = $this->removeBlocks($xpath, $root) || $changed;
        }

        // Quote removal off: the quoted messages are kept, so the signature and sign-off cuts stop where the next
        // quoted message starts and are made in each message of the thread (finding F-08). The quote markers then
        // only mark these boundaries; nothing is cut at them.
        $keep_quotes = !Settings::isEnabled($this->settings, Settings::QUOTE_MARKERS);

        $cut_selectors = [];
        if (Settings::isEnabled($this->settings, Settings::SIGNATURE_MARKERS)) {
            $cut_selectors['signature'] = Settings::getList($this->settings, Settings::SIGNATURE_MARKER_LIST);
        }
        if (!$keep_quotes) {
            $cut_selectors['quote'] = Settings::getList($this->settings, Settings::QUOTE_MARKER_LIST);
        }
        if ($keep_quotes && isset($cut_selectors['signature'])) {
            $changed = $this->cutSignaturesKeepingQuotes($xpath, $root, $cut_selectors['signature']) || $changed;
        } elseif ($cut_selectors !== []) {
            $changed = $this->cutAtEarliestMarker($xpath, $root, $cut_selectors) || $changed;
        }

        if (Settings::isEnabled($this->settings, Settings::SIGNOFF_RULES)) {
            $changed = ($keep_quotes ? $this->cutAtSignoffKeepingQuotes($xpath, $root) : $this->cutAtSignoff($root))
                || $changed;
        }

        $changed = $this->applyRulesToTextNodes($root) || $changed;

        if (Settings::isEnabled($this->settings, Settings::FORMATTING_STRIP)) {
            $changed = $this->stripFormatting($root) || $changed;
        }

        if (!$changed) {
            return null;
        }

        $this->trimEmptyEdges($root);

        $html = '';
        foreach ($root->childNodes as $child) {
            $html .= $doc->saveHTML($child);
        }
        return trim($html);
    }

    private function removeBlocks(DOMXPath $xpath, DOMElement $root): bool
    {
        $removed = false;
        foreach (Settings::getList($this->settings, Settings::BLOCK_MARKER_LIST) as $selector) {
            $query = Selector::toXPath($selector);
            $nodes = $query !== null ? $xpath->query($query, $root) : false;
            if ($nodes === false) {
                continue;
            }
            foreach (iterator_to_array($nodes) as $node) {
                if ($node->parentNode !== null && $this->isInside($node, $root)) {
                    $this->remove($node);
                    $removed = true;
                }
            }
        }
        if ($removed) {
            $this->applied[] = 'blocks';
        }
        return $removed;
    }

    /**
     * Cut at the first marker (in document order) of any enabled list: the marker and everything after it go.
     *
     * A cut must leave content before it (min_remaining_chars of text, or an image). New Outlook / Outlook on the web
     * put the whole signature template in <div id="Signature">, and a user who clicks into its first (empty) line
     * types the message inside that div (seen live on glpi-demo, 2026-11-26). For a signature marker that would leave
     * nothing, the cut moves inside the marker, to its first child holding a <table> (the signature card), if what
     * comes before that child is enough. Otherwise the marker is skipped and the next one is tried; the fail-safe in
     * ImportHook still guards the end result.
     *
     * Outlook's own <div id="Signature"> block is never cut as a whole (finding F-07, glpi-demo tickets 322 and 328):
     * a sender can type or paste into it, so the cut goes where the signature itself starts (outlookSignatureCut()).
     *
     * @param array<string, list<string>> $lists feature name => selectors
     */
    private function cutAtEarliestMarker(DOMXPath $xpath, DOMElement $root, array $lists): bool
    {
        $candidates = [];
        foreach ($lists as $name => $selectors) {
            foreach ($selectors as $selector) {
                $query = Selector::toXPath($selector);
                $nodes = $query !== null ? $xpath->query($query, $root) : false;
                if ($nodes === false || $nodes->length === 0) {
                    continue;
                }
                $candidates[] = [$nodes->item(0), $name]; // XPath node-sets are in document order
            }
        }
        usort($candidates, fn(array $a, array $b): int => $a[0]->isSameNode($b[0]) ? 0 : ($this->isBefore($a[0], $b[0]) ? -1 : 1));

        foreach ($candidates as [$node, $feature]) {
            if ($node->parentNode === null) {
                continue;
            }
            if ($feature === 'signature') {
                $split = $this->signatureSplit($node, $root);
                if ($split !== null) {
                    $this->cutFrom($split, $root);
                    $this->applied[] = 'signature';
                    return true;
                }
                continue;
            }
            if ($this->hasEnoughBefore($node, $root)) {
                $this->cutFrom($node, $root);
                $this->applied[] = (string) $feature;
                return true;
            }
        }
        return false;
    }

    /**
     * Where to cut for a signature marker, or null to leave it alone (nothing the sender wrote would remain).
     *
     * Outlook's own block can also hold what the sender typed or pasted (finding F-07): it is never cut as a whole,
     * the cut goes where the signature itself starts (04 P6). Any other marker is cut where it starts if something
     * comes before it, else at its signature card (F-04) if something comes before that.
     */
    private function signatureSplit(DOMNode $node, DOMElement $root): ?DOMNode
    {
        if ($this->isOutlookTemplate($node)) {
            return $this->outlookSignatureCut($node, $root);
        }
        if ($this->hasEnoughBefore($node, $root)) {
            return $node;
        }
        if ($node instanceof DOMElement) {
            $card = $this->findSignatureCard($node);
            if ($card !== null && $this->hasEnoughBefore($card, $root)) {
                return $card;
            }
        }
        return null;
    }

    /**
     * Quote removal off (finding F-08): remove the signature of every message in the thread — the reply's and each
     * quoted message's — but only up to the start of the next quoted message, so the quoted messages stay.
     *
     * Before 1.1.0 a signature cut always ran to the end of the email, so with quote removal off the thread was
     * still lost whenever the reply had a signature (an Outlook reply puts the quoted message below it).
     *
     * @param list<string> $selectors signature markers
     */
    private function cutSignaturesKeepingQuotes(DOMXPath $xpath, DOMElement $root, array $selectors): bool
    {
        $candidates = $this->markerNodes($xpath, $root, $selectors);
        $boundaries = $this->markerNodes(
            $xpath,
            $root,
            Settings::getList($this->settings, Settings::QUOTE_MARKER_LIST),
            self::threadBoundaryQueries(),
        );
        if ($candidates === null || $boundaries === null) {
            return false; // 04 P6/P7: too many markers to handle safely — leave the email to the fail-safe as it is
        }
        $after      = null; // the boundary of the last cut: later cuts only in the messages after it
        $next       = 0;    // index into $boundaries: cut points only move forward
        $cut        = false;
        foreach ($candidates as $node) {
            if (!$this->isInside($node, $root) || ($after !== null && !$this->isBefore($after, $node))) {
                continue;
            }
            $split = $this->signatureSplit($node, $root);
            if ($split === null) {
                continue;
            }
            $boundary = $this->nextBoundary($split, $boundaries, $next, $root);
            $this->cutUntil($split, $boundary, $root);
            $cut = true;
            if ($boundary === null) {
                break;
            }
            $after = $boundary;
        }
        if ($cut) {
            $this->applied[] = 'signature';
        }
        return $cut;
    }

    /** @return list<string> THREAD_BOUNDARY_QUERIES plus the header-label query. */
    private static function threadBoundaryQueries(): array
    {
        $labels = array_map(
            static fn(string $label): string => 'starts-with(normalize-space(.), "' . $label . ':")',
            self::QUOTE_HEADER_LABELS,
        );
        return [...self::THREAD_BOUNDARY_QUERIES, './/text()[' . implode(' or ', $labels) . ']'];
    }

    /**
     * Every node matching any of the selectors, in document order, each once (an XPath union: node-sets are ordered
     * and free of duplicates). Null when there are more than MAX_THREAD_MARKERS (04 P7). The selectors are counted
     * one by one first, so large node-sets are never merged.
     *
     * @param list<string> $selectors
     * @param list<string> $extra_queries fixed XPath expressions, relative to $root (THREAD_BOUNDARY_QUERIES)
     * @return list<DOMNode>|null
     */
    private function markerNodes(DOMXPath $xpath, DOMElement $root, array $selectors, array $extra_queries = []): ?array
    {
        $queries = [];
        $total   = 0;
        foreach ([...array_map(Selector::toXPath(...), $selectors), ...$extra_queries] as $query) {
            $count = $query !== null ? $xpath->evaluate('count(' . $query . ')', $root) : 0;
            if (!is_numeric($count) || $count <= 0) {
                continue;
            }
            $total += (int) $count;
            if ($total > self::MAX_THREAD_MARKERS) {
                return null;
            }
            $queries[] = $query;
        }
        if ($queries === []) {
            return [];
        }
        $found = $xpath->query(implode(' | ', $queries), $root);
        if ($found === false) {
            return [];
        }
        $nodes = [];
        foreach ($found as $node) {
            $nodes[] = $node;
        }
        return $nodes;
    }

    /**
     * The first quote marker that starts after $node (inside it or after it in document order, not around it), or
     * null when no quoted message follows. $next only moves forward: the nodes asked about come in document order.
     *
     * @param list<DOMNode> $boundaries in document order
     */
    private function nextBoundary(DOMNode $node, array $boundaries, int &$next, DOMElement $root): ?DOMNode
    {
        for ($count = count($boundaries); $next < $count; $next++) {
            $boundary = $boundaries[$next];
            if ($this->isInside($boundary, $root) && $this->isBefore($node, $boundary)) {
                return $boundary;
            }
        }
        return null;
    }

    /**
     * Remove $node and everything after it in document order up to (not including) $boundary and the elements
     * around it; without a boundary, up to the end (cutFrom()). The elements that hold the boundary stay, so the
     * quoted message keeps its place in the structure.
     */
    private function cutUntil(DOMNode $node, ?DOMNode $boundary, DOMElement $root): void
    {
        if ($boundary === null) {
            $this->cutFrom($node, $root);
            return;
        }
        $remove = [];
        if ($node->isSameNode($boundary) || $this->isInsideNode($boundary, $node)) {
            $this->collectBefore($node, $boundary, $remove);
        } else {
            $remove[] = $node;
            for ($current = $node; $current !== null && !$current->isSameNode($root); $current = $current->parentNode) {
                for ($sibling = $current->nextSibling; $sibling !== null; $sibling = $sibling->nextSibling) {
                    if ($sibling->isSameNode($boundary) || $this->isInsideNode($boundary, $sibling)) {
                        $this->collectBefore($sibling, $boundary, $remove);
                        break 2;
                    }
                    $remove[] = $sibling;
                }
            }
        }
        foreach ($remove as $item) {
            $this->remove($item);
        }
    }

    /**
     * Collect the descendants of $container that come before $boundary (which is $container itself or inside it),
     * without the elements that hold the boundary.
     *
     * @param list<DOMNode> $remove
     */
    private function collectBefore(DOMNode $container, DOMNode $boundary, array &$remove): void
    {
        while (!$container->isSameNode($boundary)) {
            $next = null;
            foreach ($container->childNodes as $child) {
                if ($child->isSameNode($boundary) || $this->isInsideNode($boundary, $child)) {
                    $next = $child;
                    break;
                }
                $remove[] = $child;
            }
            if ($next === null) {
                return;
            }
            $container = $next;
        }
    }

    /**
     * Outlook (new / on the web) inserts the whole signature template, starting with empty lines, as
     * <div id="Signature">; the sender's cursor can land inside it. Other clients' markers (Gmail, Apple Mail,
     * Thunderbird, Edison, Outlook mobile) wrap only the signature itself and start with it, so F-07 applies to
     * this block only.
     *
     * @phpstan-assert-if-true DOMElement $node
     */
    private function isOutlookTemplate(DOMNode $node): bool
    {
        // Outlook renames ids in received mail, one "x_" per quoting level: x_Signature, x_x_Signature, ...
        return $node instanceof DOMElement
            && preg_match('/^(?:x_)*' . self::OUTLOOK_SIGNATURE_ID . '$/D', $node->getAttribute('id')) === 1;
    }

    /**
     * Whether the signature block begins with something the sender wrote (text or an image) rather than with the
     * empty line(s) Outlook puts at the top of its signature template (every #Signature in the client samples and
     * on glpi-demo starts with <div><br></div>). Whitespace-only text between elements is ignored.
     */
    private function startsWithSenderContent(DOMElement $marker): bool
    {
        foreach (iterator_to_array($marker->childNodes) as $child) {
            if ($child instanceof DOMText && self::normalisePhrase($child->data) === '') {
                continue;
            }
            if ($child instanceof DOMText || $child instanceof DOMElement) {
                return !$this->isEmptyNode($child);
            }
        }
        return false;
    }

    /**
     * First empty line among the marker's children that follows the sender's content: the boundary between what was
     * typed into the template's first line and the signature itself. Null when no empty line follows (the boundary
     * is unknown, so nothing is cut).
     */
    private function firstEmptyLineAfterContent(DOMElement $marker): ?DOMNode
    {
        $seen_content = false;
        foreach (iterator_to_array($marker->childNodes) as $child) {
            if ($child instanceof DOMText && self::normalisePhrase($child->data) === '') {
                continue;
            }
            if (!$child instanceof DOMText && !$child instanceof DOMElement) {
                continue;
            }
            if (!$this->isEmptyNode($child)) {
                $seen_content = true;
            } elseif ($seen_content) {
                return $child;
            }
        }
        return null;
    }

    /**
     * Where to cut inside Outlook's <div id="Signature"> block (F-07), or null to leave the block alone.
     *
     * 1. The block starts with sender content (the template's first empty line was typed or pasted into):
     *    the signature card (F-04), else the first empty line after that content, if enough comes before it.
     * 2. Otherwise the line where the signature text starts (signatureStart()), so a picture pasted above the
     *    signature's first line stays. If nothing the sender wrote comes before it, the card (F-04) is tried.
     */
    private function outlookSignatureCut(DOMElement $marker, DOMElement $root): ?DOMNode
    {
        if ($this->startsWithSenderContent($marker)) {
            foreach ([$this->findSignatureCard($marker), $this->firstEmptyLineAfterContent($marker)] as $candidate) {
                if ($candidate !== null && $this->hasEnoughBefore($candidate, $root)) {
                    return $candidate;
                }
            }
        }
        $start = $this->signatureStart($marker);
        if ($this->hasEnoughBefore($start, $root)) {
            return $start;
        }
        $card = $this->findSignatureCard($marker);
        return ($card !== null && $this->hasEnoughBefore($card, $root)) ? $card : null;
    }

    /**
     * The line of the block where the signature's first text is: going down from the block, the child that holds
     * the first text, descending further only while an image comes before that text inside the child (a pasted
     * picture sharing a container with the signature lines, glpi-demo ticket 328). Tables (signature cards) are
     * never entered, so a card is cut whole with its logo. A block without text is cut whole.
     */
    private function signatureStart(DOMElement $marker): DOMNode
    {
        $first = null;
        foreach ($this->textNodes($marker) as $text) {
            if (self::normalisePhrase($text->data) !== '') {
                $first = $text;
                break;
            }
        }
        if ($first === null) {
            return $marker;
        }
        $container = $marker;
        for ($depth = 0; $depth < 10; $depth++) {
            $child = $first;
            while ($child->parentNode !== null && !$child->parentNode->isSameNode($container)) {
                $child = $child->parentNode;
            }
            if (!$child instanceof DOMElement || strtolower($child->tagName) === 'table') {
                return $child;
            }
            $image_first = false;
            foreach ($child->getElementsByTagName('img') as $image) {
                if ($this->isBefore($image, $first)) {
                    $image_first = true;
                    break;
                }
            }
            if (!$image_first) {
                return $child;
            }
            $container = $child;
        }
        return $container;
    }

    /** First descendant of a signature marker, on the way down single wrappers, that holds a <table>. */
    private function findSignatureCard(DOMElement $marker): ?DOMNode
    {
        $container = $marker;
        for ($depth = 0; $depth < 5; $depth++) {
            $elements = array_values(array_filter(
                iterator_to_array($container->childNodes),
                static fn($n): bool => $n instanceof DOMElement,
            ));
            foreach ($elements as $child) {
                if (strtolower($child->tagName) === 'table' || $child->getElementsByTagName('table')->length > 0) {
                    // Descend when the table sits inside the only element child (a wrapper div).
                    if (count($elements) === 1 && strtolower($child->tagName) !== 'table') {
                        $container = $child;
                        continue 2;
                    }
                    return $child;
                }
            }
            return null;
        }
        return null;
    }

    /**
     * Whether anything the sender wrote (any visible text or an image) comes before $node, outside it.
     *
     * Deliberately not the admin's "minimum remaining characters": that threshold is the final fail-safe in
     * ImportHook (keep the original mail). Using it here would skip the cut instead and import the mail with its
     * signature but stripped formatting (found while preparing the 1.0.0 test round, scope item F-01).
     */
    private function hasEnoughBefore(DOMNode $node, DOMElement $root): bool
    {
        $anchor = $this->content_anchor;
        $known  = $anchor !== null && $this->isInside($anchor, $root) && $this->isBefore($anchor, $node);
        if ($known && !$this->isInsideNode($anchor, $node)) {
            return true;
        }
        $min    = 1;
        $length = 0;
        foreach ($this->textNodes($root) as $text) {
            if (!$this->isBefore($text, $node)) {
                break;
            }
            if (!$this->isInsideNode($text, $node)) {
                $length += mb_strlen(preg_replace('/[\s\p{Z}]+/u', '', $text->data) ?? '');
                if ($length >= $min) {
                    $this->content_anchor = $text;
                    return true;
                }
            }
        }
        foreach ($root->getElementsByTagName('img') as $image) {
            if (!$this->isBefore($image, $node)) {
                break;
            }
            if (!$this->isInsideNode($image, $node)) {
                $this->content_anchor = $image;
                return true;
            }
        }
        return false;
    }

    private function isInsideNode(DOMNode $node, DOMNode $ancestor): bool
    {
        for ($n = $node->parentNode; $n !== null; $n = $n->parentNode) {
            if ($n->isSameNode($ancestor)) {
                return true;
            }
        }
        return false;
    }

    /** Cut from the first text node that is a sign-off phrase on its own line (04 / scope: own line only). */
    private function cutAtSignoff(DOMElement $root): bool
    {
        $phrases = $this->signoffPhrases();
        if ($phrases === []) {
            return false;
        }
        $seen_text = false;
        foreach ($this->textNodes($root) as $text) {
            $normalised = self::normalisePhrase($text->data);
            if ($normalised === '') {
                continue;
            }
            // Never cut at the very first line: the message would be empty (the fail-safe would keep it anyway).
            if ($seen_text && isset($phrases[$normalised]) && $this->isOwnLine($text)) {
                $this->cutFrom($text, $root);
                $this->applied[] = 'signoff';
                return true;
            }
            $seen_text = true;
        }
        return false;
    }

    /**
     * Quote removal off (finding F-08): the sign-off cut of cutAtSignoff(), made in each message of the thread and
     * only up to the start of the next quoted message.
     */
    private function cutAtSignoffKeepingQuotes(DOMXPath $xpath, DOMElement $root): bool
    {
        $phrases = $this->signoffPhrases();
        if ($phrases === []) {
            return false;
        }
        $boundaries = $this->markerNodes(
            $xpath,
            $root,
            Settings::getList($this->settings, Settings::QUOTE_MARKER_LIST),
            self::threadBoundaryQueries(),
        );
        if ($boundaries === null) {
            return false; // 04 P6/P7, as in cutSignaturesKeepingQuotes()
        }
        $next      = 0;
        $seen_text = false;
        $cut       = false;
        // After a cut, every text node still in the document comes after its boundary: cutUntil() removed all
        // text between the cut point and the boundary, so detached nodes are all that has to be skipped.
        foreach ($this->textNodes($root) as $text) {
            if (!$this->isInside($text, $root)) {
                continue;
            }
            $normalised = self::normalisePhrase($text->data);
            if ($normalised === '') {
                continue;
            }
            // Never cut at the very first line: the message would be empty (the fail-safe would keep it anyway).
            if ($seen_text && isset($phrases[$normalised]) && $this->isOwnLine($text)) {
                $boundary = $this->nextBoundary($text, $boundaries, $next, $root);
                $this->cutUntil($text, $boundary, $root);
                $cut = true;
                if ($boundary === null) {
                    break;
                }
                continue;
            }
            $seen_text = true;
        }
        if ($cut) {
            $this->applied[] = 'signoff';
        }
        return $cut;
    }

    private function applyRulesToTextNodes(DOMElement $root): bool
    {
        if ($this->rulesFor(Pattern::TARGET_BODY) === []) {
            return false;
        }
        $changed = false;
        foreach ($this->textNodes($root) as $text) {
            $new = $this->applyRules($text->data, Pattern::TARGET_BODY);
            if ($new !== $text->data) {
                $text->data = $new; // text only: no markup can be introduced (04 P1)
                $changed    = true;
            }
        }
        return $changed;
    }

    private function stripFormatting(DOMElement $root): bool
    {
        $changed = false;
        // Children before parents, so unwrapping never skips nodes.
        $elements = [];
        foreach ($root->getElementsByTagName('*') as $element) {
            $elements[] = $element;
        }
        foreach (array_reverse($elements) as $element) {
            /** @var DOMElement $element */
            $tag = strtolower($element->tagName);
            if (in_array($tag, self::DROP_TAGS, true)) {
                $this->remove($element);
                $changed = true;
                continue;
            }
            if ($tag === 'img' && !$element->hasAttribute('id') && !self::isSafeImageSource($element->getAttribute('src'))) {
                // Remote images (tracking pixels, hosted logos) are not part of what the sender wrote.
                $this->remove($element);
                $changed = true;
                continue;
            }
            $keep = self::KEEP_ATTRIBUTES[$tag] ?? [];
            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = strtolower($attribute->name);
                if (
                    !in_array($name, $keep, true)
                    || ($name === 'src' && !self::isSafeImageSource($attribute->value))
                    || ($name === 'href' && !self::isSafeLink($attribute->value))
                ) {
                    $element->removeAttribute($attribute->name);
                    $changed = true;
                }
            }
            if (!in_array($tag, self::KEEP_TAGS, true)) {
                $this->unwrap($element);
                $changed = true;
            }
        }
        // Comments carry nothing for the reader.
        foreach (iterator_to_array((new DOMXPath($root->ownerDocument))->query('.//comment()', $root)) as $comment) {
            $comment->parentNode?->removeChild($comment);
            $changed = true;
        }
        if ($changed) {
            $this->applied[] = 'formatting';
        }
        return $changed;
    }

    // ---------------------------------------------------------------------------------------------------------
    // Rules
    // ---------------------------------------------------------------------------------------------------------

    /** @return list<string> compiled patterns for a target */
    private function rulesFor(string $target): array
    {
        $patterns = [];
        foreach ($this->rules as $rule) {
            if ($rule['target'] === $target && Pattern::getProblem($rule['pattern']) === null) {
                $patterns[$rule['id']] = Pattern::compile($rule['pattern']);
            }
        }
        return array_values($patterns);
    }

    /** Remove-only: every match is replaced by an empty string. Throws on a PCRE runtime error (04 P2). */
    private function applyRules(string $subject, string $target): string
    {
        $patterns = $this->rulesFor($target);
        foreach ($patterns as $pattern) {
            $result = preg_replace($pattern, '', $subject);
            if ($result === null || preg_last_error() !== PREG_NO_ERROR) {
                throw new RuntimeException('pcre:' . preg_last_error());
            }
            if ($result !== $subject) {
                $this->applied[] = $target === Pattern::TARGET_TITLE ? 'title-rules' : 'rules';
            }
            $subject = $result;
        }
        return $subject;
    }

    // ---------------------------------------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------------------------------------

    /** @return array<string, true> normalised phrase => true */
    private function signoffPhrases(): array
    {
        $phrases = [];
        foreach (Settings::getList($this->settings, Settings::SIGNOFF_LIST) as $phrase) {
            $normalised = self::normalisePhrase($phrase);
            if ($normalised !== '') {
                $phrases[$normalised] = true;
            }
        }
        return $phrases;
    }

    /** Lower case, single spaces (incl. NBSP), no trailing punctuation: "Mvh," "MVH" "Mvh." all match "mvh". */
    public static function normalisePhrase(string $text): string
    {
        $text = preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $text) ?? '';
        $text = trim($text, " \t,.!:;-–—");
        return mb_strtolower($text, 'UTF-8');
    }

    /**
     * A text node is on its own line when nothing but whitespace or a line break separates it from the start and
     * the end of its line (the nearest block element or <br>).
     */
    private function isOwnLine(DOMText $text): bool
    {
        foreach (['previousSibling', 'nextSibling'] as $direction) {
            $node = $text;
            while (true) {
                $sibling = $node->{$direction};
                while ($sibling === null) {
                    $parent = $node->parentNode;
                    if (!$parent instanceof DOMElement || in_array(strtolower($parent->tagName), self::BLOCK_TAGS, true)) {
                        continue 3; // reached the edge of the line in this direction
                    }
                    $node    = $parent;
                    $sibling = $node->{$direction};
                }
                if ($sibling instanceof DOMElement) {
                    $tag = strtolower($sibling->tagName);
                    if ($tag === 'br' || in_array($tag, self::BLOCK_TAGS, true)) {
                        continue 2;
                    }
                    if (trim($sibling->textContent) !== '' || $sibling->getElementsByTagName('img')->length > 0) {
                        return false;
                    }
                } elseif ($sibling instanceof DOMText && self::normalisePhrase($sibling->data) !== '') {
                    return false;
                }
                $node = $sibling;
            }
        }
        return true;
    }

    /** Remove $node and everything after it in document order, up to (not including) $root. */
    private function cutFrom(DOMNode $node, DOMElement $root): void
    {
        $current = $node;
        while ($current !== null && !$current->isSameNode($root)) {
            $parent = $current->parentNode;
            while ($current->nextSibling !== null) {
                $this->remove($current->nextSibling);
            }
            if ($current->isSameNode($node)) {
                $this->remove($current);
            }
            $current = $parent;
        }
    }

    /** Remove a node, remembering the GLPI tags of images inside it (§7 M6). */
    private function remove(DOMNode $node): void
    {
        if ($node instanceof DOMElement) {
            $images = strtolower($node->tagName) === 'img' ? [$node] : iterator_to_array($node->getElementsByTagName('img'));
            foreach ($images as $image) {
                $id = $image->getAttribute('id');
                if ($id !== '') {
                    $this->removed_image_tags[] = $id;
                }
            }
        }
        $node->parentNode?->removeChild($node);
    }

    private function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }
        $parent->removeChild($element);
    }

    /** Leading/trailing empty blocks and line breaks left by cuts or by the mail client (trailing: at any depth). */
    private function trimEmptyEdges(DOMElement $root): void
    {
        while (($node = $root->firstChild) !== null && $this->isEmptyNode($node)) {
            $root->removeChild($node);
        }
        $container = $root;
        while ($container instanceof DOMElement) {
            while (($node = $container->lastChild) !== null && $this->isEmptyNode($node)) {
                $container->removeChild($node);
            }
            $last = $container->lastChild;
            $container = ($last instanceof DOMElement && strtolower($last->tagName) !== 'img') ? $last : null;
        }
    }

    private function isEmptyNode(DOMNode $node): bool
    {
        if ($node instanceof DOMText) {
            return self::normalisePhrase($node->data) === '';
        }
        if (!$node instanceof DOMElement) {
            return $node->nodeType === XML_COMMENT_NODE;
        }
        if (strtolower($node->tagName) === 'img' || $node->getElementsByTagName('img')->length > 0) {
            return false;
        }
        return in_array(strtolower($node->tagName), ['br', 'p', 'div', 'span', 'font', 'hr', 'o:p'], true)
            && self::normalisePhrase($node->textContent) === '';
    }

    /** @return list<DOMText> */
    private function textNodes(DOMElement $root): array
    {
        $nodes = (new DOMXPath($root->ownerDocument))->query('.//text()', $root);
        return $nodes === false ? [] : array_values(array_filter(
            iterator_to_array($nodes),
            static fn($n): bool => $n instanceof DOMText,
        ));
    }

    private function isInside(DOMNode $node, DOMElement $root): bool
    {
        for ($n = $node->parentNode; $n !== null; $n = $n->parentNode) {
            if ($n->isSameNode($root)) {
                return true;
            }
        }
        return false;
    }

    /** Document order comparison via node paths (DOMNode has no compareDocumentPosition in PHP 8.2). */
    private function isBefore(DOMNode $a, DOMNode $b): bool
    {
        $pa = $this->nodePath($a);
        $pb = $this->nodePath($b);
        $n  = min(count($pa), count($pb));
        for ($i = 0; $i < $n; $i++) {
            if ($pa[$i] !== $pb[$i]) {
                return $pa[$i] < $pb[$i];
            }
        }
        return count($pa) < count($pb); // an ancestor comes before its descendants
    }

    /**
     * Index of each ancestor-or-self among its siblings, from the top. Long sibling runs (a mail of thousands of
     * top-level lines) are counted by libxml through XPath instead of a PHP loop (04 P7); both count every node.
     *
     * @return list<int>
     */
    private function nodePath(DOMNode $n): array
    {
        $indexes = [];
        for (; $n->parentNode !== null; $n = $n->parentNode) {
            $i = 0;
            for ($s = $n->previousSibling; $s !== null && $i < 64; $s = $s->previousSibling) {
                $i++;
            }
            if ($s !== null && $n->ownerDocument !== null) {
                $count = (new DOMXPath($n->ownerDocument))->evaluate('count(preceding-sibling::node())', $n);
                $i     = is_numeric($count) ? (int) $count : $i;
            }
            $indexes[] = $i;
        }
        return array_reverse($indexes);
    }

    /** Embedded image sources only: cid: parts of the mail and data:image payloads; nothing fetched remotely. */
    private static function isSafeImageSource(string $src): bool
    {
        $src = strtolower(trim($src));
        return str_starts_with($src, 'cid:') || str_starts_with($src, 'data:image/');
    }

    /** Links keep web, mail and phone targets only (no javascript:, data:, file: ...). */
    private static function isSafeLink(string $href): bool
    {
        return preg_match('~^\s*(https?://|mailto:|tel:|#)~i', $href) === 1;
    }

    /** Length of the visible text, used by the fail-safe (04 P3). */
    public static function visibleTextLength(string $content, bool $is_html): int
    {
        $text = $is_html
            ? html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : $content;
        // \p{Z} includes non-breaking spaces left by mail clients.
        $text = preg_replace('/[\s\p{Z}]+/u', '', $text) ?? '';
        return mb_strlen($text);
    }

    /** An image-only message (e.g. a pasted screenshot) is not empty. */
    public static function hasImage(string $content): bool
    {
        return stripos($content, '<img') !== false;
    }
}
