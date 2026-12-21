# Power Outage Update Board — Assignment 3

CS344 Web Engineering · Full-stack MERN application

| | |
|---|---|
| **Assigned idea** | #24 — Power Outage Update Board |
| **Student** | Muhammad Ahmad |
| **CMS ID** | 509824 |
| **Repository** | [toasted-baguette22/Power-Outage-Update-Board](https://github.com/toasted-baguette22/Power-Outage-Update-Board) |
| **Assignment branch** | `assignment-3` |

This is the Assignment 3 version of the same outage reporting project developed in Assignments 1 and 2. The earlier stages remain in the repository history; the PHP/PDO Assignment 2 implementation is also retained in the repository root.

## What the app does

- Lets campus residents report, search and filter power outages by zone, status and affected service.
- Shows active-outage summaries and report update timelines.
- Uses a React responsive interface with loading, empty, success and error states.
- Provides an Express JSON REST API backed by MongoDB and Mongoose.
- Authenticates users with hashed passwords and expiring JWTs. Report editing/deletion checks ownership; utility-desk updates require the desk or admin role.
- Lets signed-in users save zone subscriptions.

## Run locally

To get this stage from GitHub, the `assignment-3` branch must first be pushed. Then clone it with:

```bash
git clone --branch assignment-3 https://github.com/toasted-baguette22/Power-Outage-Update-Board.git
cd Power-Outage-Update-Board
```

Requirements: Node.js **20.19+** (or 22.12+) and either MongoDB Community Server or a MongoDB Atlas database.

Detailed platform-specific MongoDB, Atlas and environment-variable instructions are in [`assignment-3/README.md`](assignment-3/README.md). The short version:

1. Start a local MongoDB service, or create an Atlas database user and allow your IP address.
2. In a terminal, configure and start the API:

   ```bash
   cd assignment-3/server
   cp .env.example .env
   npm ci
   ```

   Set `MONGODB_URI` to your database connection and replace `JWT_SECRET` with a private random value in `.env`. Example local settings:

   ```dotenv
   PORT=5000
   MONGODB_URI=mongodb://127.0.0.1:27017/power_outage_board
   JWT_SECRET=paste_a_generated_random_value_here
   CLIENT_ORIGIN=http://localhost:5173
   ```

   Then seed the demo database and start the API:

   ```bash
   npm run seed
   npm run dev
   ```

   **Seeding deletes and recreates demo records in the database named by `MONGODB_URI`. Do not point it at production data.**

3. In a second terminal, start the React client:

   ```bash
   cd assignment-3/client
   npm ci
   npm run dev
   ```

4. Open <http://localhost:5173>. The API health check is <http://localhost:5000/api/health>.

### Demo accounts

| Email | Password | Role |
|---|---|---|
| `ahmad@example.com` | `visitor123` | Visitor and owner of seeded reports |
| `desk@example.com` | `desk1234` | Utility desk |
| `admin@example.com` | `admin1234` | Admin |

These are public demo credentials for local testing only. Do not deploy them.

## Tests and manual walkthrough

Run the API test suite and build the client:

```bash
cd assignment-3/server
npm test
cd ../client
npm run build
```

The API tests use an isolated in-memory MongoDB instance. For a hands-on test plan covering registration, CRUD, authorization, filtering, subscriptions, desk updates and UI states, see [`assignment-3/TESTING.md`](assignment-3/TESTING.md).

The API endpoint list, request examples and status codes are documented in [`assignment-3/server/API.md`](assignment-3/server/API.md).

## Data model

MongoDB stores `User`, `Outage`, and `Subscription` documents. Outages embed their timeline events, confirmed user IDs, and affected services. The PHP-to-MongoDB mapping from Assignment 2 is in [`assignment-3/README.md`](assignment-3/README.md#mongodb-data-model).

## Assignment stages

- **Assignment 1:** client-side HTML/CSS/JavaScript prototype, preserved in the earlier assignment commit.
- **Assignment 2:** PHP/PDO/SQLite and Fetch version, retained in the root PHP files and history.
- **Assignment 3:** React/Express/MongoDB version in [`assignment-3/`](assignment-3/).

## Attribution

Application code and copy were written for this coursework. React, Express, Mongoose and the other listed packages are third-party open-source dependencies; no copied site template or third-party visual assets are used.
