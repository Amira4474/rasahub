# RasaHub production environment (AWS EC2)

Everything for running RasaHub in production with Docker lives in this
directory. Run every `docker compose` command from here:

```
cd ~/rasahub/docker-aws
```

The local development environment is separate, in `../docker-local/`, and is
not affected by anything here.

> **Never run `docker compose down -v`, `docker volume rm`, `docker volume
> prune` or `docker system prune --volumes` on the server.** They delete the
> database volume: every tenant's sales, menus and staff. **Never run
> `php artisan migrate:fresh`, `migrate:reset`, `migrate:refresh` or
> `db:wipe` in production.**

Steps marked **⚠ Before production** need more configuration before real
customers use the server.

## Contents

1. [Architecture](#1-architecture)
2. [Files](#2-files)
3. [Environment variables](#3-environment-variables)
4. [Secrets](#4-secrets)
5. [First-time setup](#5-first-time-setup)
6. [Building images and validating the configuration](#6-building-images-and-validating-the-configuration)
7. [Starting and stopping](#7-starting-and-stopping)
8. [Logs](#8-logs)
9. [Memory and disk](#9-memory-and-disk)
10. [Backups and restores](#10-backups-and-restores)
11. [Deploying an update](#11-deploying-an-update)
12. [Migrations](#12-migrations)
13. [Tenant databases](#13-tenant-databases)
14. [Domain and HTTPS](#14-domain-and-https)
15. [Rolling back](#15-rolling-back)
16. [Changing database passwords](#16-changing-database-passwords)

---

## 1. Architecture

```
            internet
               │  :80  (later :443)
        ┌──────▼──────┐
        │     web     │  nginx 1.30.5: static files, /storage uploads
        └──────┬──────┘
   network     │ app:9000 (FastCGI)
   "edge"      │
        ┌──────▼──────┐
        │     app     │  PHP 8.5.11 FPM + Laravel, user "rasahub"
        └──────┬──────┘
   network     │ mysql:3306
   "db"        │  (internal: no internet access)
        ┌──────▼──────┐
        │    mysql    │  MySQL 9.7.2: central DB + one DB per tenant
        └─────────────┘
```

| Service | Image | Published ports | Runs as |
|---|---|---|---|
| `web` | `rasahub-web:<tag>`, built from `nginx:1.30.5-alpine` | `80` (later `443`) | Nginx master as root, workers as `nginx`; all other capabilities dropped |
| `app` | `rasahub-app:<tag>`, built from `php:8.5.11-fpm-trixie` | none | `rasahub` (uid 1000), no capabilities |
| `mysql` | `mysql:9.7.2` | none | `mysql` |

**The images contain the application.** Unlike `docker-local/`, nothing is
bind-mounted from the checkout at runtime except small configuration files.
One multi-stage `Dockerfile` builds both images:

1. `base`: PHP with the same extensions as development (`pdo_mysql intl
   bcmath zip gd exif pcntl`, plus OPcache, built into PHP 8.5).
2. `vendor`: `composer install --no-dev`, then `composer dump-autoload`,
   whose scripts publish Filament's assets into `public/`.
3. `assets`: `npm ci && npm run build` on Node 24.21.0, producing
   `public/build/`. Vite never runs as a service.
4. `app`: code, `vendor/` and `public/build/`. Owned by root and read-only to
   `rasahub`, apart from `storage/` and `bootstrap/cache/`.
5. `web`: Nginx plus a copy of `public/` (the same path as in `app`, which
   the FastCGI script path relies on).

When the `app` container starts, `php/entrypoint.sh` refuses to start without
`APP_KEY`, runs `php artisan optimize` (config, route, event and view caches
built from the live environment), then starts PHP-FPM. **It never migrates,
seeds or creates users.**

### What is deliberately not here

The application was checked for each of these, and none is needed today:

| Service | Why not |
|---|---|
| Queue worker | No job is queued anywhere in the code. `QUEUE_CONNECTION=sync` makes anything queued in future run immediately rather than wait for a worker that doesn't exist. |
| Scheduler | `routes/console.php` schedules nothing. Print jobs offered again after two minutes are handled when the gateway asks. |
| Redis | Sessions and the cache use MySQL (`SESSION_DRIVER=database`, `CACHE_STORE=database`), as in development. |
| Print gateway | It runs **at each branch**, on the same network as the thermal printers, and pulls jobs from `https://<server>/api/gateway/v1`. See `../gateway/README.md`. It must not run on EC2. |
| Vite | Assets are built once into the image. |
| Mail | RasaHub sends no mail yet (`MAIL_MAILER=log`). |

### Data that lives outside the images

| Volume | Mounted at | Holds |
|---|---|---|
| `rasahub-prod_mysql_data` | mysql `/var/lib/mysql` | Central database and every tenant database |
| `rasahub-prod_public_uploads` | app `storage/app/public` (read-write), web the same path (read-only) | Product photos, logos, QR banners and payment QR images |
| `rasahub-prod_app_storage` | app `storage/` | Laravel logs, framework caches, the maintenance-mode flag, Livewire's temporary uploads |

All three survive `docker compose down`, rebuilds and deployments.

## 2. Files

```
docker-aws/
├── compose.yml                          services, networks, volumes
├── Dockerfile                           builds the app and web images
├── Dockerfile.dockerignore              what the build may not see (.env, .git, vendor/, …)
├── .env.example                         template for .env: image tag, MySQL credentials, ports
├── app.env.example                      template for app.env: Laravel settings
├── .gitignore                           keeps .env, app.env, backups/ out of git
├── php/
│   ├── php.ini                          production PHP and OPcache settings (baked into the image)
│   ├── php-fpm.conf                     PHP-FPM worker pool for 2 GB RAM (baked into the image)
│   └── entrypoint.sh                    builds Laravel's caches, then starts PHP-FPM
├── nginx/
│   ├── templates/default.conf.template  the live HTTP site (mounted read-only)
│   └── https.conf.template.example      the HTTPS site, for later
├── mysql/
│   ├── conf.d/rasahub.cnf               MySQL memory and binary-log settings (mounted read-only)
│   └── init/01-tenant-databases.sh      first initialisation only: lets the app create tenant databases
├── scripts/backup.sh                    backs up all RasaHub databases and uploads
└── certbot/                             Let's Encrypt challenge files (written by certbot on the host)
```

A change to `php/` or the `Dockerfile` needs a rebuild. A change to `nginx/`
or `mysql/conf.d/` needs only a restart of that service. A change to
`mysql/init/` has **no effect** on an existing database (section 13).

## 3. Environment variables

There are two files, so that the MySQL root password never reaches the
application container:

| File | Read by | Contains |
|---|---|---|
| `.env` | Docker Compose itself | `IMAGE_TAG`, `HTTP_PORT`, `NGINX_SERVER_NAME`, `NGINX_CERT_NAME`, `MYSQL_DATABASE`, `MYSQL_USER`, `MYSQL_PASSWORD`, `MYSQL_ROOT_PASSWORD`, memory limits |
| `app.env` | the `app` container | `APP_*`, logging, sessions, cache, queue, mail, tenancy settings |

`compose.yml` passes `DB_HOST=mysql`, `DB_DATABASE`, `DB_USERNAME` and
`DB_PASSWORD` to `app` from `.env`. The database password is written in one
place only. Each variable is explained in the example files.

Settings that differ from development:

| Setting | Production | Why |
|---|---|---|
| `APP_ENV` | `production` | |
| `APP_DEBUG` | `false` | Never `true`: it shows stack traces and settings to visitors |
| `LOG_STACK` / `LOG_LEVEL` | `daily` / `warning` | Daily files kept 14 days |
| `QUEUE_CONNECTION` | `sync` | See "What is deliberately not here" |
| `SESSION_SECURE_COOKIE` | `false`, then `true` with HTTPS | |
| No testing database | | Tests never run against production |

## 4. Secrets

- `.env` and `app.env` exist only on the server. They are git-ignored, and
  excluded from the image build by `Dockerfile.dockerignore`. Keep them
  `chmod 600`.
- Generate passwords with `openssl rand -hex 24`. Hex avoids `$`, which
  Compose would treat as a variable.
- **Never** reuse a password or key from a development `.env`.
- Keep an offline copy of `APP_KEY` and the MySQL passwords in a password
  manager. A restored backup is useless without the matching `APP_KEY`
  (encrypted fields and sessions depend on it).
- Docker images contain no secrets: settings arrive only when a container
  starts. Laravel's config cache in `bootstrap/cache/config.php` *does* hold
  them, inside the running container only.
- **⚠ Before production:** consider moving secrets to AWS SSM Parameter
  Store or Secrets Manager and writing `app.env` from there at deploy time.

### Application key

Generate it once, at first setup, after building the images:

```
docker compose run --rm --no-deps app php artisan key:generate --show
```

Or without the image:

```
echo "base64:$(openssl rand -base64 32)"
```

Put the output in `app.env` as `APP_KEY=base64:...`. **Never change it
afterwards** (see `APP_PREVIOUS_KEYS` in Laravel's documentation if it ever
has to be rotated).

## 5. First-time setup

### 5.1 Server (once)

1. EC2: Ubuntu 24.04 LTS, 2 vCPU, 2 GB, 20 GB gp3. x86 (t3.small) or ARM
   (t4g.small) both work; the images are built on the server for its own
   architecture.
2. **Security group:** allow `80/tcp` from anywhere, later `443/tcp`. Allow
   `22/tcp` from your own IP only, or use SSM Session Manager and leave 22
   closed. **Never open 3306 or 9000.**
3. Install Docker Engine and the Compose plugin from Docker's official apt
   repository (https://docs.docker.com/engine/install/ubuntu/), then
   `sudo usermod -aG docker ubuntu` and sign in again.
4. **Add a 2 GB swap file.** It protects against out-of-memory kills during
   image builds and peaks:
   ```
   sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile
   sudo mkswap /swapfile && sudo swapon /swapfile
   echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
   echo 'vm.swappiness=10' | sudo tee /etc/sysctl.d/99-swappiness.conf && sudo sysctl --system
   ```
5. Clone the repository (a deploy key with read-only access is enough):
   ```
   git clone <repository-url> ~/rasahub
   ```

### 5.2 Configuration

```
cd ~/rasahub/docker-aws
cp .env.example .env && chmod 600 .env
cp app.env.example app.env && chmod 600 app.env
```

- In `.env`, set `IMAGE_TAG` (for example `v0.7.0-$(git rev-parse --short HEAD)`),
  `MYSQL_PASSWORD` and `MYSQL_ROOT_PASSWORD`.
- In `app.env`, set `APP_URL` to `http://<the server's public IP>`. Use an
  Elastic IP so the address does not change when the instance restarts.

### 5.3 Build and start

```
docker compose config --quiet          # validate; prints nothing when all is well
docker compose build                   # several minutes on a small instance
docker compose run --rm --no-deps app php artisan key:generate --show
#   → put the key in app.env as APP_KEY
docker compose up -d mysql
docker compose ps                      # wait until mysql shows "healthy"
```

On its first start MySQL creates the central database and the application
user, then runs `mysql/init/01-tenant-databases.sh`. Check the grant:

```
docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SHOW GRANTS FOR \"$MYSQL_USER\"@\"%\""'
```

It must list `` GRANT ALL PRIVILEGES ON `rasahub\_%`.* ``.

```
docker compose up -d                   # app and web
docker compose ps                      # all three "healthy"
```

### 5.4 First-time database setup (once, by hand)

These run **only on the very first deployment** to an empty database. Each
is a deliberate, manual step: nothing does them automatically.

```
docker compose exec app php artisan migrate --force
docker compose exec app php artisan db:seed --class=RolesAndPermissionsSeeder --force
docker compose exec app php artisan app:create-super-admin
```

1. Builds the central database.
2. Creates the roles and permissions RasaHub needs. These are reference data
   from `App\Enums\Role` and `App\Enums\Permission`, not demo data, and no
   users are created.
3. Asks for the first platform administrator's details interactively. Use a
   strong, unique password.

Tenants (and their databases) are then created from the platform panel at
`/platform`, as in development.

Open `http://<server IP>/`. **⚠ Before production:** this is plain HTTP.
Passwords and the print gateway's keys cross the internet unencrypted until
section 14 is done. Do not onboard real tenants or branch gateways before
then.

## 6. Building images and validating the configuration

```
docker compose config --quiet          # syntax, variables, required values
docker compose config                  # the fully resolved configuration (shows secrets: do not share)
docker compose build                   # build app and web for IMAGE_TAG
docker compose build --no-cache        # rebuild from scratch
docker image ls 'rasahub-*'            # built images and their tags
```

The build needs internet access: Composer, npm, and the font plugin in
`vite.config.js` download what they need.

## 7. Starting and stopping

```
docker compose up -d                   # start, or apply changes to compose.yml / .env / app.env
docker compose ps                      # status and health
docker compose restart web             # after editing nginx/templates/
docker compose restart mysql           # after editing mysql/conf.d/
docker compose stop                    # stop everything, keep containers
docker compose down                    # stop and remove containers; volumes and data are kept
```

All services have `restart: unless-stopped`, so they come back after a
reboot once Docker starts.

Maintenance mode (shows a 503 page to everyone; the flag is kept in the
`app_storage` volume, so it survives container replacement):

```
docker compose exec app php artisan down
docker compose exec app php artisan up
```

Running other artisan commands:

```
docker compose exec app php artisan about
docker compose exec app php artisan tinker          # careful: this is live data
```

## 8. Logs

```
docker compose logs -f                 # all services
docker compose logs -f web             # Nginx access and error log
docker compose logs -f app             # PHP-FPM, startup (optimize) output
docker compose logs --since 1h mysql
docker compose exec app sh -c 'tail -n 100 storage/logs/laravel-$(date -u +%F).log'   # Laravel errors
docker compose exec app ls -l storage/logs
```

Container logs are rotated by Docker (5 × 10 MB per service). Laravel writes
one file per day to `storage/logs/` in the `app_storage` volume and keeps 14
days.

**⚠ Before production:** consider shipping logs to CloudWatch Logs (the
`awslogs` logging driver) and adding an uptime check on `http://<server>/up`.

## 9. Memory and disk

### Memory budget (2 GB instance)

| Part | Typical | Busy | Limit |
|---|---|---|---|
| Ubuntu, Docker daemon, SSM agent | ~300 MB | ~350 MB | |
| MySQL (256 MB buffer pool, 50 connections, no performance_schema) | ~400 MB | ~550 MB | `MYSQL_MEM_LIMIT=768m` |
| PHP-FPM (2–10 workers at ~40–90 MB, 128 MB OPcache) | ~250 MB | ~900 MB | `APP_MEM_LIMIT=1g` |
| Nginx | ~10 MB | ~20 MB | `WEB_MEM_LIMIT=128m` |
| **Total** | **~1 GB** | **~1.8 GB** | plus 2 GB swap |

These figures are estimates for this kind of Laravel and Filament app.
Measure the real numbers after go-live and adjust:

```
docker stats --no-stream               # memory per container
free -m                                # whole server; watch "available" and swap "used"
ps -eo rss,args | grep '[p]hp-fpm'     # on the host: memory (KB) of the PHP-FPM master and each worker
```

- If `available` memory stays under ~200 MB, or swap use keeps growing, lower
  `pm.max_children` in `php/php-fpm.conf`, or move to a 4 GB instance.
- With more RAM, raise `innodb_buffer_pool_size` first, then
  `pm.max_children` (≈ spare RAM ÷ measured worker size).
- A container that hits its limit gets a process killed (`docker compose ps`
  shows restarts; `dmesg | grep -i oom` on the host). Raise the limit in
  `.env` rather than removing it.

### Disk (20 GB)

```
df -h /                                # whole disk
docker system df                       # images, containers, volumes
docker system df -v | grep rasahub-prod   # size of each volume
du -sh ~/rasahub/docker-aws/backups
```

Old images take the most space. Remove those of releases you no longer
want to roll back to, **by tag**:

```
docker image rm rasahub-app:<old-tag> rasahub-web:<old-tag>
docker image prune                     # dangling (untagged) layers only; never add --volumes
docker builder prune                   # build cache
```

MySQL keeps three days of binary logs (`binlog_expire_logs_seconds`). Keep
local backups pruned (section 10).

## 10. Backups and restores

### Backing up

```
./scripts/backup.sh
```

It writes two files into `docker-aws/backups/` (git-ignored, `chmod 700`):

- `mysql-<UTC time>.sql.gz`: a consistent `mysqldump` of the central
  database and every tenant database, read from the server at that moment,
  so new tenants are always included;
- `storage-app-<UTC time>.tar.gz`: `storage/app`, the uploaded images.

It reads only, and can run while RasaHub is in use.

**⚠ Before production:**

1. Schedule it, for example daily at 03:00 Malaysia time (19:00 UTC) with
   `crontab -e`:
   ```
   0 19 * * * cd /home/ubuntu/rasahub/docker-aws && ./scripts/backup.sh >> backups/backup.log 2>&1
   ```
2. Copy backups off the server, for example to an S3 bucket with versioning
   and a lifecycle rule, using an instance role, not access keys:
   `aws s3 sync backups/ s3://<bucket>/rasahub/`.
3. Prune local copies, for example older than 7 days:
   `find backups -name '*.gz' -mtime +7 -delete`.
4. Also enable EBS snapshots of the volume (AWS Data Lifecycle Manager).
5. **Test a restore**, on a separate instance, before you need one.

### Restoring

A restore overwrites live data. Only do it deliberately, and take a fresh
backup first so it can be undone.

```
./scripts/backup.sh                                  # safety copy of the current state
docker compose exec app php artisan down

# Databases: the dump recreates each database it contains and replaces its tables.
gunzip -c backups/mysql-<time>.sql.gz \
  | docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD"'

# Uploads: unpacks over storage/app (files not in the backup are kept).
docker compose exec -T app tar -xzf - -C /var/www/html/storage < backups/storage-app-<time>.tar.gz

docker compose exec app php artisan optimize:clear
docker compose restart app
docker compose exec app php artisan up
```

Tenant databases created *after* the backup are not removed by a restore. The
central database no longer knows them, so they must be checked and dropped by
hand. The `APP_KEY` must be the one in use when the backup was taken.

## 11. Deploying an update

Expect a short interruption (seconds) while containers are replaced.

```
cd ~/rasahub/docker-aws

# 1. Back up first, always.
./scripts/backup.sh

# 2. Get the new code. Note the current commit and IMAGE_TAG for a rollback.
git -C .. rev-parse --short HEAD
grep IMAGE_TAG .env
git -C .. fetch
git -C .. checkout <release tag or commit>        # or: git -C .. pull --ff-only

# 3. Read what changed in the deployment files and environment templates.
git -C .. diff <previous commit> -- docker-aws/ ../.env.example

# 4. Set a NEW IMAGE_TAG in .env (for example v0.8.0-1a2b3c4), then build.
#    The site keeps running on the old images during the build.
docker compose build

# 5. Maintenance mode, switch to the new images, migrate.
docker compose exec app php artisan down
docker compose up -d
docker compose exec app php artisan migrate --force          # central database
docker compose exec app php artisan tenants:migrate          # every tenant database
docker compose exec app php artisan db:seed --class=RolesAndPermissionsSeeder --force   # only if the release changes roles or permissions
docker compose exec app php artisan up

# 6. Check.
docker compose ps
docker compose logs --since 10m app web
curl -sS -o /dev/null -w '%{http_code}\n' http://localhost/up   # 200 (301 once HTTPS is on: use https://<domain>/up)
```

Sign in to `/platform`, `/admin` and `/pos` and check something real.

Notes:

- The new container starts in maintenance mode, because the flag is in the
  `app_storage` volume. The entrypoint's `optimize` rebuilds every cache from
  the new code.
- Building on the 2 GB server works with the swap file but uses CPU and
  memory. **Later:** build in CI (GitHub Actions), push to Amazon ECR, and
  only `docker compose pull && docker compose up -d` on the server.

## 12. Migrations

- `php artisan migrate --force` migrates the **central** database only.
  `--force` is required because `APP_ENV=production`; Laravel otherwise asks
  for confirmation.
- Tenant databases are migrated separately (section 13).
- Always back up first, and use maintenance mode for migrations that change
  existing tables.
- Preview without changing anything:
  ```
  docker compose exec app php artisan migrate:status
  docker compose exec app php artisan migrate --pretend --force
  ```
- **Never** `migrate:fresh`, `migrate:reset`, `migrate:refresh` or `db:wipe`.
  On top of destroying the central data, `migrate:fresh` leaves every tenant
  database behind, orphaned.
- `migrate:rollback` undoes central migrations only, and only if their
  `down()` methods are correct; there is no tenant rollback command. A
  restore from the pre-deployment backup is the reliable way back (section 15).

## 13. Tenant databases

RasaHub's multi-tenancy is its own code, not a package (`App\Tenancy`,
`config/tenancy.php`):

- The **central** database (`rasahub`) holds businesses, users, roles,
  subscriptions, invitations and the audit log.
- Each tenant has its **own database**, `rasahub_<acronym in lower case>`
  (for example `rasahub_dc`), holding its branches, terminals, menu, orders
  and payments.
- `App\Tenancy\TenantDatabase` **creates** a tenant's database
  (`CREATE DATABASE`) and runs the tenant migrations in
  `database/migrations/tenant/` when the tenant is created, from the platform
  panel or by registration. It refuses to reuse a database that already
  exists.

That is why the application user needs `ALL PRIVILEGES ON rasahub\_%.*`,
granted by `mysql/init/01-tenant-databases.sh`. That is full rights on
databases whose names start with `rasahub_`, and no global or `GRANT`
rights. It cannot touch MySQL's own databases.

### First initialisation vs. later deployments

| | First initialisation | Every later deployment |
|---|---|---|
| When | `mysql_data` volume is empty | Volume already exists |
| Central DB and app user | created by the MySQL image from `.env` | untouched |
| `mysql/init/` scripts | run once | **never run** |
| Central migrations | `migrate --force` by hand (5.4) | `migrate --force` by hand (11) |
| Roles and permissions | seeder by hand (5.4) | seeder by hand, when changed |
| Tenant databases | none yet | `tenants:migrate` by hand (11) |

If the grant ever has to be (re)applied to an existing database, for example
after changing `MYSQL_USER`:

```
docker compose exec mysql sh /docker-entrypoint-initdb.d/01-tenant-databases.sh
```

### Commands

```
docker compose exec app php artisan tenants:migrate          # all tenants
docker compose exec app php artisan tenants:migrate DC       # one tenant, by acronym
docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SHOW DATABASES LIKE \"rasahub%\""'
```

The platform panel also shows pending tenant migrations (Platform →
Migrations).

`tenants:migrate` reports "No tenant found" and fails until the first tenant
exists. That is expected on a fresh server.

## 14. Domain and HTTPS

**⚠ Before production.** Until this is done the site is plain HTTP.

1. Point the domain's DNS `A` record at the Elastic IP, and check it with
   `dig +short rasahub.example.com`.
2. In `.env`: `NGINX_SERVER_NAME=rasahub.example.com` (several names separated
   by spaces), then `docker compose up -d web`. The HTTP site already serves
   `/.well-known/acme-challenge/` from `docker-aws/certbot/`.
3. Install certbot on the host and get a certificate:
   ```
   sudo snap install --classic certbot
   sudo certbot certonly --webroot -w /home/ubuntu/rasahub/docker-aws/certbot -d rasahub.example.com
   ```
4. In `.env`: `NGINX_CERT_NAME=rasahub.example.com` (the folder under
   `/etc/letsencrypt/live/`).
5. Switch Nginx to the HTTPS site:
   ```
   cp nginx/https.conf.template.example nginx/templates/default.conf.template
   ```
   In `compose.yml`, uncomment the `443:443` port and the `/etc/letsencrypt`
   mount of `web`. Open `443/tcp` in the security group.
6. In `app.env`: `APP_URL=https://rasahub.example.com` and
   `SESSION_SECURE_COOKIE=true`.
7. `docker compose up -d`, then check `https://rasahub.example.com/up`.
8. Reload Nginx after each renewal:
   ```
   echo 'docker compose -f /home/ubuntu/rasahub/docker-aws/compose.yml exec -T web nginx -s reload' \
     | sudo tee /etc/letsencrypt/renewal-hooks/deploy/reload-rasahub.sh
   sudo chmod +x /etc/letsencrypt/renewal-hooks/deploy/reload-rasahub.sh
   sudo certbot renew --dry-run
   ```
9. Once HTTPS works reliably, consider enabling the HSTS header in the
   template.
10. Point each branch's print gateway at `https://rasahub.example.com`.

TLS ends in this Nginx, which tells PHP the request was HTTPS, so Laravel
needs no proxy settings. **If a load balancer or CloudFront is put in front
later**, Laravel must be told to trust it (`trustProxies` in
`bootstrap/app.php`), a change to the application itself.

Steps 5 and 9 change committed files (`nginx/templates/`, `compose.yml`).
Commit them once they work, so the repository matches the server.

## 15. Rolling back

Images are kept per `IMAGE_TAG`, so the previous release is still on the
server.

**The release had no migrations, or only backward-compatible ones:**

```
# Set IMAGE_TAG in .env back to the previous tag.
docker compose up -d                    # switches back to the old images, no build
git -C .. checkout <previous commit>    # keep the checkout in step with what runs
```

**The release ran migrations the old code cannot work with:**

```
docker compose exec app php artisan down
# Set IMAGE_TAG in .env back to the previous tag.
docker compose up -d
# Restore the backup taken at step 1 of the deployment (section 10, "Restoring").
docker compose exec app php artisan up
git -C .. checkout <previous commit>
```

Restoring discards everything recorded since that backup (sales included), so
roll back quickly or not at all. When unsure, prefer fixing forward with a
new release. Keep migrations backward-compatible where possible (add columns
before removing old ones in a later release), so the first, simple path is
usually enough.

## 16. Changing database passwords

`MYSQL_PASSWORD` and `MYSQL_ROOT_PASSWORD` in `.env` are read only when the
database is first initialised. To change the application user's password
later:

```
docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "ALTER USER \"$MYSQL_USER\"@\"%\" IDENTIFIED BY \"<new password>\""'
# then set MYSQL_PASSWORD=<new password> in .env
docker compose up -d app
```

For root, the same with `ALTER USER "root"@"localhost"`, then update
`MYSQL_ROOT_PASSWORD` in `.env`. The scripts and healthchecks read it from
there.
