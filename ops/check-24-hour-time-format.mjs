import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';

const root = path.resolve(import.meta.dirname, '..');
const sourceRoot = path.join(root, 'resources/js');
const files = [];
function walk(dir) {
  for (const item of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, item.name);
    if (item.isDirectory()) walk(full);
    else if (/\.(tsx?|jsx?|php)$/.test(item.name)) files.push(full);
  }
}
walk(sourceRoot);
for (const dir of ['app', 'resources/views', 'routes', 'database/migrations']) walk(path.join(root, dir));
const all = files.map(file => [file, fs.readFileSync(file, 'utf8')]);
const violations = [];
for (const [file, text] of all) {
  const rel = path.relative(root, file);
  if (/type\s*=\s*["'](?:time|datetime-local)["']/.test(text)) violations.push(`${rel}: native locale-dependent time input`);
  if (/toLocaleTimeString\s*\(/.test(text)) violations.push(`${rel}: use shared formatTime24 instead of toLocaleTimeString`);
  if (/hour12\s*:\s*true/.test(text)) violations.push(`${rel}: 12-hour formatting explicitly enabled`);
  if (/\b(?:g|h):i\s*[Aa]/.test(text)) violations.push(`${rel}: 12-hour PHP-style time format`);
}
const shared = fs.readFileSync(path.join(sourceRoot, 'time24.ts'), 'utf8');
assert.match(shared, /hourCycle:\s*'h23'/, 'Shared formatter must force 00–23 hour cycle');
assert.match(shared, /\(\?:\[01\]\\\\d\|2\[0-3\]\):\[0-5\]\\\\d/, 'Shared input pattern must reject hours 24+ and invalid minutes');
assert.equal(violations.length, 0, violations.join('\n'));

for (const locale of ['en-US', 'fa-IR', 'de-DE']) {
  const dateTimeFormat = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short', hourCycle: 'h23', timeZone: 'UTC' });
  const renderedDateTime = dateTimeFormat.format(new Date('2026-12-18T16:45:00Z'));
  const normalizedDateTime = renderedDateTime.replace(/[۰-۹٠-٩]/g, digit => String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(digit) % 10));
  assert.ok(normalizedDateTime.includes('16:45'), `${locale} date-time should retain a 24-hour value: ${renderedDateTime}`);
  assert.doesNotMatch(renderedDateTime, /\b(?:AM|PM)\b/i);
  const format = new Intl.DateTimeFormat(locale, { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'UTC' });
  for (const [iso, expected] of [['2026-12-18T00:05:00Z', '00:05'], ['2026-12-18T16:45:00Z', '16:45'], ['2026-12-18T23:59:00Z', '23:59']]) {
    const rendered = format.format(new Date(iso));
    const normalized = rendered.replace(/[۰-۹٠-٩]/g, digit => String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(digit) % 10));
    assert.match(normalized, /(?:^|\D)\d{2}:\d{2}(?:\D|$)/, `${locale} rendered a 24-hour clock: ${rendered}`);
    assert.doesNotMatch(rendered, /\b(?:AM|PM)\b/i, `${locale} must not render meridiem markers`);
    assert.ok(normalized.includes(expected), `${locale}: expected ${expected}, received ${rendered}`);
  }
}
console.log(`24-hour time audit passed for ${files.length} application source files and 3 locales.`);
