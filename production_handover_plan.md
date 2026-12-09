# Production Handover Plan: Institute Management System (IMS)

This document serves as the operational handover plan for deploying the **Institute Management System (IMS)** in a high-availability, secure, and production-grade environment.

---

## 🌐 1. System Architecture & Topology

The application is structured as a multi-service containerized environment optimized for security, performance, and monitoring.

```text
                            [ HTTPS / Port 443 ]
                                     │
                                     ▼
                          [ Host Nginx Web Proxy ]
                         (SSL Certificate Handler)
                                     │
            ┌────────────────────────┼────────────────────────┐
            │                        │                        │
    [ Host Port 8000 ]       [ Host Port 8080 ]       [ Host Port 6379 ]
            │                        │                        │
            ▼                        ▼                        ▼
     [ Docker Nginx ]        [ Docker FastAPI ]        [ Redis Container ]
  (Proxies to PHP-FPM:9000)   (ML analytics api)       (Cache & Job Queue)
            │                        │                        │
            └────────────┬───────────┴───────────┬────────────┘
                         │                       │
                         ▼                       ▼
                 [ Docker Queue ]        [ Docker MariaDB ]
                 (Queue Worker)         (DB Port 3306 Internal)
```

---

## 🔑 2. Production Environment Variable Configurations

### Laravel Backend (`.env` Configuration Checklist)
Ensure the following variables are configured in the production environment:

```env
# Core Application settings
APP_NAME="IMS Core"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ims.yourinstitution.edu
APP_KEY=base64:YOUR_SECRET_CRYPTOGRAPHIC_KEY_HERE

# Database configuration
DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=ims_db
DB_USERNAME=ims_admin
DB_PASSWORD=YOUR_STRONG_PRODUCTION_DB_PASSWORD

# Cache & Queues (Redis)
CACHE_STORE=redis
SESSION_DRIVER=database
QUEUE_CONNECTION=redis
REDIS_HOST=redis
REDIS_PORT=6379

# Keycloak Single Sign-On (SSO) settings
KEYCLOAK_CLIENT_ID=ims-portal-client
KEYCLOAK_CLIENT_SECRET=YOUR_KEYCLOAK_CLIENT_SECRET_KEY
KEYCLOAK_REDIRECT_URI=https://ims.yourinstitution.edu/auth/sso/callback
KEYCLOAK_BASE_URL=https://keycloak.yourinstitution.edu
KEYCLOAK_REALM=ims-realm
KEYCLOAK_ALLOWED_REDIRECT_URIS=https://ims.yourinstitution.edu/auth/sso/callback
KEYCLOAK_ALLOWED_POST_LOGIN_REDIRECTS=/dashboard,/profile
KEYCLOAK_JWKS_CACHE_TTL=3600
KEYCLOAK_ALLOW_MOCK=false

# Stripe Checkout Payment settings
STRIPE_SECRET=sk_live_YOUR_STRIPE_SECRET_KEY
STRIPE_WEBHOOK_SECRET=whsec_YOUR_STRIPE_WEBHOOK_SECRET_SIGNATURE
STRIPE_CURRENCY=usd
ALLOW_SANDBOX_PAYMENTS=false

# Internal Analytics Microservice settings
ANALYTICS_BASE_URL=http://analytics:8080
ANALYTICS_API_KEY=YOUR_STRONG_RANDOM_INTERNAL_API_KEY
ALLOWED_ORIGINS=https://ims.yourinstitution.edu
```

---

## 🚀 3. Step-by-Step Deployment Guide

### Step 3.1: Environment Setup
1. Update system packages and install Docker dependencies:
   ```bash
   sudo apt update && sudo apt upgrade -y
   sudo apt install -y docker.io docker-compose-v2 git certbot python3-certbot-nginx
   sudo systemctl enable --now docker
   ```
2. Clone the repository into `/var/www/ims`:
   ```bash
   git clone https://github.com/SadeepSachintha/Institute-Management-System.git /var/www/ims
   cd /var/www/ims
   ```

### Step 3.2: Build and Run Containerized Services
1. Build the Laravel app, Nginx proxy, Redis, queue worker, and Python analytics images:
   ```bash
   docker compose -f docker-compose.yml up -d --build
   ```
2. Run database migrations:
   ```bash
   docker compose exec app php artisan migrate --force
   ```
3. Seed baseline system settings and roles:
   ```bash
   docker compose exec app php artisan db:seed --class=RolesAndPermissionsSeeder
   ```
4. Optimize Laravel routing and configurations cache:
   ```bash
   docker compose exec app php artisan config:cache
   ```

### Step 3.3: Frontend Compilation
Compile React Single-Page Application assets for optimized browser delivery:
```bash
npm install
npm run build
```

---

## 🛠️ 4. Subsystem Integrations Setup

### 🔐 4.1: Keycloak OIDC SSO & Role-Based Access Control
1. **Keycloak Client Creation:**
   * Create a new OpenID Connect client named `ims-portal-client` in the realm with `openid`, `profile`, and `email` scopes enabled.
   * Set **Valid Redirect URIs** to `https://ims.yourinstitution.edu/auth/sso/callback` and add the exact same URI to `KEYCLOAK_ALLOWED_REDIRECT_URIS`.
   * Set **Access Type** to *confidential* and copy the generated Client Secret to `KEYCLOAK_CLIENT_SECRET`.
   * Ensure Keycloak enforces email verification (`email_verified: true`), as IMS rejects unverified OIDC emails to prevent account takeover.
   * Keep `KEYCLOAK_ALLOW_MOCK=false` in production (the `/auth/sso/mock` endpoint returns `403` outside `local`/`testing`).
   * IMS validates OIDC `state` and `nonce` as single-use session values and verifies `id_token` JWT signatures against Keycloak's JWKS endpoint (`/protocol/openid-connect/certs`), enforcing asymmetric algorithms (`RS*`/`ES*`/`PS256`), `iss`, `aud`/`azp`, `exp`, and `nonce`.
2. **RBAC & Ownership Enforcement:**
   * All `/api/*` routes are enforced via `EnsureUserHasRole` (`role` middleware) plus per-record ownership checks in controllers (`admin`, `faculty`, `student`, `parent`).
   * Run database migrations (including `stripe_webhook_events` and Spatie permission tables) before serving traffic.

### ⚡ 4.2: Asynchronous Queue Workers & Supervisor
In containerized environments, the `queue` service runs `php artisan queue:work --tries=3` inside a loop. If using bare-metal setups, deploy a Supervisor config `/etc/supervisor/conf.d/ims-queue.conf`:
```ini
[program:ims-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/ims/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/www/ims/storage/logs/queue.log
stopwaitsecs=3600
```

### 💳 4.3: Stripe Checkout Webhooks
1. Configure `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`, and `STRIPE_CURRENCY` in the environment, and ensure `ALLOW_SANDBOX_PAYMENTS=false`.
2. Register the endpoint URL `https://ims.yourinstitution.edu/stripe/webhook` in the Stripe Developers Dashboard.
3. Subscribe to `checkout.session.completed` and `payment_intent.succeeded` events.
4. Copy the webhook signing secret (`whsec_...`) to `STRIPE_WEBHOOK_SECRET`. Unsigned or tampered webhook requests are rejected with HTTP `400` (fail-closed), and processed `event_id` / `payment_intent_id` records are persisted in `stripe_webhook_events` to guarantee idempotency against replays.

---

## 📈 5. Monitoring & Observability

### OpenTelemetry JSON Tracing
The application monitors request durations, queries count, and memory footprint using the structured logging middleware (logging `$request->url()` without query strings so OAuth codes/tokens are never written to logs).

* **Log Location:** `storage/logs/telemetry.log`
* **Audit Format:**
  ```json
  {
    "timestamp": "2026-07-16T15:17:30+00:00",
    "trace_id": "90ea959...",
    "span_id": "a90dfb2...",
    "service_name": "ims-core-app",
    "http": {
      "method": "POST",
      "url": "https://ims.yourinstitution.edu/api/finance/stripe-checkout",
      "status_code": 200,
      "ip": "203.0.113.19"
    },
    "performance": {
      "duration_ms": 42.50,
      "memory_used_mb": 2.10,
      "db_queries_count": 3,
      "db_queries_time_ms": 1.25
    }
  }
  ```
To parse, aggregate, and ship these metrics to Prometheus/Grafana or Datadog, install a lightweight logging shipper (like **Filebeat** or **Fluent Bit**) targeting the `telemetry.log` file.

---

## 💾 6. Database Backups & Maintenance

Install a nightly backup script `/var/scripts/backup.sh` on the host:
```bash
#!/bin/bash
BACKUP_DIR="/var/backups/ims"
DATE=$(date +%Y-%m-%d_%H%M%S)
mkdir -p $BACKUP_DIR

# Backup SQL Database (using DB_PASSWORD from environment)
docker compose exec -T db mysqldump -u root -p"$DB_PASSWORD" ims_db > "$BACKUP_DIR/db_$DATE.sql"

# Backup Private Student Documents & Bank Slips (plus public assets)
tar -czf "$BACKUP_DIR/storage_private_$DATE.tar.gz" -C /var/www/ims/storage/app/private/ .
tar -czf "$BACKUP_DIR/storage_public_$DATE.tar.gz" -C /var/www/ims/storage/app/public/ .

# Retain only last 14 days of logs and backups
find $BACKUP_DIR -type f -mtime +14 -delete
```
Schedule the cronjob in crontab via `crontab -e`:
```text
0 2 * * * /bin/bash /var/scripts/backup.sh
```
This ensures complete database state replication and student document vaults protection every night at 2:00 AM.
