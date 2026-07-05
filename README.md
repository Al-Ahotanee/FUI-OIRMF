# Federal University Dutse — OIRMF

**Online Incident Reporting and Management Framework**

A secure, enterprise-grade Single Page Application (SPA) for managing, reporting, and adjudicating examination malpractice cases at the Federal University Dutse.

This refactored version runs on **Render (free plan)** with **Neon PostgreSQL (free plan)** — no MySQL, no Apache config, no devcontainer required.

---

## 🏗 Architecture

| Layer       | Original                          | Refactored                          |
|-------------|-----------------------------------|-------------------------------------|
| Backend     | PHP 8.1 + MySQL 8.0 (PDO_MYSQL)   | PHP 8.2 + PostgreSQL (PDO_PGSQL)    |
| Frontend    | React 18 (Babel CDN) + Tailwind   | React 18 (Babel CDN) + Tailwind     |
| Database    | MySQL (auto-created DB)           | Neon PostgreSQL (auto-created tables) |
| Sessions    | PHP file-based sessions           | PostgreSQL-backed sessions (ephemeral-safe) |
| Hosting     | GitHub Codespaces / LAMP stack    | Render Web Service (Docker)         |

### Core Files (5-file monolithic SPA — preserved 1:1)

| File         | Purpose                                                                 |
|--------------|-------------------------------------------------------------------------|
| `api.php`    | Backend router. Handles DB auto-migration, auth, and all REST endpoints. |
| `index.php`  | Public SPA — Landing page + Login/Registration portals.                |
| `admin.php`  | Admin SPA — Full CRUD, 360° case dossiers, system analytics.           |
| `eo.php`     | Exam Officer SPA — Incident triage, case initiation, printable reports. |
| `users.php`  | Portal SPA — Role-aware dashboards for Invigilators/HODs/Committee.    |
| `uers.php`   | Legacy typo file kept for backward compatibility (older bookmark).    |

All features, UI components, role-based access control (RBAC), CSRF protection, and audit logging have been retained exactly as in the original.

---

## 🚀 Deploy on Render + Neon (Free Plan)

This walkthrough provisions the entire system in under 10 minutes using free-tier services.

### Step 1 — Create a Neon PostgreSQL Database

1. Sign up at **https://neon.tech** (free, no credit card required).
2. Click **New Project** → name it `fud-oirmf`, pick the closest region.
3. Once provisioned, copy the **Connection string** from the dashboard. It looks like:
   ```
   postgres://dbuser:xxxxxxxx@ep-aaa-bbb.us-east-2.aws.neon.tech/neondb?sslmode=require
   ```
   Save this — you'll paste it into Render in Step 4.

> **Free-tier notes:** Neon auto-suspends after 5 days of inactivity. The first request after suspension wakes it in ~1 second. 0.5 GB storage is plenty for this app.

### Step 2 — Push the Code to GitHub

1. Unzip the refactored project on your machine.
2. Create a new GitHub repo (e.g. `fud-oirmf`).
3. Push the entire contents of the zip:
   ```bash
   cd FUD-OIRMF-Render-Neon
   git init
   git add .
   git commit -m "Refactored for Render + Neon PostgreSQL"
   git branch -M main
   git remote add origin https://github.com/USERNAME/fud-oirmf.git
   git push -u origin main
   ```

### Step 3 — Create the Render Web Service

1. Sign up at **https://render.com** (free, no credit card required).
2. Click **New +** → **Web Service**.
3. Connect your GitHub account and select the `fud-oirmf` repo.
4. Configure:
   - **Name:** `fud-oirmf`
   - **Region:** same region as your Neon project (lowest latency)
   - **Runtime:** **Docker** (Render auto-detects `Dockerfile`)
   - **Instance Type:** **Free** (512 MB RAM, sleeps after 15 min inactivity)
5. Click **Advanced** → **Add Environment Variable**:
   - **Key:** `DATABASE_URL`
   - **Value:** the Neon connection string from Step 1
6. Click **Create Web Service**.

Render will build the Docker image (PHP 8.2 + Apache + pdo_pgsql) and deploy. First build takes ~3 minutes. Subsequent builds take ~30 seconds thanks to layer caching.

### Step 4 — First-Run Auto-Migration

On the very first API request, `api.php` automatically:
1. Connects to Neon via `DATABASE_URL`.
2. Creates **all 14 PostgreSQL tables** (faculties, departments, courses, users, incidents, incident_evidence, cases, case_logs, hearings, sanctions, notifications, csrf_tokens, sessions, plus indexes + update triggers).
3. Seeds the demo dataset (2 faculties, 4 departments, 6 courses, 5 default users).

To trigger migration, simply open your Render URL in a browser:
```
https://fud-oirmf.onrender.com/
```

You should see the FUD OIRMF landing page. Click **Staff Portal** and log in.

### Step 5 — Login with Default Seed Credentials

| Role                | Email                     | Password      |
|---------------------|---------------------------|---------------|
| System Administrator | `admin@fud.edu.ng`        | `Admin@1234`  |
| Exam Officer         | `officer@fud.edu.ng`      | `Officer@1234`|
| Invigilator          | `invigilator@fud.edu.ng`  | `Invigi@1234` |
| HOD / Dean           | `hod@fud.edu.ng`          | `Hod@12345`   |
| Committee Member     | `committee@fud.edu.ng`    | `Commit@1234` |

> 🔐 **Important:** After verifying the system works, change these passwords via the Profile screen, or replace the seed block in `api.php` with your own users before deploying.

---

## 🔒 Security Features (Preserved)

- **CSRF Protection** — Cryptographically secure, session-bound tokens required for all state-changing requests. Tokens stored in `csrf_tokens` table, expire after 2 hours, garbage-collected automatically.
- **RBAC** — Strict server-side role-based access control. Every endpoint enforces role allow-lists via `requireRole()`.
- **SQL Injection Prevention** — 100% PDO prepared statements (PostgreSQL).
- **Password Security** — Cost-factor 12 bcrypt hashing for all personnel.
- **Immutable Audit Trail** — Every case stage transition, note, hearing, and resolution is logged in `case_logs` with actor + timestamp.
- **HTTPS-Only Cookies** — Apache forces HTTPS via Render's load balancer; PHP cookies marked HttpOnly + SameSite=Lax.

---

## 🔄 What Changed vs the Original MySQL Version

The refactor preserves every endpoint, every workflow, and every UI pixel. The only changes are in the storage layer:

| Concern                | MySQL (original)                                | PostgreSQL (refactored)                       |
|------------------------|-------------------------------------------------|-----------------------------------------------|
| Connection string      | `mysql:host=...` + manual `CREATE DATABASE`     | `pgsql:host=...;sslmode=require` (Neon URL)   |
| Auto-increment         | `INT UNSIGNED AUTO_INCREMENT`                   | `SERIAL` (Postgres native)                    |
| Boolean                | `TINYINT(1)`                                    | `BOOLEAN` (TRUE/FALSE) — cast to int for UI  |
| Enumerations           | `ENUM('a','b','c')`                             | `VARCHAR(20) CHECK (val IN ('a','b','c'))`   |
| Auto-update timestamp  | `ON UPDATE CURRENT_TIMESTAMP`                   | BEFORE UPDATE trigger (`touch_updated_at`)    |
| `lastInsertId()`       | Works with no args                              | `lastInsertId('table_id_seq')` (sequence)     |
| Date arithmetic        | `DATE_ADD(NOW(), INTERVAL 2 HOUR)`              | `NOW() + INTERVAL '2 hours'`                  |
| Month/year filtering   | `MONTH(x)=MONTH(NOW())`                         | `DATE_TRUNC('month', x) = DATE_TRUNC('month', NOW())` |
| Monthly formatting     | `DATE_FORMAT(x, '%b')`                          | `TO_CHAR(x, 'Mon')`                           |
| Sessions               | File-based (lost on Render restart)             | Stored in `sessions` table (survives restart) |
| Duplicate-key error    | SQLSTATE 23000 → HTTP 422                       | SQLSTATE 23505 → HTTP 422                     |

Frontend files (`index.php`, `admin.php`, `eo.php`, `users.php`, `uers.php`) are **byte-identical** to the original — no React code touched.

---

## 🛠 Local Development

If you'd like to run the refactored version locally before pushing to Render:

### Option A — Docker (Recommended)

```bash
cd FUD-OIRMF-Render-Neon
docker build -t fud-oirmf .
docker run -p 8080:80 \
  -e DATABASE_URL="postgres://user:pass@host:5432/dbname?sslmode=require" \
  fud-oirmf
```
Open http://localhost:8080/.

### Option B — Local PHP + PostgreSQL

1. Install PHP 8.2+ with `pdo_pgsql` extension and PostgreSQL 13+ (or use Neon directly).
2. From the project root:
   ```bash
   php -S localhost:8080
   ```
3. Set `DATABASE_URL` in your shell before starting the server:
   ```bash
   export DATABASE_URL="postgres://..."
   php -S localhost:8080
   ```

---

## 📁 Project Structure

```
FUD-OIRMF-Render-Neon/
├── api.php                # Backend (PostgreSQL, 14-table auto-migration)
├── index.php              # Public SPA (landing + login)
├── admin.php              # Admin SPA
├── eo.php                 # Exam Officer SPA
├── users.php              # Invigilator/HOD/Committee SPA
├── uers.php               # Legacy typo file (kept for backward compatibility)
├── uploads/               # Evidence file storage (created at runtime)
├── Dockerfile             # PHP 8.2 + Apache + pdo_pgsql image
├── apache-config.conf     # Apache vhost (CORS, headers, HTTPS trust)
├── php-render.ini         # PHP production ini overrides
├── render.yaml            # Render Blueprint for one-click deploy
├── .env.example           # Environment variable template
├── .gitignore
└── README.md              # This file
```

---

## 🩰 Free-Tier Behaviour Notes

- **Render free web services** sleep after 15 min of inactivity. First request after sleep takes ~30 seconds to spin up (cold start). Subsequent requests are instant.
- **Neon free databases** auto-suspend after 5 days of inactivity. First connection wakes it in ~1 second.
- **Sessions are stored in PostgreSQL**, so users stay logged in across Render restarts and sleeps. (File-based sessions would be lost every time the container restarts.)
- **Uploaded evidence files** are stored in the container's filesystem. On Render free tier, the filesystem is ephemeral — uploaded evidence is wiped on every deploy/sleep. For permanent evidence storage, upgrade to a Render disk (paid) or store evidence in S3/Cloudinary. The DB metadata for each uploaded file is preserved across restarts.

---

## 🆘 Troubleshooting

**"DB Error: connection refused"** — Check that `DATABASE_URL` is set in Render → Environment, that the value is the full `postgres://...` string from Neon, and that `?sslmode=require` is present (Neon rejects non-SSL connections).

**"SQLSTATE[08006] server closed the connection unexpectedly"** — Neon suspended due to inactivity. The next request will auto-wake it; refresh after a few seconds.

**First request is slow (~30 seconds)** — That's the Render free-tier cold start. After the first request, the container stays warm for 15 minutes of inactivity.

**Cannot log in / "Invalid CSRF Token"** — Clear browser cookies for the Render domain. The CSRF token is session-bound; if a stale session cookie from a previous deploy is in your browser, you'll get this error. Logging out and back in also fixes it.

**Page loads but React shows nothing** — Open browser devtools → Network. The `api.php?action=check_auth` call should return JSON. If it returns HTML (the PHP source), confirm Apache is serving PHP files (rebuild the Docker image).

---

© Federal University Dutse. Refactored for Render + Neon free-tier hosting.
