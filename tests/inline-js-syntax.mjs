#!/usr/bin/env node
/**
 * Lint every inline <script> block across Blade views:
 *  1. Fails immediately if any Blade echo `{{ ... }}` or `{!! ... !!}` appears inside <script>
 *     (which HTML-escapes JSON quotes to &quot; and causes a JS SyntaxError — always use @json).
 *  2. Neutralizes @json(...) and Blade control directives, then verifies JS syntax with `new Function`.
 */
import fs from 'node:fs';
import path from 'node:path';

const viewsRoot = path.resolve(import.meta.dirname, '../resources/views');

function walk(dir) {
  const out = [];
  for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, ent.name);
    if (ent.isDirectory()) out.push(...walk(full));
    else if (ent.name.endsWith('.blade.php')) out.push(full);
  }
  return out.sort();
}

function neutralizeAtJson(code) {
  let out = '';
  let i = 0;
  while (i < code.length) {
    if (code.startsWith('@json(', i)) {
      let depth = 0;
      let j = i + 5;
      let quote = null;
      while (j < code.length) {
        const ch = code[j];
        if (quote) {
          if (ch === '\\') { j += 2; continue; }
          if (ch === quote) quote = null;
        } else if (ch === '\'' || ch === '"') {
          quote = ch;
        } else if (ch === '(') {
          depth++;
        } else if (ch === ')') {
          depth--;
          if (depth === 0) { j++; break; }
        }
        j++;
      }
      out += 'null';
      i = j;
      continue;
    }
    out += code[i++];
  }
  return out;
}

const files = walk(viewsRoot);
let checkedBlocks = 0;
const failures = [];

for (const file of files) {
  const rel = path.relative(path.resolve(import.meta.dirname, '..'), file);
  const src = fs.readFileSync(file, 'utf8');
  const scriptRe = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi;
  let m;
  let blockIdx = 0;
  while ((m = scriptRe.exec(src)) !== null) {
    const attrs = m[1] || '';
    if (/\bsrc\s*=/i.test(attrs) || /type\s*=\s*["']application\/json["']/i.test(attrs)) {
      continue;
    }
    blockIdx++;
    checkedBlocks++;
    const raw = m[2];
    if (/(?<!@)\{\{[\s\S]*?\}\}|\{!![\s\S]*?!!\}/.test(raw)) {
      failures.push(`${rel} [script #${blockIdx}]: forbidden Blade echo ({{ ... }} or {!! ... !!}) inside <script>; use @json(...) instead.`);
      continue;
    }
    let js = neutralizeAtJson(raw);
    js = js.replace(/@php[\s\S]*?@endphp/g, '');
    js = js.replace(/^\s*@(?:if|elseif|else|endif|foreach|endforeach|unless|endunless|isset|endisset|empty|endempty|include)\b.*$/gm, '');
    try {
      new Function(js);
    } catch (err) {
      failures.push(`${rel} [script #${blockIdx}]: JS syntax error: ${err.message}`);
    }
  }
}

if (failures.length > 0) {
  for (const f of failures) console.error('FAIL:', f);
  process.exit(1);
}

console.log(`PASS inline Blade <script> syntax check (${checkedBlocks} script block(s) across ${files.length} views verified).`);
