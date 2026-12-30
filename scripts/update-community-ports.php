#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Fetch and parse Wikipedia's "List of TCP and UDP port numbers" via the MediaWiki API
 * and generate resources/data/community-ports.json (+ optional NOTICE update & diff report).
 *
 * Usage:
 *   php scripts/update-community-ports.php
 *   php scripts/update-community-ports.php --input=fixture.wikitext --output=out.json --previous=prev.json --revid=123 --timestamp=2026-01-01T00:00:00Z
 *   php scripts/update-community-ports.php --diff-file=/tmp/diff.md --notice=resources/data/NOTICE-community-ports.md
 */

const SOURCE_URL = 'https://en.wikipedia.org/wiki/List_of_TCP_and_UDP_port_numbers';
const API_URL = 'https://en.wikipedia.org/w/api.php?action=query&titles=List_of_TCP_and_UDP_port_numbers&prop=revisions&rvprop=ids|timestamp|content&rvslots=main&format=json&formatversion=2';
const LICENSE_NAME = 'CC BY-SA 4.0';
const LICENSE_URL = 'https://creativecommons.org/licenses/by-sa/4.0/';
const USER_AGENT = 'librenms-akvorado-port-list-builder/1.0 (https://github.com/paulierco/librenms-akvorado; PHP)';
const REQUIRED_PORTS = ['443', '3306', '8006', '51820'];
const MAX_NAME_LEN = 40;
const MIN_RETENTION_RATIO = 0.80;

function parseArgs(array $argv): array
{
    $opts = [
        'input' => null,
        'output' => dirname(__DIR__).'/resources/data/community-ports.json',
        'previous' => null,
        'notice' => dirname(__DIR__).'/resources/data/NOTICE-community-ports.md',
        'diff-file' => null,
        'revid' => null,
        'timestamp' => null,
        'no-notice' => false,
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--no-notice') {
            $opts['no-notice'] = true;
            continue;
        }
        if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
            [$k, $v] = explode('=', substr($arg, 2), 2);
            if (array_key_exists($k, $opts)) {
                $opts[$k] = $v;
            }
        }
    }
    if ($opts['previous'] === null && is_file((string) $opts['output'])) {
        $opts['previous'] = $opts['output'];
    }

    return $opts;
}

/** @return array{wikitext:string,revid:int,timestamp:string} */
function fetchFromWikipedia(): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 30,
            'header' => "User-Agent: ".USER_AGENT."\r\nAccept: application/json\r\n",
        ],
    ]);
    $raw = @file_get_contents(API_URL, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException('Failed to fetch port list from Wikipedia MediaWiki API.');
    }
    $decoded = json_decode($raw, true);
    $rev = $decoded['query']['pages'][0]['revisions'][0] ?? null;
    $wt = $rev['slots']['main']['content'] ?? null;
    $revId = $rev['revid'] ?? null;
    $ts = $rev['timestamp'] ?? null;
    if (! is_string($wt) || $wt === '' || ! is_int($revId) || ! is_string($ts)) {
        throw new RuntimeException('Unexpected MediaWiki API response structure.');
    }

    return ['wikitext' => $wt, 'revid' => $revId, 'timestamp' => $ts];
}

function stripNestedTemplates(string $text): string
{
    // Unwrap simple display templates first: {{abbr|X|Y}}, {{mono|X}}, {{code|X}}, {{nowrap|X}}, {{lang|en|X}}, {{dfn|X}}, {{vanchor|X}}
    for ($pass = 0; $pass < 5; $pass++) {
        $prev = $text;
        $text = preg_replace('/\{\{(?:abbr|mono|code|nowrap|dfn|vanchor|samp|kbd|var)\|([^|{}]+)(?:\|[^{}]*)?\}\}/i', '$1', $text) ?? $text;
        $text = preg_replace('/\{\{lang\|[^|{}]+\|([^|{}]+)(?:\|[^{}]*)?\}\}/i', '$1', $text) ?? $text;
        $text = preg_replace('/\{\{(?:ndash|endash|--)\}\}/i', '–', $text) ?? $text;
        $text = preg_replace('/\{\{(?:mdash|emdash)\}\}/i', '—', $text) ?? $text;
        if ($text === $prev) {
            break;
        }
    }

    // Remove remaining balanced {{ ... }} templates (citations, cn, NoteTag, etc.).
    $out = '';
    $len = strlen($text);
    $depth = 0;
    for ($i = 0; $i < $len; $i++) {
        if ($i + 1 < $len && $text[$i] === '{' && $text[$i + 1] === '{') {
            $depth++;
            $i++;
            continue;
        }
        if ($depth > 0 && $i + 1 < $len && $text[$i] === '}' && $text[$i + 1] === '}') {
            $depth--;
            $i++;
            continue;
        }
        if ($depth === 0) {
            $out .= $text[$i];
        }
    }

    return $out;
}

/**
 * Extract a parenthetical short form / acronym from a long service description, e.g.:
 *   "Hypertext Transfer Protocol (HTTP) uses TCP..." -> "HTTP"
 *   "Digital Imaging and Communications in Medicine (DICOM; also port 11112)" -> "DICOM"
 *   "Open Network Computing Remote Procedure Call (ONC RPC, sometimes Sun RPC)" -> "ONC RPC"
 *
 * Inspects only the FIRST parenthetical before any top-level comma/semicolon/period so
 * unrelated acronyms inside trailing explanations (e.g. "...(HA) sync", "...(IVM)", "...(MMO)")
 * are never promoted as the service name.
 */
function extractParentheticalShortForm(string $text): ?string
{
    // Locate the first "(" outside quotes, stopping if a top-level sentence/comma break comes first.
    $openPos = strpos($text, '(');
    if ($openPos === false || $openPos < 3) {
        return null;
    }
    $before = trim(substr($text, 0, $openPos));
    // If there is already a comma, semicolon, or sentence break before "(", the service name precedes that break.
    if (preg_match('/(?:,\s|;\s|\.\s)/u', $before) === 1) {
        return null;
    }
    $closePos = strpos($text, ')', $openPos + 1);
    if ($closePos === false) {
        return null;
    }
    $rawInner = substr($text, $openPos + 1, $closePos - $openPos - 1);
    if (str_contains($rawInner, '(')) {
        return null;
    }

    $rejectRe = '/\A(?:'
        .'rfc\s*\d+|iso\b|ieee\b|ansi\b|itu\b|ietf\b|phase\s+[ivx\d]+|extension\b|'
        .'and\b|or\b|also\b|now\b|formerly\b|previously\b|sometimes\b|often\b|usually\b|originally\b|officially\b|'
        .'see\b|e\.g\.|i\.e\.|for\b|used\b|only\b|via\b|over\b|from\b|with\b|without\b|in\b|on\b|of\b|the\b|a\b|an\b|'
        .'deprecated\b|obsolete\b|unofficial\b|official\b|legacy\b|default\b|reserved\b|unassigned\b|'
        .'data\b|control\b|client\b|server\b|port\b|ports\b|tcp\b|udp\b|ssl\b|tls\b|ipv4\b|ipv6\b|'
        .'version\b|ver\.|v\d+|file\s+system\b|protocol\b|service\b|software\b|network\b|'
        .'operating\s+system\b|windows\b|linux\b|macos\b|unix\b|both\b|none\b|etc\.?|dotcom\b'
        .')/iu';

    // Take the clause before any comma / semicolon / dash inside the parentheses.
    $cand = preg_split('/(?:,\s|;\s|\s*[—–]\s*|\s+-\s+)/u', trim($rawInner), 2)[0] ?? '';
    $cand = trim($cand, " \t,;:-.\"'");
    $candLen = mb_strlen($cand, 'UTF-8');
    if ($candLen < 2 || $candLen > 24 || $candLen > MAX_NAME_LEN) {
        return null;
    }
    // Must actually be SHORTER than the preceding full name (rules out expansions like "Microsoft-DS (Directory Services)").
    if (mb_strlen($before, 'UTF-8') <= $candLen) {
        return null;
    }
    if (preg_match($rejectRe, $cand) === 1) {
        return null;
    }
    if (! preg_match('/\p{L}/u', $cand)) {
        return null;
    }
    $hasUpper = preg_match('/\p{Lu}/u', $cand) === 1;
    $isSingleToken = ! str_contains($cand, ' ') && preg_match('/\A[a-z0-9][a-z0-9._+-]{1,18}\z/', $cand) === 1;
    if (! $hasUpper && ! $isSingleToken) {
        return null;
    }

    // Anchor check: short form must correspond to the opening name (word 0 or capitalized word 1 after a vendor name),
    // preventing mid-phrase qualifiers like "Palo Alto Networks' Panorama High Availability (HA)" or
    // "DarkComet remote administration tool (RAT)" from dropping the product name.
    $words = preg_split('/[\s\/]+/u', $before, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($words) >= 2) {
        $candFirst = mb_strtolower(mb_substr($cand, 0, 1, 'UTF-8'), 'UTF-8');
        $w0First = mb_strtolower(mb_substr($words[0], 0, 1, 'UTF-8'), 'UTF-8');
        $w1 = $words[1];
        $w1Capitalized = preg_match('/\A\p{Lu}/u', $w1) === 1;
        $w1First = mb_strtolower(mb_substr($w1, 0, 1, 'UTF-8'), 'UTF-8');
        $anchored = ($candFirst === $w0First) || ($w1Capitalized && $candFirst === $w1First);
        if (! $anchored) {
            return null;
        }
    }

    return $cand;
}

/** Split text on the first top-level (outside parentheses) clause separator. */
function firstTopLevelClause(string $text): string
{
    $len = strlen($text);
    $depth = 0;
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if ($ch === '(') {
            $depth++;
            continue;
        }
        if ($ch === ')' && $depth > 0) {
            $depth--;
            continue;
        }
        if ($depth > 0) {
            continue;
        }
        $next = ($i + 1 < $len) ? $text[$i + 1] : '';
        if (($ch === ';' || $ch === ',' || $ch === '.') && $next === ' ') {
            // Avoid splitting abbreviations like "v1. 0" or "U.S."
            if ($ch === '.' && $i > 0 && preg_match('/\A[A-Z]\z/', $text[$i - 1]) === 1) {
                continue;
            }

            return trim(substr($text, 0, $i), " \t,;:-–—.");
        }
        if ($ch === ' ' && $i + 2 < $len && $text[$i + 1] === '-' && $text[$i + 2] === ' ') {
            return trim(substr($text, 0, $i), " \t,;:-–—.");
        }
    }

    return $text;
}

/**
 * Truncate text to at most $maxLen characters at a word boundary, appending "…" (U+2026)
 * so the returned string (including "…") never exceeds $maxLen characters.
 */
function truncateWithEllipsis(string $text, int $maxLen = MAX_NAME_LEN): string
{
    if (mb_strlen($text, 'UTF-8') <= $maxLen) {
        return $text;
    }

    $budget = max(1, $maxLen - 1); // reserve 1 character for "…"
    $cut = mb_substr($text, 0, $budget, 'UTF-8');
    $nextChar = mb_substr($text, $budget, 1, 'UTF-8');

    // If we sliced mid-word, step back to the previous word boundary.
    if ($nextChar !== '' && preg_match('/\s/u', $nextChar) !== 1) {
        $lastSpace = mb_strrpos($cut, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace >= 3) {
            $cut = mb_substr($cut, 0, $lastSpace, 'UTF-8');
        }
    }

    $cut = rtrim($cut, " \t,;:-–—/(");

    // Avoid leaving an unclosed "(" when truncated mid-parenthetical.
    if (substr_count($cut, '(') > substr_count($cut, ')')) {
        $openPos = mb_strrpos($cut, '(', 0, 'UTF-8');
        if ($openPos !== false && $openPos >= 3) {
            $cut = rtrim(mb_substr($cut, 0, $openPos, 'UTF-8'), " \t,;:-–—/");
        }
    }

    if ($cut === '') {
        $cut = rtrim(mb_substr($text, 0, $budget, 'UTF-8'));
    }

    return $cut.'…';
}

function cleanDescription(string $raw): string
{
    $s = $raw;
    // Remove HTML comments
    $s = preg_replace('/<!--.*?-->/s', ' ', $s) ?? $s;
    // Remove <ref ...>...</ref> and self-closing <ref .../>
    $s = preg_replace('/<ref\b[^>]*\/>/i', ' ', $s) ?? $s;
    $s = preg_replace('/<ref\b[^>]*>.*?<\/ref>/is', ' ', $s) ?? $s;
    // Strip templates
    $s = stripNestedTemplates($s);
    // Replace wiki links [[target|label]] -> label, [[target]] -> target
    for ($pass = 0; $pass < 3; $pass++) {
        $s = preg_replace('/\[\[[^\[\]|]+\|([^\[\]]+)\]\]/', '$1', $s) ?? $s;
        $s = preg_replace('/\[\[([^\[\]|]+)\]\]/', '$1', $s) ?? $s;
    }
    // Replace external links [https://... label] -> label, [https://...] -> ''
    $s = preg_replace('/\[https?:\/\/\S+\s+([^\]]+)\]/i', '$1', $s) ?? $s;
    $s = preg_replace('/\[https?:\/\/\S+\]/i', ' ', $s) ?? $s;
    // Strip HTML tags
    $s = preg_replace('/<[^>]+>/', ' ', $s) ?? $s;
    // Strip wiki bold/italic markers
    $s = str_replace(["'''", "''"], '', $s);
    // Decode HTML entities
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Remove control characters
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? $s;
    // Collapse whitespace
    $s = trim((string) preg_replace('/\s+/u', ' ', $s));

    if ($s === '') {
        return '';
    }
    // Remove trailing citation artifacts or dangling punctuation
    $s = trim($s, " \t\n\r\0\x0B,;:");

    // 1. Always remove explanations after an em dash (with or without spaces) or spaced en dash.
    if (preg_match('/\A(.+?)(?:\s*—\s*|\s+–\s+)/u', $s, $dm)) {
        $beforeDash = trim($dm[1], " \t,;:-–—.");
        if (mb_strlen($beforeDash, 'UTF-8') >= 2) {
            $s = $beforeDash;
        }
    }

    // 2. When the full name is still too long (> 40 chars), prefer a short form in parentheses
    // (e.g. "HTTP" from "Hypertext Transfer Protocol (HTTP) uses...").
    if (mb_strlen($s, 'UTF-8') > MAX_NAME_LEN) {
        $shortForm = extractParentheticalShortForm($s);
        if ($shortForm !== null) {
            return $shortForm;
        }
    }

    // 3. If still > 40 chars, prefer the leading top-level clause (before ", ", "; ", ". ", " - ")
    // when it yields a crisp, complete service name within 40 characters (e.g. "SUPDUP", "America's Army").
    if (mb_strlen($s, 'UTF-8') > MAX_NAME_LEN) {
        $clause = firstTopLevelClause($s);
        if ($clause !== '' && mb_strlen($clause, 'UTF-8') >= 3 && mb_strlen($clause, 'UTF-8') <= MAX_NAME_LEN) {
            return $clause;
        }
        if ($clause !== '' && mb_strlen($clause, 'UTF-8') >= 3 && mb_strlen($clause, 'UTF-8') < mb_strlen($s, 'UTF-8')) {
            $s = $clause;
        }
    }

    // 4. If still > 40 chars and contains parenthetical explanations (e.g. "IBM MQ (formerly known as ...)"),
    // drop the parentheticals to see if the remaining base name fits cleanly without truncation.
    if (mb_strlen($s, 'UTF-8') > MAX_NAME_LEN && str_contains($s, '(')) {
        $withoutParens = trim((string) preg_replace('/\s*\([^()]*\)/u', '', $s));
        $withoutParens = trim((string) preg_replace('/\s+/u', ' ', $withoutParens), " \t,;:-–—.");
        if ($withoutParens !== '' && mb_strlen($withoutParens, 'UTF-8') >= 3 && mb_strlen($withoutParens, 'UTF-8') <= MAX_NAME_LEN) {
            return $withoutParens;
        }
        if ($withoutParens !== '' && mb_strlen($withoutParens, 'UTF-8') >= 3) {
            $s = $withoutParens;
        }
    }

    // 5. If still > 40 chars, cut at a word boundary and append "…" within 40 characters.
    if (mb_strlen($s, 'UTF-8') > MAX_NAME_LEN) {
        $s = truncateWithEllipsis($s, MAX_NAME_LEN);
    }

    return trim($s);
}

/**
 * Split a single wikitable line starting with "|" into raw cell tokens by "||",
 * without splitting inside [[...]] or {{...}}.
 *
 * @return list<string>
 */
function splitWikiCells(string $line): array
{
    $cells = [];
    $buf = '';
    $len = strlen($line);
    $braces = 0;
    $brackets = 0;
    for ($i = 0; $i < $len; $i++) {
        $two = ($i + 1 < $len) ? ($line[$i].$line[$i + 1]) : '';
        if ($two === '{{') {
            $braces++;
            $buf .= $two;
            $i++;
            continue;
        }
        if ($two === '}}' && $braces > 0) {
            $braces--;
            $buf .= $two;
            $i++;
            continue;
        }
        if ($two === '[[') {
            $brackets++;
            $buf .= $two;
            $i++;
            continue;
        }
        if ($two === ']]' && $brackets > 0) {
            $brackets--;
            $buf .= $two;
            $i++;
            continue;
        }
        if ($two === '||' && $braces === 0 && $brackets === 0) {
            $cells[] = $buf;
            $buf = '';
            $i++;
            continue;
        }
        $buf .= $line[$i];
    }
    $cells[] = $buf;

    return $cells;
}

/**
 * Parse optional wikitable cell attributes (`rowspan`, `colspan`) and content.
 * Handles both `rowspan=2 | 8006` and MediaWiki template cells like `colspan=2 {{yes}}`.
 *
 * @return array{rowspan:int,colspan:int,content:string}
 */
function parseCellSpec(string $rawCell): array
{
    $cell = trim($rawCell);
    $rowspan = 1;
    $colspan = 1;

    // Case 1: attributes separated from content by a top-level single "|"
    $pipePos = null;
    $len = strlen($cell);
    $braces = 0;
    $brackets = 0;
    for ($i = 0; $i < $len; $i++) {
        $two = ($i + 1 < $len) ? ($cell[$i].$cell[$i + 1]) : '';
        if ($two === '{{') { $braces++; $i++; continue; }
        if ($two === '}}' && $braces > 0) { $braces--; $i++; continue; }
        if ($two === '[[') { $brackets++; $i++; continue; }
        if ($two === ']]' && $brackets > 0) { $brackets--; $i++; continue; }
        if ($cell[$i] === '|' && $braces === 0 && $brackets === 0) {
            $pipePos = $i;
            break;
        }
    }

    if ($pipePos !== null) {
        $attrs = substr($cell, 0, $pipePos);
        $content = trim(substr($cell, $pipePos + 1));
    } elseif (preg_match('/\A((?:(?:rowspan|colspan|style|class|scope|align)\s*=\s*(?:"[^"]*"|\'[^\']*\'|\S+)\s*)+)(\{\{.*)\z/is', $cell, $m)) {
        // Case 2: attributes directly precede a {{yes}} / {{unofficial}} template without "|"
        $attrs = $m[1];
        $content = trim($m[2]);
    } else {
        $attrs = '';
        $content = $cell;
    }

    if ($attrs !== '') {
        if (preg_match('/\browspan\s*=\s*["\']?(\d+)/i', $attrs, $rm)) {
            $rowspan = max(1, (int) $rm[1]);
        }
        if (preg_match('/\bcolspan\s*=\s*["\']?(\d+)/i', $attrs, $cm)) {
            $colspan = max(1, (int) $cm[1]);
        }
    }

    return ['rowspan' => $rowspan, 'colspan' => $colspan, 'content' => $content];
}

/** Classify a TCP/UDP status cell into 'active' | 'reserved' | 'inactive'. */
function classifyProtoCell(string $cell): string
{
    $c = strtolower(trim($cell));
    if ($c === '') {
        return 'inactive';
    }
    if (preg_match('/\{\{\s*(?:n\/a|reserved)\b|\breserved\b|\bunassigned\b/i', $c)) {
        return 'reserved';
    }
    if (preg_match('/\{\{\s*no\b/i', $c) && ! preg_match('/\{\{\s*(?:yes|unofficial)\b/i', $c)) {
        return 'inactive';
    }
    if (preg_match('/\{\{\s*(?:yes|unofficial)\b/i', $c)) {
        return 'active';
    }
    // Plain text fallback (e.g. "Yes" or "Unofficial" without templates)
    $plain = strtolower(trim(strip_tags(stripNestedTemplates($cell))));
    if (in_array($plain, ['yes', 'unofficial'], true)) {
        return 'active';
    }
    if (in_array($plain, ['reserved', 'unassigned'], true)) {
        return 'reserved';
    }

    return 'inactive';
}

/**
 * Parse Wikipedia wikitext for "List of TCP and UDP port numbers".
 *
 * @return array{
 *     tcp:array<string,list<string>>,
 *     udp:array<string,list<string>>,
 *     stats:array{rows_seen:int,entries_added:int,skipped_ranges:int,skipped_reserved:int,skipped_unparseable:int}
 * }
 */
function parseWikitext(string $wikitext): array
{
    $tcp = [];
    $udp = [];
    $stats = [
        'rows_seen' => 0,
        'entries_added' => 0,
        'skipped_ranges' => 0,
        'skipped_reserved' => 0,
        'skipped_unparseable' => 0,
    ];

    $addEntry = static function (array &$map, string $port, string $name) use (&$stats): void {
        if (! isset($map[$port])) {
            $map[$port] = [];
        }
        $needle = strtolower($name);
        foreach ($map[$port] as $existing) {
            if (strtolower($existing) === $needle) {
                return;
            }
        }
        $map[$port][] = $name;
        $stats['entries_added']++;
    };

    // Extract wikitable blocks `{| ... |}`
    $lines = preg_split('/\r\n|\r|\n/', $wikitext) ?: [];
    $tables = [];
    $inTable = false;
    $curTable = [];
    $nest = 0;

    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if (str_starts_with($trimmed, '{|')) {
            if (! $inTable) {
                $inTable = true;
                $curTable = [$line];
                $nest = 1;
            } else {
                $nest++;
                $curTable[] = $line;
            }
            continue;
        }
        if ($inTable) {
            $curTable[] = $line;
            if (str_starts_with($trimmed, '|}')) {
                $nest--;
                if ($nest <= 0) {
                    $tables[] = $curTable;
                    $inTable = false;
                    $curTable = [];
                    $nest = 0;
                }
            }
        }
    }

    foreach ($tables as $tLines) {
        $tableBlock = implode("\n", $tLines);
        // Strip HTML comments and multiline <ref>...</ref> blocks BEFORE splitting table rows/cells
        // so citation template lines starting with "|" inside a <ref> never look like table cells.
        $tableBlock = preg_replace('/<!--.*?-->/s', '', $tableBlock) ?? $tableBlock;
        $tableBlock = preg_replace('/<ref\b[^>]*\/>/i', '', $tableBlock) ?? $tableBlock;
        $tableBlock = preg_replace('/<ref\b[^>]*>.*?<\/ref>/is', '', $tableBlock) ?? $tableBlock;
        $tLines = preg_split('/\r\n|\r|\n/', $tableBlock) ?: [];

        $headerText = implode("\n", array_slice($tLines, 0, 14));
        // Only process port-number tables containing Port, TCP, UDP, and Description headers
        if (! preg_match('/!\s*[^\n]*\bPort\b/i', $headerText)
            || ! preg_match('/!\s*[^\n]*\bTCP\b/i', $headerText)
            || ! preg_match('/!\s*[^\n]*\bUDP\b/i', $headerText)
            || ! preg_match('/!\s*[^\n]*\bDescription\b/i', $headerText)) {
            continue;
        }

        // Split table into rows separated by `|-`
        $rawRows = [];
        $curRow = [];
        foreach ($tLines as $tl) {
            $tr = ltrim($tl);
            if (str_starts_with($tr, '{|') || str_starts_with($tr, '|+') || str_starts_with($tr, '|}')) {
                continue;
            }
            if (str_starts_with($tr, '|-')) {
                if ($curRow !== []) {
                    $rawRows[] = $curRow;
                    $curRow = [];
                }
                continue;
            }
            $curRow[] = $tl;
        }
        if ($curRow !== []) {
            $rawRows[] = $curRow;
        }

        // Active rowspan trackers per column: colIdx => ['remaining' => int, 'content' => string]
        $spans = [];

        foreach ($rawRows as $rowLines) {
            // Skip pure header rows (`! ...`)
            $isHeaderOnly = true;
            foreach ($rowLines as $rl) {
                $rlTrim = ltrim((string) preg_replace('/<!--.*?-->/s', '', $rl));
                if ($rlTrim !== '' && ! str_starts_with($rlTrim, '!')) {
                    $isHeaderOnly = false;
                    break;
                }
            }
            if ($isHeaderOnly) {
                continue;
            }

            // Collect raw cells for this row
            $rowCells = [];
            foreach ($rowLines as $rl) {
                // Remove HTML comments cleanly (Wikipedia puts <!-- 8000 --> before "|" on continuation rows)
                $cleanedLine = preg_replace('/<!--.*?-->/s', '', $rl) ?? $rl;
                $trimmed = ltrim($cleanedLine);
                if ($trimmed === '' || str_starts_with($trimmed, '!')) {
                    continue;
                }
                if (str_starts_with($trimmed, '|')) {
                    $parts = splitWikiCells(substr($trimmed, 1));
                    foreach ($parts as $p) {
                        $rowCells[] = $p;
                    }
                } elseif ($rowCells !== []) {
                    // Multiline continuation of the previous cell
                    $rowCells[count($rowCells) - 1] .= ' '.$trimmed;
                }
            }

            if ($rowCells === []) {
                continue;
            }

            // Materialize columns 0..5 respecting active rowspans and colspans
            $cols = [];
            $colIdx = 0;
            $fillSpans = static function () use (&$cols, &$colIdx, &$spans): void {
                while (isset($spans[$colIdx])) {
                    $cols[$colIdx] = $spans[$colIdx]['content'];
                    $spans[$colIdx]['remaining']--;
                    if ($spans[$colIdx]['remaining'] <= 0) {
                        unset($spans[$colIdx]);
                    }
                    $colIdx++;
                }
            };

            foreach ($rowCells as $rc) {
                $fillSpans();
                $spec = parseCellSpec($rc);
                for ($c = 0; $c < $spec['colspan']; $c++) {
                    $cols[$colIdx] = $spec['content'];
                    if ($spec['rowspan'] > 1) {
                        $spans[$colIdx] = ['remaining' => $spec['rowspan'] - 1, 'content' => $spec['content']];
                    }
                    $colIdx++;
                }
            }
            $fillSpans();

            $stats['rows_seen']++;

            // Expected layout: 0=Port, 1=TCP, 2=UDP, ..., last=Description (usually col 5)
            if (count($cols) < 4) {
                $stats['skipped_unparseable']++;
                continue;
            }

            $portRaw = (string) ($cols[0] ?? '');
            $tcpRaw = (string) ($cols[1] ?? '');
            $udpRaw = (string) ($cols[2] ?? '');
            $descRaw = (string) ($cols[count($cols) - 1] ?? '');

            // Clean port cell (strip refs, templates, HTML tags)
            $portClean = preg_replace('/<ref\b[^>]*\/>/i', '', $portRaw) ?? $portRaw;
            $portClean = preg_replace('/<ref\b[^>]*>.*?<\/ref>/is', '', $portClean) ?? $portClean;
            $portClean = stripNestedTemplates($portClean);
            $portClean = html_entity_decode(strip_tags($portClean), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $portClean = trim((string) preg_replace('/\s+/u', ' ', $portClean));

            // Detect port ranges (e.g. "1024–1029", "6881-6889", "6881 to 6889", "1024, 1025")
            if (preg_match('/\d+\s*(?:[-–—−]|\bto\b)\s*\d+/iu', $portClean)) {
                $stats['skipped_ranges']++;
                continue;
            }

            if (! preg_match('/\A(\d{1,5})\z/', $portClean, $pm)) {
                $stats['skipped_unparseable']++;
                continue;
            }
            $portNum = (int) $pm[1];
            if ($portNum < 1 || $portNum > 65535) {
                $stats['skipped_unparseable']++;
                continue;
            }
            $portKey = (string) $portNum;

            $tcpState = classifyProtoCell($tcpRaw);
            $udpState = classifyProtoCell($udpRaw);
            $descClean = cleanDescription($descRaw);
            $descLower = strtolower($descClean);

            // Skip reserved / unassigned rows
            if ($descLower === 'reserved'
                || str_starts_with($descLower, 'reserved ')
                || str_starts_with($descLower, 'reserved,')
                || $descLower === 'unassigned'
                || str_starts_with($descLower, 'unassigned ')
                || (($tcpState === 'reserved' || $udpState === 'reserved') && $tcpState !== 'active' && $udpState !== 'active')) {
                $stats['skipped_reserved']++;
                continue;
            }

            if ($descClean === '' || ($tcpState !== 'active' && $udpState !== 'active')) {
                $stats['skipped_unparseable']++;
                continue;
            }

            if ($tcpState === 'active') {
                $addEntry($tcp, $portKey, $descClean);
            }
            if ($udpState === 'active') {
                $addEntry($udp, $portKey, $descClean);
            }
        }
    }

    uksort($tcp, static fn (string $a, string $b): int => (int) $a <=> (int) $b);
    uksort($udp, static fn (string $a, string $b): int => (int) $a <=> (int) $b);

    return ['tcp' => $tcp, 'udp' => $udp, 'stats' => $stats];
}

/** @return array{added:list<string>,changed:list<string>,removed:list<string>} */
function computeDiff(array $oldData, array $newTcp, array $newUdp): array
{
    $added = [];
    $changed = [];
    $removed = [];
    foreach (['tcp' => $newTcp, 'udp' => $newUdp] as $proto => $newMap) {
        $oldMap = is_array($oldData[$proto] ?? null) ? $oldData[$proto] : [];
        $allPorts = array_unique(array_merge(array_keys($oldMap), array_keys($newMap)));
        usort($allPorts, static fn (string $a, string $b): int => (int) $a <=> (int) $b);
        $protoUp = strtoupper($proto);
        foreach ($allPorts as $p) {
            $oldVal = $oldMap[$p] ?? null;
            $newVal = $newMap[$p] ?? null;
            if ($oldVal === null && $newVal !== null) {
                $added[] = $protoUp.'/'.$p.': '.implode(' / ', (array) $newVal);
            } elseif ($oldVal !== null && $newVal === null) {
                $removed[] = $protoUp.'/'.$p.': '.implode(' / ', (array) $oldVal);
            } elseif ($oldVal !== $newVal) {
                $changed[] = $protoUp.'/'.$p.': '.implode(' / ', (array) $oldVal).' -> '.implode(' / ', (array) $newVal);
            }
        }
    }

    return ['added' => $added, 'changed' => $changed, 'removed' => $removed];
}

function writeNoticeFile(string $path, int $revId, string $revDate, int $entryCount): void
{
    $dir = dirname($path);
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $content = <<<MD
# Community Port Names Data Notice

`community-ports.json` is derived from Wikipedia's **List of TCP and UDP port numbers** and is licensed under **Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0)** — it is **not** MIT-licensed like the surrounding PHP/Blade plugin source code.

- **Source:** https://en.wikipedia.org/wiki/List_of_TCP_and_UDP_port_numbers
- **Page revision:** {$revId}
- **Revision date:** {$revDate}
- **Generated entries:** {$entryCount} protocol/port mappings
- **License:** [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/)
- **Attribution:** Wikipedia contributors, *List of TCP and UDP port numbers*, Wikipedia, The Free Encyclopedia.
- **Generator script:** `scripts/update-community-ports.php`
MD;
    file_put_contents($path, $content."\n");
}

function main(array $argv): int
{
    $opts = parseArgs($argv);

    if ($opts['input'] !== null) {
        $inFile = (string) $opts['input'];
        if (! is_file($inFile)) {
            fwrite(STDERR, "ERROR: Input file not found: {$inFile}\n");
            return 1;
        }
        $wikitext = (string) file_get_contents($inFile);
        $revId = $opts['revid'] !== null ? (int) $opts['revid'] : 0;
        $revDate = $opts['timestamp'] !== null ? (string) $opts['timestamp'] : gmdate('Y-m-d\TH:i:s\Z');
    } else {
        $fetched = fetchFromWikipedia();
        $wikitext = $fetched['wikitext'];
        $revId = $fetched['revid'];
        $revDate = $fetched['timestamp'];
    }

    $parsed = parseWikitext($wikitext);
    $tcp = $parsed['tcp'];
    $udp = $parsed['udp'];
    $stats = $parsed['stats'];
    $entryCount = count($tcp) + count($udp);

    // Guardrail 1: required well-known/reference ports must exist across TCP or UDP
    $missing = [];
    foreach (REQUIRED_PORTS as $reqPort) {
        if (! isset($tcp[$reqPort]) && ! isset($udp[$reqPort])) {
            $missing[] = $reqPort;
        }
    }
    if ($missing !== []) {
        fwrite(STDERR, 'ERROR: Required port(s) missing from parsed data: '.implode(', ', $missing).". Aborting without writing output.\n");
        return 1;
    }

    // Guardrail 2: reject sharp drops (< 80% of previous entry count) without overwriting the file
    $prevData = null;
    $prevPath = $opts['previous'];
    if (is_string($prevPath) && $prevPath !== '' && is_file($prevPath)) {
        $decodedPrev = json_decode((string) file_get_contents($prevPath), true);
        if (is_array($decodedPrev)) {
            $prevData = $decodedPrev;
            $prevCount = count((array) ($decodedPrev['tcp'] ?? [])) + count((array) ($decodedPrev['udp'] ?? []));
            $minAllowed = (int) ceil($prevCount * MIN_RETENTION_RATIO);
            if ($prevCount > 0 && $entryCount < $minAllowed) {
                fwrite(STDERR, sprintf(
                    "ERROR: Parsed %d entries, below 80%% of previous %d entries (minimum %d). Aborting without writing output.\n",
                    $entryCount,
                    $prevCount,
                    $minAllowed
                ));
                return 1;
            }
        }
    }

    $payload = [
        'source' => SOURCE_URL,
        'revision' => $revId,
        'revision_date' => $revDate,
        'license' => LICENSE_NAME,
        'license_url' => LICENSE_URL,
        'attribution' => "Derived from Wikipedia contributors, 'List of TCP and UDP port numbers', licensed under ".LICENSE_NAME.'.',
        'entry_count' => $entryCount,
        'tcp' => $tcp,
        'udp' => $udp,
    ];

    $outPath = (string) $opts['output'];
    $outDir = dirname($outPath);
    if (! is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    file_put_contents($outPath, $json."\n");

    if (! $opts['no-notice'] && is_string($opts['notice']) && $opts['notice'] !== '') {
        writeNoticeFile($opts['notice'], $revId, $revDate, $entryCount);
    }

    echo sprintf(
        "Generated %s (revision %d, %s)\n",
        $outPath,
        $revId,
        $revDate
    );
    echo sprintf(
        "Entries: %d total (%d TCP, %d UDP) from %d table rows\n",
        $entryCount,
        count($tcp),
        count($udp),
        $stats['rows_seen']
    );
    echo sprintf(
        "Skipped: %d port ranges, %d reserved/unassigned, %d unparseable\n",
        $stats['skipped_ranges'],
        $stats['skipped_reserved'],
        $stats['skipped_unparseable']
    );

    if ($opts['diff-file'] !== null) {
        $diff = computeDiff($prevData ?? [], $tcp, $udp);
        $md = [];
        $md[] = sprintf('Updated community port names from Wikipedia revision `%d` (`%s`).', $revId, $revDate);
        $md[] = '';
        $md[] = sprintf('- **Total entries:** %d (%d TCP, %d UDP)', $entryCount, count($tcp), count($udp));
        $md[] = sprintf('- **Skipped:** %d ranges, %d reserved/unassigned, %d unparseable', $stats['skipped_ranges'], $stats['skipped_reserved'], $stats['skipped_unparseable']);
        $md[] = sprintf('- **Changes:** %d added, %d changed, %d removed', count($diff['added']), count($diff['changed']), count($diff['removed']));
        foreach (['Added' => $diff['added'], 'Changed' => $diff['changed'], 'Removed' => $diff['removed']] as $label => $items) {
            if ($items === []) {
                continue;
            }
            $md[] = '';
            $md[] = '### '.$label.' ('.count($items).')';
            foreach (array_slice($items, 0, 100) as $line) {
                $md[] = '- `'.$line.'`';
            }
            if (count($items) > 100) {
                $md[] = '- …and '.(count($items) - 100).' more';
            }
        }
        file_put_contents((string) $opts['diff-file'], implode("\n", $md)."\n");
    }

    return 0;
}

exit(main($argv));
