# Power Outage Update Board - Assignment 3

CS344 Web Engineering - MERN full-stack stage

| Item | Value |
|---|---|
| Assigned idea | #24 - Power Outage Update Board |
| Individual rule | Reports are grouped by zone; utility-desk updates follow reported -> verified -> crew -> restored. |
| New feature | Authenticated users can subscribe to zones and follow preferred areas. |
| Student | Muhammad Ahmad |
| CMS ID | 509824 |

The Assignment 3 implementation lives in the root-level `client/` (React) and `server/` (Express/MongoDB) folders. The earlier assignment stages remain in the repository history, and the Assignment 2 PHP/PDO source remains at the repository root.

For a step-by-step manual walkthrough of the workflows, see [TESTING.md](TESTING.md).

## Repository and branch

GitHub repository: [toasted-baguette22/Power-Outage-Update-Board](https://github.com/toasted-baguette22/Power-Outage-Update-Board).

This Assignment 3 stage is on the `assignment-3` branch. Clone it with:

```bash
git clone --branch assignment-3 https://github.com/toasted-baguette22/Power-Outage-Update-Board.git
cd Power-Outage-Update-Board
```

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

1. Sign in to [MongoDB Atlas](https://cloud.mongodb.com/). Create an organization if needed, then create a project for this coursework (for example, `Power Outage Board`).
2. Create a cluster in that project. The free/shared option is enough for a local coursework demo. Wait until the cluster is ready.
3. Create a **database user** for the application:
   - In the project sidebar, open **Security → Database Access** (some Atlas layouts label this **Database & Network Access**), then choose **Add New Database User**.
   - Select password authentication and create a username and a strong password. This is a MongoDB database user—not your Atlas website login and not an Atlas API key.
   - Grant the built-in **readWrite** role on the `power_outage_board` database. Avoid broad Atlas administration roles for the app database user.
   - Save the username/password in a password manager. If the password includes reserved URI characters such as `@`, `:`, `/`, `?`, `#`, or `%`, URL-encode those characters in the password portion of the URI.
4. Allow the computer running the API to connect:
   - Open **Security → Network Access** (or **IP Access List**) in the same project and select **Add IP Address**.
   - For local development, choose **Add Current IP Address** and save. Allow a short time for Atlas to apply the rule.
   - For a deployed API, allow the API host's stable outbound IP address instead. Your computer's IP does not allow a separate hosted server to connect. Avoid `0.0.0.0/0`; it allows connections from every IP address.
5. Copy the application connection string:
   - Open **Database → Clusters/Database Deployments**, select **Connect → Drivers**, and choose the Node.js driver if Atlas asks.
   - Copy the `mongodb+srv://` URI. Replace its username/password placeholders, and make sure the database name is `power_outage_board`. Keep the query options Atlas supplies.
   - The URI has this shape:

   ```text
   mongodb+srv://myAppUser:myEncodedPassword@cluster0.example.mongodb.net/power_outage_board?retryWrites=true&w=majority
   ```

   The host above is only an example; use the exact cluster host Atlas provides. Never paste real Atlas credentials into source code, screenshots, chat, or a committed file.
6. Put this URI in the API `.env` file as described below, then start the API and run its seed command. If the seed completes and `http://localhost:5000/api/health` returns `{"status":"ok"}`, the application connected. **Seeding deletes and recreates this app's demo users, outages, and subscriptions in the configured database. Use a new or disposable database, not data you need to keep.**

> **This application does not use an Atlas Administration API key to connect to the database.** Atlas Admin API keys manage Atlas resources through administrative HTTP endpoints; they do not grant the application database access. The app uses the database user's username/password in `MONGODB_URI`.

### 2. Configure the API environment

From the repository root:

```bash
cd server
cp .env.example .env
```

On Windows PowerShell, use `Copy-Item .env.example .env` instead of `cp`. Open the newly created `.env` file in `server` and set values for your machine:

| Variable | Required | Purpose | Local example |
|---|---|---|---|
| `PORT` | No | Express API port | `5000` |
| `MONGODB_URI` | Yes | MongoDB connection string: local MongoDB or Atlas `mongodb+srv://` URI | `mongodb://127.0.0.1:27017/power_outage_board` |
| `JWT_SECRET` | Yes | Signs login tokens; use a private random value | Generate a value as below |
| `CLIENT_ORIGIN` | No | Browser origin allowed by CORS | `http://localhost:5173` |

The file is plain `KEY=value` text, one setting per line, with no `export` prefix. A local `.env` should look like this after you replace the JWT placeholder:

```dotenv
PORT=5000
MONGODB_URI=mongodb://127.0.0.1:27017/power_outage_board
JWT_SECRET=paste_the_generated_random_value_here
CLIENT_ORIGIN=http://localhost:5173
```

For Atlas, replace `MONGODB_URI` with the full URI from **Connect → Drivers**, including the `power_outage_board` database name and query options. For example:

```dotenv
MONGODB_URI=mongodb+srv://myAppUser:myEncodedPassword@cluster0.example.mongodb.net/power_outage_board?retryWrites=true&w=majority
```

Replace the example username, password, and host with your own values. Do not include `<` or `>` around them. Do not put angle brackets around the JWT value or commit the actual `.env` file.

Generate a random JWT secret with Node.js:

```bash
node -e "console.log(require('node:crypto').randomBytes(64).toString('hex'))"
```

Copy the output into `JWT_SECRET` in `.env`. Do not use the example placeholder in a real deployment. `.env` is ignored by Git; only `.env.example` is committed.

### 3. Seed and run the API

In the `server` directory:

```bash
npm ci
npm run seed
npm run dev
```

`npm run seed` **deletes and recreates** the demo users, reports, and subscriptions in the database named in `MONGODB_URI`. Use a separate, disposable database for this assignment; do not point the seed script at production data.

#### Atlas connection troubleshooting

- **IP not allowed or connection times out:** add the current API host's public outbound IP under the Atlas project's Network Access list. For local work, this is the public IP of the computer running `npm run dev`. Retry after Atlas applies the change.
- **Authentication failed:** make sure the URI uses a **Database Access** user (not your Atlas account), the correct password, and a database role that permits access. URL-encode reserved characters in the URI password.
- **URI parse or DNS SRV error:** copy the complete URI from **Connect → Drivers**, preserving `mongodb+srv://` and Atlas's query options. Check that the cluster is running and your network permits DNS access.
- **Seeded records do not appear in the app:** make sure both the seed command and API use the same `server/.env` and `MONGODB_URI`.
- **API key question:** this app uses a MongoDB database user's credentials—not an Atlas Admin API key.

### 4. Run the React client

In a second terminal, from the repository root:

```bash
cd client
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
cd client
npm run build
```

Deploy `client/dist/` as a static React app. Set `VITE_API_URL` at build time to the deployed API base, for example `https://api.example.com/api`. Set `CLIENT_ORIGIN` on the API to the deployed client origin, and configure `MONGODB_URI` and a private `JWT_SECRET` in the API host's environment settings. Do not deploy the demo accounts or use the example secret.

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
cd server
npm test
```

The suite starts an isolated in-memory MongoDB instance and covers registration/password hashing/login, health/lookups, invalid input, search and summary, create/edit/delete, duplicates and confirmations, ownership, desk authorization/status transitions, and subscriptions. Build the client as well:

```bash
cd ../client
npm ci
npm run build
```

See [`TESTING.md`](TESTING.md) for the manual walkthrough and [`server/API.md`](server/API.md) for endpoint details.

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
