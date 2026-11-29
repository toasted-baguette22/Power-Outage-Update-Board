# Power Outage Update Board - Assignment 2 (PHP, PDO and Fetch)

CS344 Web Engineering - **Assignment 2: PHP and Fetch application**

| | |
|---|---|
| **Assigned idea** | #24 - Power Outage Update Board |
| **Group extension** | Outage reports by zone, verification, update timeline, affected-service checklist, recovery estimate notes |
| **Course concepts** | Event/status history, JSON API, validation, filtering, accurate timestamp handling (authentication in simple session form; full authentication follows in Assignment 3) |
| **Student** | Muhammad Ahmad |
| **CMS ID (roll no.)** | 509824 |

This stage extends the Assignment 1 app (kept unchanged in the repository root) with a PHP back end, a SQLite database and a Fetch-based interface. The user problem, sample records and visual design are the same.

## What is new compared with Assignment 1

| Assignment 1 | Assignment 2 |
|---|---|
| Records in a JavaScript array, lost on reload | Records in SQLite via PDO, shared by all visitors |
| Rules checked only in the browser | Every rule re-checked on the server |
| "Utility desk view" checkbox (demo only) | Real desk role: passcode login, server-checked permissions |
| No ownership | Session ownership: only the creator edits or deletes a report |
| No CRUD | Create, read, update, delete with a JSON API |

## Requirements

- PHP 8.5 with the `pdo_sqlite`, `mbstring` and `curl` (tests only) extensions. The code uses nothing newer than PHP 8.1 syntax and avoids features deprecated in 8.4/8.5; it was run and tested on PHP 8.3.
- No Composer packages, no Node, no database server.

## Setup and run (exact steps)

```bash
git clone <your-repo-url>
cd <repo>/assignment-2

cp .env.example .env            # then edit .env and set your own DESK_PASSCODE
php db/seed.php                 # creates data/outages.sqlite and loads 7 sample reports
php -S localhost:8000 -t public # start the built-in web server
```

Open <http://localhost:8000/index.php>. To start over with fresh sample data: `php db/seed.php --reset`.

**Desk sign-in:** click "Utility desk sign-in" (top right) and enter the `DESK_PASSCODE` from your `.env`. The passcode lives only in `.env` (ignored by Git), never in the source code. If `DESK_PASSCODE` is empty, the sign-in button is hidden.

**Settings in `.env`:** `VERIFY_THRESHOLD` (confirmations needed to auto-verify, default 3) and `DUPLICATE_WINDOW_HOURS` (default 6). Both are read in `src/Config.php`.

## Project structure

```
assignment-2/
  public/              web root (the only folder the server exposes)
    index.php          page shell; CSRF meta tag; escaped <noscript> list
    api.php            JSON API front controller
    css/styles.css     Assignment 1 styles + new state styles
    js/app.js          Fetch client with async/await
  src/
    Config.php         .env and settings
    Database.php       PDO connection (exceptions, real prepared statements, foreign keys on)
    Validator.php      server-side validation rules
    OutageRepository.php   all SQL, prepared statements only
    Security.php       sessions, CSRF, ownership token, desk role, login lock-out
    Http.php           JSON output (hex-escaped), errors, e() for HTML encoding
    bootstrap.php      loads classes, shapes rows for the API
  db/
    schema.sql         tables, constraints, indexes
    seed.php           schema + sample data (idempotent, --reset)
  tests/run.php        19 end-to-end API tests
  docs/                design note, test cases, screenshots
  .env.example         settings template (copy to .env)
```

## Database schema

![Database schema (ER diagram)](docs/schema-er.png)

<details>
<summary>Mermaid source (renders as a live diagram on GitHub)</summary>

```mermaid
erDiagram
    zones ||--o{ outages : "has"
    services ||--o{ outage_services : "listed in"
    outages ||--o{ outage_services : "affects"
    outages ||--o{ confirmations : "confirmed by"
    outages ||--o{ timeline_events : "logs"

    zones {
        text code PK
        text name
    }
    services {
        text key PK
        text label
    }
    outages {
        int id PK
        text zone_code FK
        text reporter_name
        text email
        text severity
        text description
        text started_at
        text status
        text etr_at
        text etr_note
        text restored_at
        text owner_token
        text created_at
        text updated_at
    }
    outage_services {
        int outage_id FK
        text service_key FK
    }
    confirmations {
        int id PK
        int outage_id FK
        text voter_token
        text created_at
    }
    timeline_events {
        int id PK
        int outage_id FK
        text event_type
        text message
        text created_at
    }
```

</details>

Constraints enforced by the database itself: `CHECK` on severity, status, event type and text lengths; foreign keys with `ON DELETE CASCADE`; `UNIQUE (outage_id, voter_token)` so a visitor can confirm a report only once. All timestamps are stored as UTC ISO-8601 text (`2026-11-29T16:30:00Z`) and shown in each viewer's own time zone; the server also sends its clock so durations stay right even when a device clock is wrong.

## JSON API

Base path: `api.php/...` (all responses are JSON; errors look like `{"error":{"code","message","fields"}}`).

| Method and path | Purpose | Who | Success |
|---|---|---|---|
| `GET /session` | CSRF token, role, zones, services, settings | anyone | 200 |
| `POST /login`, `POST /logout` | desk role | anyone | 200 |
| `GET /summary` | dashboard figures | anyone | 200 |
| `GET /outages?zone&status&service&q&sort` | list with server-side filtering | anyone | 200 |
| `POST /outages` | create a report | anyone | 201 |
| `GET /outages/{id}` | one report with timeline | anyone | 200 |
| `PUT /outages/{id}` | edit own report while "reported" | owner | 200 |
| `DELETE /outages/{id}` | delete own report while "reported", or any as desk | owner / desk | 204 |
| `POST /outages/{id}/confirm` | "I see this too"; auto-verifies at the threshold | anyone, once each | 200 |
| `POST /outages/{id}/updates` | status (forward only), note, recovery estimate | desk only | 200 |

Error codes used: 400 bad JSON, 401 wrong passcode, 403 forbidden or CSRF, 404 not found, 405 method, 409 duplicate or already confirmed, 415 wrong content type, 422 validation, 429 login lock-out, 503 desk disabled, 500 unexpected (details go to the server log, not the client).

## How each security requirement is met

| Requirement | Implementation |
|---|---|
| Prepared statements for all input | `src/OutageRepository.php`: every value is a bound `:param`. The only dynamic SQL is a fixed `ORDER BY` whitelist and a list of `?` placeholders built from an integer count. `PDO::ATTR_EMULATE_PREPARES` is off. |
| Server-side validation | `src/Validator.php`: required fields, lengths, email format, zone and service whitelists, timestamp parsing (not in the future, within 7 days), estimate after start, forward-only status. Filters and sort are validated too. |
| Output encoding | Browser: text is inserted with `textContent` only (`h()` helper in `app.js`), never `innerHTML`. Server: `Http::e()` (`htmlspecialchars`) for the `<noscript>` HTML list; JSON is emitted with `JSON_HEX_TAG/AMP/APOS/QUOT`. A Content-Security-Policy blocks inline scripts. |
| CSRF protection | A random per-session token must arrive in the `X-CSRF-Token` header on every non-GET request (`hash_equals`); the token rotates on login and logout. Session cookie is `HttpOnly`, `SameSite=Lax`. |
| Session ownership | Each visitor session has a random `owner_token`; reports store their creator's token. Only that session can edit/delete, and only until verification. Other visitors never see the email. The desk role (passcode login) can update or delete any report. |
| Other measures | Session ID regenerated at login (fixation), passcode compared with `hash_equals`, 5-failure login lock-out, 16 KB body limit, secrets only in `.env`. |
| Browser storage | `localStorage` stores one non-sensitive preference: the chosen sort order. No tokens, names or reports are stored. |

## Fetch interface and request states

`public/js/app.js` talks to the API only through one `api()` wrapper (`fetch`, `async/await`, JSON, CSRF header, one automatic retry after a stale token). The list shows exactly one of four states: **loading** (spinner), **error** (message and "Try again"), **empty** (no matches) or the **results**. Saving shows "Saving..." on the button, success shows a toast, and failures show per-field errors from the server (422), a duplicate-report notice (409) or a general message. Typing in the search box is debounced, and an older in-flight request is cancelled with `AbortController`. No page reloads are used after the first load.

## Tests

```bash
php tests/run.php
```

The script seeds a temporary database, starts its own PHP server, and runs **19 end-to-end tests**: missing and invalid input (422), successful create, successful update, CSRF failures, non-owner and non-desk attempts (403), desk login and lock-out, confirmations and auto-verification, forward-only status, duplicates, SQL-injection and XSS text, cascade delete, filters and protocol errors. Result: **19 of 19 pass**. The full case list is in [docs/test-cases.md](docs/test-cases.md), together with a manual browser checklist.

## Screenshots

| Desktop (1280 px) | Tablet (768 px) | Mobile (375 px) |
|---|---|---|
| ![Desktop](docs/screenshots/desktop-1280.png) | ![Tablet](docs/screenshots/tablet-768.png) | ![Mobile](docs/screenshots/mobile-375.png) |

| Timeline + desk form | Edit own report | Server validation errors |
|---|---|---|
| ![Timeline](docs/screenshots/timeline-desk-form.png) | ![Edit](docs/screenshots/edit-mode.png) | ![Errors](docs/screenshots/state-validation-errors.png) |

| Empty state | Error state |
|---|---|
| ![Empty](docs/screenshots/state-empty.png) | ![Error](docs/screenshots/state-error.png) |

## Requirement checklist

| Requirement | Where |
|---|---|
| PHP 8.5, PDO, SQLite; schema and seed script | `db/schema.sql`, `db/seed.php`, `src/Database.php` |
| CRUD workflow with prepared statements | `src/OutageRepository.php`, `public/api.php` |
| JSON endpoint called with Fetch and async/await; loading, success, empty, error states | `public/api.php`, `public/js/app.js` |
| Server validation, output encoding, session ownership, CSRF | `src/Validator.php`, `src/Security.php`, `src/Http.php` |
| 4+ test cases incl. invalid input, successful update, unauthorized operation | `tests/run.php` (19), `docs/test-cases.md` |
| Browser storage only for a non-sensitive preference | sort order in `app.js` |
| README, screenshots, idea/rule, run instructions | this file |
| No credentials uploaded | `.env` and the database file are git-ignored; only `.env.example` is committed |

## Walkthrough tips (live demo)

- **Small live changes:** change `VERIFY_THRESHOLD` in `.env`; add a zone or service row in `db/seed.php` and reseed; change the 7-day limit in `src/Validator.php`; change the colour variables at the top of `public/css/styles.css`.
- **Be ready to explain:** the request path (`app.js` -> `api()` -> `api.php` -> `Validator` -> `OutageRepository` -> SQLite -> JSON -> `renderList`); why validation exists on both sides; how a CSRF attack would fail; why `textContent` and `htmlspecialchars` are used; how ownership differs from the desk role; why timestamps are stored in UTC.

## Known limits

Ownership is tied to the browser session cookie, so clearing cookies loses the ability to edit your own reports. The desk role uses one shared passcode, not individual accounts; proper user accounts, password hashing and roles are the Assignment 3 stage. SQLite is ideal for this demo but allows one writer at a time.

## Attribution

All code, data and text were written for this assignment. No third-party libraries, frameworks or images are used.
