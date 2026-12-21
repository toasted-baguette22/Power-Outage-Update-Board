# Assignment 3 testing guide

This walkthrough exercises the React client and the Express API against a local MongoDB database. Use demo accounts only; the seed command deletes and recreates demo records.

## 1. Start a clean local demo

Install Node.js 20.19+ (or 22.12+) and either MongoDB Community Server or an Atlas database. Follow the [MongoDB setup and `.env` instructions](README.md#local-setup) in the Assignment 3 README first. In particular, start the local MongoDB service or configure an Atlas URI, replace `JWT_SECRET`, and do not use production data with the seed script.

Terminal 1:

```bash
cd assignment-3/server
cp .env.example .env
```

Edit `.env` as explained in the README. For PowerShell, use `Copy-Item .env.example .env`.

```bash
npm ci
npm run seed
npm run dev
```

Terminal 2:

```bash
cd assignment-3/client
npm ci
npm run dev
```

Open <http://localhost:5173>. Keep both terminals running. The API health check is <http://localhost:5000/api/health> and should return `{"status":"ok"}`.

Seeded demo accounts:

| Account | Password | Role |
|---|---|---|
| `ahmad@example.com` | `visitor123` | visitor and owner of seeded reports |
| `desk@example.com` | `desk1234` | utility desk |
| `admin@example.com` | `admin1234` | admin |

These are public demo credentials, not deployment credentials.

## 2. Test the public board

1. Reload the page and check that summary numbers and outage cards appear.
2. Search for `library`; then try a search term that cannot match any report. The board should show the empty state. Use **Clear** to restore the reports.
3. Filter by a zone, status, and affected service. Combine filters, change sort order, then clear them.
4. Open an outage timeline and verify its events and timestamps.
5. Test the responsive layout using browser device emulation at approximately 375 px (mobile), 768 px (tablet), and 1280 px (desktop).

## 3. Test visitor authentication and CRUD

1. Sign in as `ahmad@example.com` / `visitor123`.
2. Create a report with a valid zone, start time in the past, severity, and a description of at least 10 characters. Confirm it appears without a full page reload.
3. Try submitting with a missing zone, missing name, invalid email, missing start time, or a description shorter than 10 characters. The browser should block invalid fields.
4. Edit one of Ahmad's reports and confirm the revised description appears in the card/timeline.
5. Click **Delete** on a report you own and confirm the browser prompt. The report should disappear.
6. Confirm an active report. Confirming the same report again with the same account should show the duplicate-confirmation message.
7. Sign out, create a second visitor account, sign in, and try editing or deleting Ahmad's remaining report. The API should reject the operation with a permission message.
8. While signed in as either visitor, try **New feature: zone subscriptions**: select/deselect zones, reload the page, and sign in again. Your selected zones should remain saved to your account.

Use an outage that has not already reached the verification threshold when testing confirmations. Re-running the seed command restores the demo data.

## 4. Test utility desk authorization and updates

1. Sign in as `desk@example.com` / `desk1234`.
2. Choose **Desk update** for an active report. Set status to **Verified**, add a note, and publish.
3. Repeat with **Crew on site**, then **Restored**. Check the timeline for each update and that the card status changes.
4. Try to move a report backwards (for example, from `crew` to `verified`) using the UI/API. The server should reject the invalid transition.
5. Sign out and sign in as a regular visitor. The desk update control should be absent, and a direct API request should return `403`.

## 5. Exercise loading and error states

- **Loading:** reload the page and observe the loading indicator while the board requests data.
- **Empty:** use a unique search string or filter combination with no results.
- **Error:** stop the API process, then reload the browser page. The board should show an error and **Try again**. Restart the API and retry.
- **Success:** restore the API and reload; the summary and report list should return.

## 6. Run automated checks

From the repository root, run:

```bash
cd assignment-3/server
npm ci
npm test
```

The API tests use an isolated in-memory MongoDB instance and do not touch the configured local/Atlas database. Then build the React production bundle:

```bash
cd ../client
npm ci
npm run build
```

To run the pre-existing Assignment 2 integration tests, return to the repository root and run:

```bash
php tests/run.php
```

## 7. Optional API checks

With the API running, these calls can verify public access and expected status codes:

```bash
curl -i http://localhost:5000/api/health
curl -i 'http://localhost:5000/api/outages?zone=north&status=active'
```

Attempting to create an outage without a token should return `401`:

```bash
curl -i -X POST http://localhost:5000/api/outages \
  -H 'Content-Type: application/json' \
  -d '{}'
```
