# Design Note and Wireframe - Power Outage Update Board

**Course:** CS344 Web Engineering | **Idea #24** | Individual project

**Name:** Muhammad Ahmad | **CMS ID:** 509824

**GitHub repo:** <https://github.com/toasted-baguette22/Power-Outage-Update-Board.git>

**Assignment 1 GitHub Pages demo (static prototype):** <https://toasted-baguette22.github.io/Power-Outage-Update-Board/>

> **Scope:** This is the historical design note for Assignment 1 (client-side prototype) and Assignment 2 (PHP, PDO and Fetch). The current Assignment 3 MERN setup and walkthrough are in [`assignment-3/README.md`](../assignment-3/README.md) and [`assignment-3/TESTING.md`](../assignment-3/TESTING.md).

---

# Part 1 - Assignment 1: Client-side prototype

## 1.1 User and problem

**Primary user:** a student or staff member living or working on a campus (or neighbourhood) divided into zones. When the power fails they want to know: *Is it already reported? Is it verified? Which services are hit? When will it be back?*

**Secondary user:** a utility desk operator who verifies reports and posts recovery updates.

**Problem:** outage information is scattered across messages and word of mouth, so people file duplicate reports and nobody sees a single timeline of what happened and when.

**Core workflow:** (1) report an outage for a zone, with start time, severity and an affected-service checklist, (2) neighbours confirm the report until it is verified, (3) the desk posts status updates and recovery estimates, (4) everyone filters and reads the timeline until power is restored.

**Group-level extension for #24 covered in this stage:** zone-based reports, verification (confirmation threshold + desk verification), update timeline, affected-service checklist, recovery estimate notes, accurate timestamps.

## 1.2 Web Development Life Cycle (WDLC) stages

| Stage | What was done for this assignment |
|---|---|
| Planning | Chose the user, problem and scope from idea #24; decided Assignment 1 is a pure client-side prototype. |
| Analysis | Listed requirements: report form, verification rule, filter/search, timeline, recovery estimate, responsive layout, accessibility. |
| Design | Wireframes (below), colour-coded status system (colour plus text label), mobile-first layout with 640 px and 1000 px breakpoints. |
| Implementation | Semantic HTML, CSS (variables, Grid, Flexbox, media queries), vanilla JavaScript (arrays, functions, events, DOM). |
| Testing | Manual and scripted browser checks: filters, empty state, invalid input, duplicate warning, verification threshold, desk updates, 3 viewport widths, no horizontal overflow, no console errors. |
| Deployment | Source on GitHub; runs by opening `index.html` or via GitHub Pages (static hosting, no backend needed). |
| Maintenance | Assignment 2 added PHP/PDO persistence; Assignment 3 continues the app with React/Express/MongoDB. In the Assignment 1 prototype, thresholds were configured in `js/data.js`. |

## 1.3 Browser client vs server

| Runs in the browser (this assignment) | Server (not used yet) |
|---|---|
| Rendering all pages and cards (DOM) | Serving the static files only (any static host) |
| Form validation (HTML attributes + JavaScript checks) | Nothing - no validation on a server yet |
| Filtering, sorting, searching | Persistent storage (Assignment 2: PHP + database) |
| Verification rule, duplicate detection, duration/ETR calculation | Authentication and roles (Assignment 3) |
| Timestamps via `Date` / `Intl` in the device time zone | Trusted server-side clock (later stages) |
| Sample data held in a JavaScript array (resets on reload) | Shared data between users |

Because data is only in memory, "Utility desk view" is a demonstration toggle, **not** security. Real authorisation arrives in Assignments 2-3.

## 1.4 Data model (client-side)

Each outage record: `id, zone, reporter, email, severity (partial|full), services[], description, startedAt (ISO UTC), status (reported|verified|crew|restored), confirmations, etr (ISO or null), etrNote, restoredAt, timeline[{at, type, text}]`.

Status flow is forward-only: Reported -> Verified -> Crew on site -> Restored. A report auto-verifies when confirmations reach the threshold (`VERIFY_THRESHOLD = 3`).

## 1.5 Wireframes

![Wireframes: desktop and mobile layouts](wireframe.svg)

*Figure 1: Desktop and mobile wireframes (file: `docs/wireframe.svg`).*

## 1.6 Accessibility decisions

Skip link; one `h1` with logical `h2`/`h3`; every control has a `<label>`; related inputs in `<fieldset>`/`<legend>`; correct input types (`email`, `datetime-local`, `search`); `aria-live` for result counts and success messages; `role="alert"` for errors; status shown by text as well as colour; visible focus outline; 44 px minimum button height; dark-mode and reduced-motion support; `<dialog>` for the timeline (focus trapped, Esc closes).

---

# Part 2 - Assignment 2: PHP, PDO and Fetch

Same user, problem and visual identity as Part 1 (see sections 1.1 to 1.6 for the user, WDLC and wireframes). This part covers what changed when the app gained a server.

## 2.1 Architecture

```mermaid
sequenceDiagram
    participant B as Browser (app.js)
    participant A as api.php
    participant V as Validator
    participant R as OutageRepository
    participant D as SQLite
    B->>A: fetch POST /outages (JSON + X-CSRF-Token + session cookie)
    A->>A: Security: session, CSRF check
    A->>V: validate input
    V-->>A: clean data or field errors (422)
    A->>R: create(clean data, owner token)
    R->>D: prepared INSERT statements in one transaction
    D-->>R: ok
    R-->>A: new report
    A-->>B: 201 JSON (hex-escaped text)
    B->>B: render with textContent, show toast, reload list
```

| Runs in the browser | Runs on the server |
|---|---|
| Rendering, filter controls, form handling and loading/error/empty states | Validation of every rule, permissions, CSRF and session handling |
| Browser form validation (convenience only) | Prepared-statement SQL, transactions, constraints |
| Time-zone display and live durations | Verification rule, duplicate detection, status flow, UTC timestamps and server clock |
| One non-sensitive preference (sort order) in localStorage | All records, confirmations and the update timeline in SQLite |

## 2.2 Key decisions

- **SQLite with PDO:** no database server to install, so the project runs with three commands; the schema uses real constraints so the database also protects the data.
- **Single front controller (`api.php`) with path routing:** one file to read in a demo, REST-style verbs and status codes, works with PHP's built-in server and Apache.
- **Session ownership instead of accounts:** each session gets a random token; reports remember their creator's token. This meets "session ownership" now and is replaced by real users in Assignment 3.
- **Desk role by passcode from the environment:** keeps the "utility desk" workflow from Assignment 1 real without putting a secret in the repository.
- **Verification and duplicate checks moved to the server:** the browser could be bypassed, so thresholds and rules live in PHP and the browser only displays the result.
- **Timestamps:** stored as UTC ISO-8601; the browser converts `datetime-local` input to UTC before sending and converts back for display; the server's clock is sent with each list so durations are correct on devices with a wrong clock.

## 2.3 Event/status history

Every change is a row in `timeline_events` (reported, verified, crew, note, restored), written in the same transaction as the change itself. Status can only move forward: reported, verified, crew on site, restored. A report becomes verified automatically when it reaches the confirmation threshold, or when the utility desk moves it forward.

## 2.4 Limits and next stage

The desk passcode is shared and ownership depends on a cookie; Assignment 3 replaces both with individual accounts (hashed passwords, roles) in a MERN stack, and maps these five tables to MongoDB collections.
