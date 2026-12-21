# Test Cases - Assignment 2 (PHP/PDO)

This file documents the PHP/SQLite Assignment 2 test suite. For the current React/Express/MongoDB Assignment 3 tests and manual walkthrough, see [`assignment-3/TESTING.md`](../assignment-3/TESTING.md).

Run all automated tests with `php tests/run.php` (starts its own server and a temporary database; nothing in `data/` is touched).

## Automated API tests (19 of 19 pass)

| # | Case | Type | Expected result |
|---|---|---|---|
| 01 | POST `{}` (all fields missing) | invalid / missing input | 422 with errors for zone, name, severity, description, start time |
| 02 | Bad zone, bad email, future start time, unknown service, 5-character description | invalid input | 422 with an error for each field |
| 03 | Valid report | create | 201; status `reported`, 1 confirmation (the reporter), owner sees own email |
| 04 | Owner edits severity, services and description | **successful update** | 200; change persisted when re-read; edit logged in the timeline |
| 05 | DELETE without CSRF token; POST with wrong token | CSRF | 403 `csrf_failed`; report not deleted |
| 06 | Different visitor tries PUT and DELETE on someone else's report | **unauthorized operation** | 403 for both; email hidden from that visitor |
| 07 | Visitor posts a desk status update | **unauthorized operation** | 403 `forbidden` |
| 08 | Desk login with wrong, then correct passcode | authentication | 401, then 200 and role `desk` kept in session |
| 09 | Second visitor confirms; repeats; third visitor confirms | business rule | 200 (2 confirmations); 409 `already_confirmed`; status becomes `verified` at 3 |
| 10 | Owner edits after verification | invalid operation | 403 |
| 11 | Desk: forward status and recovery estimate; backward status; estimate before start; missing note | desk workflow | 200 applied; 422 for each bad case |
| 12 | Second active report in the same zone near the same time | duplicate check | 409 `duplicate` with the existing report; 201 with `allow_duplicate` |
| 13 | Search text `' OR 1=1 --` and `%` | SQL injection / wildcard | 200, 0 matches, row count unchanged |
| 14 | Description containing `<script>` and `<img onerror>` | XSS | stored as typed; JSON contains `<` escapes, no raw tag; page HTML has no raw tag |
| 15 | Desk deletes a report | delete | 204; then 404; confirmations, timeline and service rows removed (cascade) |
| 16 | Owner deletes own un-verified report | delete | 204 |
| 17 | Bad filter, bad sort, unknown route, non-numeric id, missing id, bad JSON, form-encoded body | protocol errors | 422, 422, 404, 404, 404, 400, 415 |
| 18 | Six wrong passcodes, then the correct one | brute-force protection | 429 lock-out, correct passcode also refused while locked |
| 19 | Filters by zone, status, service and sort by confirmations | read / filter | correct subsets and order from the 7 seeded records |

## Browser checks (done with Chromium; repeat by hand if asked in the demo)

| Check | Expected |
|---|---|
| First page load | spinner, then 7 cards; summary tiles show 4 active, 1 awaiting verification, 3 h 45 min average, Zone A (1) |
| Filter by zone / status / service, search with no match | list updates without reload; empty state "No reports match these filters" |
| Change sort order, reload | the chosen sort is restored (only `outageBoard.sortPreference` is in localStorage) |
| Submit empty form with browser validation turned off | server field errors appear under the fields |
| Create a report | success toast, card appears with "Your report", Edit and Delete buttons |
| Report text `<b>bold?</b> <img src=x onerror=alert(1)>` | displayed literally; no image or bold element is created |
| Edit own report | form switches to "Edit your report", zone and start time locked; saved text appears in the card |
| "I see this too" | count and progress bar increase, button becomes "Confirmed" |
| Desk sign-in with wrong passcode, then correct passcode | "Incorrect passcode."; then "Signed in" badge and Delete buttons on every card |
| Desk update with empty note, then valid note and status Restored | error shown; then badge, timeline and summary update |
| Block the API (offline) and change a filter | error panel with message and "Try again"; works again after retry |
| Widths 375, 768, 1280 px | no horizontal scrolling |
| JavaScript disabled | `<noscript>` list of active outages rendered by PHP with escaped text |
