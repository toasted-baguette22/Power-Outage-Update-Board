# Power Outage Update Board - Assignment 3

CS344 Web Engineering - MERN full-stack stage

| Item | Value |
|---|---|
| Assigned idea | #24 - Power Outage Update Board |
| Individual rule | Reports are grouped by zone; utility-desk updates follow reported -> verified -> crew -> restored. |
| New feature | Authenticated users can subscribe to zones and follow preferred areas. |
| Student | Muhammad Ahmad |
| CMS ID | 509824 |

This folder contains the Assignment 3 implementation of the same Power Outage Update Board. The earlier stages remain in the repository history, and the Assignment 2 PHP/PDO source remains at the repository root. Assignment 3 adds React, Express, MongoDB, JWT authentication, password hashing and role-aware operations.

For a step-by-step manual walkthrough of the workflows, see [TESTING.md](TESTING.md).

## Repository and branch

GitHub repository: [toasted-baguette22/Power-Outage-Update-Board](https://github.com/toasted-baguette22/Power-Outage-Update-Board).

This Assignment 3 stage is on the `assignment-3` branch. Once that branch has been pushed to GitHub, clone it with:

```bash
git clone --branch assignment-3 https://github.com/toasted-baguette22/Power-Outage-Update-Board.git
cd Power-Outage-Update-Board
```

The branch is not currently published on GitHub; until it is pushed, use the existing local checkout containing this folder.

## Local setup

You need **Node.js 20.19+** (or 22.12+) and either a local MongoDB server or a MongoDB Atlas database.

### 1. Set up MongoDB

**Option A — Local MongoDB Community Server**

1. Install MongoDB Community Server using the [official installation guide](https://www.mongodb.com/docs/manual/installation/) for your operating system. Start the MongoDB service after installation.
2. Confirm that the default local address is reachable:

   ```bash
   mongosh "mongodb://127.0.0.1:27017/power_outage_board" --eval "db.runCommand({ ping: 1 })"
   ```

   The command should return `ok: 1`. The URI in `.env.example` uses this local address; MongoDB creates the `power_outage_board` database when the seed script first writes to it.

**Option B — MongoDB Atlas**

1. Create a cluster in [MongoDB Atlas](https://www.mongodb.com/atlas) and create a database user.
2. In Atlas **Network Access**, allow your current IP address. Avoid `0.0.0.0/0` except for temporary testing.
3. Use **Connect → Drivers** to copy the connection URI. Replace the username, password, and cluster host placeholders. URL-encode special characters in the database user's password.
4. Put the URI in `MONGODB_URI` in `server/.env`. Example shape:

   ```text
   mongodb+srv://<db_user>:<url_encoded_password>@<cluster-host>/power_outage_board?retryWrites=true&w=majority
   ```

   Never paste Atlas credentials into source code, screenshots, chat, or a committed file.

### 2. Configure the API environment

From the repository root:

```bash
cd assignment-3/server
cp .env.example .env
```

On Windows PowerShell, use `Copy-Item .env.example .env` instead of `cp`. Open the newly created `.env` file in `assignment-3/server` and set values for your machine:

| Variable | Required | Purpose | Local example |
|---|---|---|---|
| `PORT` | No | Express API port | `5000` |
| `MONGODB_URI` | Yes | MongoDB connection string | `mongodb://127.0.0.1:27017/power_outage_board` |
| `JWT_SECRET` | Yes | Signs login tokens; use a private random value | Generate a value as below |
| `CLIENT_ORIGIN` | No | Browser origin allowed by CORS | `http://localhost:5173` |

The file is plain `KEY=value` text, one setting per line, with no `export` prefix. A local `.env` should look like this after you replace the JWT placeholder:

```dotenv
PORT=5000
MONGODB_URI=mongodb://127.0.0.1:27017/power_outage_board
JWT_SECRET=paste_the_generated_random_value_here
CLIENT_ORIGIN=http://localhost:5173
```

For Atlas, replace only `MONGODB_URI` with your Atlas `mongodb+srv://...` connection string. Do not put angle brackets around the JWT value or commit the actual `.env` file.

Generate a random JWT secret with Node.js:

```bash
node -e "console.log(require('node:crypto').randomBytes(64).toString('hex'))"
```

Copy the output into `JWT_SECRET` in `.env`. Do not use the example placeholder in a real deployment. `.env` is ignored by Git; only `.env.example` is committed.

### 3. Seed and run the API

In the `assignment-3/server` directory:

```bash
npm ci
npm run seed
npm run dev
```

`npm run seed` **deletes and recreates** the demo users, reports, and subscriptions in the database named in `MONGODB_URI`. Use a separate, disposable database for this assignment; do not point the seed script at production data.

### 4. Run the React client

In a second terminal, from the repository root:

```bash
cd assignment-3/client
npm ci
npm run dev
```

Open `http://localhost:5173`. The API is at `http://localhost:5000/api`. The client defaults to that local API address. To build for a different API address, set `VITE_API_URL` in the environment before building (for example, in Bash: `VITE_API_URL=https://api.example.com/api npm run build`; in PowerShell: `$env:VITE_API_URL="https://api.example.com/api"; npm run build`).

The seed creates these accounts:

| Account | Password | Role |
|---|---|---|
| `desk@example.com` | `desk1234` | desk |
| `admin@example.com` | `admin1234` | admin |
| `ahmad@example.com` | `visitor123` | visitor |

Rerun `npm run seed` to replace the demo data (this deletes existing data in the configured database).
The seeded credentials are public demo accounts; change or disable them before deploying.

## Production build

```bash
cd assignment-3/client
npm run build
```

Deploy `dist/` as a static React app. Set `VITE_API_URL` at build time to the deployed API base, for example `https://api.example.com/api`. Set `CLIENT_ORIGIN` on the API to the deployed client origin, and configure `MONGODB_URI` and a private `JWT_SECRET` in the API host's environment settings. Do not deploy the demo accounts or use the example secret.

## REST API

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| POST | `/api/auth/register` | public | Create visitor account |
| POST | `/api/auth/login` | public | Login |
| GET | `/api/outages/lookups` | public | Zones and services |
| GET | `/api/outages/summary` | public | Dashboard summary |
| GET | `/api/outages` | public | Search/filter reports |
| GET | `/api/outages/:id` | public | One report |
| POST | `/api/outages` | authenticated | Create report |
| PUT | `/api/outages/:id` | owner or desk/admin | Edit report |
| DELETE | `/api/outages/:id` | owner or desk/admin | Delete report |
| POST | `/api/outages/:id/confirm` | authenticated | Confirm report |
| POST | `/api/outages/:id/updates` | desk/admin | Progress or restore report |
| GET | `/api/subscriptions` | authenticated | Read zone subscriptions |
| PUT | `/api/subscriptions` | authenticated | Replace subscriptions |

Protected requests use `Authorization: Bearer <JWT>`. JWT secrets and database credentials live in ignored server `.env` files.

## MongoDB data model

`users` stores names, unique lowercase emails, bcrypt password hashes and roles. `outages` stores report fields, service arrays, confirmation user ObjectIds and an embedded status timeline. `subscriptions` stores one document per user with followed zone codes.

| Assignment 2 SQLite/PHP | Assignment 3 MongoDB/Mongoose |
|---|---|
| `zones(code, name)` | Server lookup; `Outage.zone` and `Outage.zoneName` |
| `outages` row | `Outage` document |
| `outage_services` | `Outage.services` array |
| `confirmations` | `Outage.confirmedBy` ObjectId array |
| `timeline_events` | Embedded `Outage.timeline` documents |
| PHP session owner token | `Outage.createdBy` plus JWT |
| PHP shared desk passcode | `User.role` (`desk` or `admin`) plus JWT |

## Interface states

The React interface provides loading, success, empty and API error states. It is responsive at desktop, tablet and mobile widths and includes search/filter, summary figures, timelines, CRUD controls, authentication and zone subscriptions.

## Tests

```bash
cd assignment-3/server
npm test
```

The suite starts an isolated in-memory MongoDB instance and covers registration/password hashing/login, health/lookups, invalid input, search and summary, create/edit/delete, duplicates and confirmations, ownership, desk authorization/status transitions, and subscriptions. Result: 10 of 10 pass.

## Security

- Passwords are bcrypt-hashed; plaintext passwords are never stored.
- JWT tokens contain user ID and role and expire after two hours.
- Mongoose validation and route-level checks run on the server.
- Protected routes verify authentication and ownership or role.
- CORS is restricted using `CLIENT_ORIGIN`.
- Search input is escaped before creating regular expressions.
- `.env` and `node_modules` are excluded by Git.

## Attribution

All application code and copy were written for this assignment. React, Express and Mongoose are third-party open-source packages; no copied site template or generated full-site asset is used.
