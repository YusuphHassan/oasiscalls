# Oasis Calls — Cloud Web Dashboard & Operational System API

Multi-tenant Call Analytics, Auto-Dialer CRM, Subscription Billing (`TZS` default / `KES` / `USD`), and External Operational System REST API & Webhooks portal for the **Oasis Calls** Android app.

## Features
- **Authentication & Multi-Tenant Security:** Sign Up (`/register`), Sign In (`/login`), bcrypt password hashing, `HttpOnly` sessions, CSRF protection, and Role-Based Team Users (`owner`, `admin`, `manager`, `viewer`).
- **13 Call Analytics Reports:** Today, Yesterday, and Last Week breakdowns (`Total Calls`, `Call Duration`, `Incoming`, `Incoming Duration`, `Outgoing`, `Outgoing Duration`, `Missed`, `Rejected`, `Never Attended`, `Not Pickup by Client`, `Unique Clients`, `Working Hours`, `Connected Calls`) + 24h Hourly Volume Chart & CSV Export.
- **Android Device Sync API:**
  - `GET  /api/v1/health`
  - `POST /api/v1/agent/pair`
  - `POST /api/v1/calls/batch-sync`
  - `GET  /api/v1/leads/assigned`
- **External Operational System REST API (`X-API-Key`):**
  - `GET  /api/v1/external/calls`
  - `GET  /api/v1/external/reports/summary`
  - `GET  /api/v1/external/agents`
  - `GET  /api/v1/external/leads` & `POST /api/v1/external/leads` & `PATCH /api/v1/external/leads/{id}`
  - `GET  /api/v1/external/export/csv`
  - Outbound HMAC-signed Webhooks (`call.synced`, `call.missed`, `lead.updated`).

## Default Admin Login (Auto-Seeded on First Run)
- **Email:** `admin@oasistech.co.tz`
- **Password:** `Password@123`
- **Default Android Pairing Code:** `123456`

## Option A: Deploy to Render / Railway (Docker)
1. Push this repository to GitHub.
2. Create a new Web Service on [Render.com](https://render.com) or [Railway.app](https://railway.app) connected to your GitHub repo.
3. Render automatically detects `Dockerfile` and `render.yaml` and starts the server on `$PORT`.

## Option B: Deploy to cPanel / Shared PHP Hosting
1. Upload these files to your subdomain directory (e.g., `calls.oasistech.co.tz`).
2. Point your subdomain's Document Root to `public/`.
3. Make sure the `database/` directory is writable (`chmod 775 database`).
