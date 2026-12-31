#!/usr/bin/env python3
"""Generate an exhaustive route inventory/template from routes/api.php.
Authorization conclusions are deliberately left pending for handler review.
"""
import csv
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'routes/api.php'
TARGET = ROOT / 'docs/access-handler-matrix.csv'
route_re = re.compile(r"Route::(get|post|put|patch|delete|match|options|any)\(\s*'([^']+)'\s*,\s*\[([^,]+)::class,\s*'([^']+)'\]")
str_re = re.compile(r"'([^']+)'")


def focus(path: str) -> str:
    p = path.lower()
    if any(k in p for k in ('student', 'family', 'guardian', 'registration')): return 'student-family'
    if any(k in p for k in ('invoice', 'payment', 'billing')): return 'finance-payment'
    if any(k in p for k in ('report', 'export', 'analytics')): return 'reports-export'
    if any(k in p for k in ('exam', 'gradebook', 'grade')): return 'exams-grades'
    if any(k in p for k in ('file', 'attachment', 'asset', 'document', 'font')): return 'private-files'
    if any(k in p for k in ('message', 'communication', 'bot', 'webhook', 'notification')): return 'messaging-webhook'
    return 'remaining-routes'

rows = []
prefixes: list[tuple[int, str, str]] = []
level = 0
for lineno, line in enumerate(SOURCE.read_text().splitlines(), 1):
    m = route_re.search(line)
    if m:
        verb, path, controller, method = m.groups()
        full_path = '/'.join([x.strip('/') for _, x, _ in prefixes if x.strip('/')] + [path.strip('/')])
        group_middleware = ';'.join(m for _, _, m in prefixes if m)
        inline_m = re.search(r"->middleware\((\[[^]]*\]|'[^']*')\)", line)
        if inline_m:
            group_middleware = ';'.join(filter(None, [group_middleware, inline_m.group(1)]))
        rows.append({
            'source_line': lineno, 'method': verb.upper(), 'uri': '/api/' + full_path,
            'handler': controller.strip().split('\\')[-1] + '@' + method,
            'group_prefix': '/'.join(x.strip('/') for _, x, _ in prefixes if x.strip('/')),
            'middleware_from_group': group_middleware or 'none declared in this source group',
            'priority_wave': focus(full_path),
            'role_allow': 'PENDING_HANDLER_REVIEW', 'role_deny': 'PENDING_HANDLER_REVIEW',
            'permission': 'PENDING_HANDLER_REVIEW', 'ownership_scope': 'PENDING_HANDLER_REVIEW',
            'tenant_scope': 'PENDING_HANDLER_REVIEW', 'state_action_constraints': 'PENDING_HANDLER_REVIEW',
            'deny_expected_status': 'PENDING_HANDLER_REVIEW', 'deny_no_state_change_test': 'PENDING_HANDLER_REVIEW',
            'deny_no_data_leak_test': 'PENDING_HANDLER_REVIEW', 'test_reference': 'PENDING',
            'reviewer_school_security': 'PENDING', 'review_status': 'NOT_REVIEWED',
        })
    # Track only prefix group boundaries. Any unmatched group construct remains
    # detectable as a source inventory gap by count comparison in the audit doc.
    opens = line.count('{')
    closes = line.count('}')
    if '->group(function' in line and opens:
        prefix_match = re.search(r"->prefix\('([^']+)'\)", line)
        middleware_match = re.search(r"Route::middleware\((\[[^]]*\]|'[^']*')\)", line)
        level += opens - closes
        prefixes.append((level, prefix_match.group(1) if prefix_match else '', middleware_match.group(1) if middleware_match else ''))
    else:
        level += opens - closes
        while prefixes and prefixes[-1][0] > level:
            prefixes.pop()

# Reviewed rows are kept in docs/access-handler-reviews.json so regeneration never
# silently erases review evidence. Each entry matches by method + uri and may only
# set review columns; human sign-off stays PENDING_HUMAN_SIGNOFF until a school
# security reviewer records it.
REVIEWS = ROOT / 'docs/access-handler-reviews.json'
REVIEW_FIELDS = {'role_allow', 'role_deny', 'permission', 'ownership_scope', 'tenant_scope', 'state_action_constraints',
                 'deny_expected_status', 'deny_no_state_change_test', 'deny_no_data_leak_test', 'test_reference',
                 'reviewer_school_security', 'review_status'}
if REVIEWS.exists():
    import json
    overrides = json.loads(REVIEWS.read_text(encoding='utf-8'))
    index = {(r['method'], r['uri']): r for r in rows}
    for item in overrides:
        key = (item['method'], item['uri'])
        if key not in index:
            raise SystemExit(f'Review override matches no route: {key}')
        for field, value in item['review'].items():
            if field not in REVIEW_FIELDS:
                raise SystemExit(f'Review override sets a non-review column: {field}')
            index[key][field] = value

with TARGET.open('w', newline='', encoding='utf-8-sig') as fh:
    writer = csv.DictWriter(fh, fieldnames=list(rows[0].keys()))
    writer.writeheader()
    writer.writerows(rows)
print(f'Wrote {len(rows)} API route rows to {TARGET.relative_to(ROOT)}')
