# RasaHub

**An F&B point of sale and restaurant management platform.** A single RasaHub
installation serves many restaurant businesses. Each business has its own
branches, POS terminals, staff, menu, tables and sales, and keeps them in a
MySQL database of its own.

PHP 8.5 · Laravel 13 · Filament 5 · Livewire 4 · MySQL 9.7 · Docker

![The RasaHub staff POS: menu tabs and products on the left, an open table order with service charge, SST and 5 sen rounding on the right](docs/images/staff-pos.png)

> **Status:** pre-1.0 (v0.7.0). It runs in a local Docker environment and has
> not been deployed or used by a real restaurant. See
> [Current development status](#current-development-status).

## Contents

- [Overview and objectives](#overview-and-objectives)
- [Screenshots](#screenshots)
- [Key features](#key-features)
- [Technology stack](#technology-stack)
- [System architecture](#system-architecture)
- [Database and multi-tenancy](#database-and-multi-tenancy)
- [Engineering highlights](#engineering-highlights)
- [Security and access control](#security-and-access-control)
- [Local development setup](#local-development-setup)
- [Testing](#testing)
- [Documentation](#documentation)
- [Current development status](#current-development-status)
- [Roadmap](#roadmap)

## Overview and objectives

RasaHub is built for Malaysian restaurants, cafés and kopitiams, from a
single counter to a group with several outlets. It is a long-term personal
and portfolio project.

What it sets out to do:

- **One system per restaurant group.** The counter, the floor, the kitchen
  and the back office all work from the same orders.
- **Strict separation between businesses.** Every business is a tenant with
  its own database. The tenancy layer, not each screen, keeps one tenant's
  data away from another.
- **Correct money handling.** SST included in or added to prices, service
  charge, 5 sen rounding on every payment, split payments and refunds always
  add up, using `DECIMAL` arithmetic throughout.
- **Retries never duplicate a sale.** Terminal-made records carry ULIDs that
  double as idempotency keys.
- **A reproducible environment.** The whole runtime is in Docker and
  starts with one command.

People reach RasaHub through four separate entry points:

| Entry point | Path | Used by |
|---|---|---|
| Public website | `/` | Visitors, and invited businesses registering |
| Platform console | `/platform` | RasaHub's own staff, who run the platform |
| Business admin | `/admin` | A restaurant's Owner, Managers, Supervisors and Inventory staff |
| Staff POS | `/pos` | Cashiers, Waiters, Supervisors and kitchen staff on shift |

A fifth surface, the **QR menu** at `/order/{acronym}/{code}`, is public and
opened by diners from the QR code on their table.

## Screenshots

These were captured from the local Docker environment with Playwright. The
data is a demo tenant, *Demo Kopitiam*, with a sample menu and a month of
sales recorded through the application's own till service.
[`docs/images/capture.mjs`](docs/images/capture.mjs) regenerates them.

| | |
|---|---|
| ![Public landing page with the RasaHub hero and a POS mock-up](docs/images/landing-page.png) **Public website.** Features, pricing and the way in for invited businesses. | ![Business admin dashboard with today's takings, orders, average spend and a 30-day takings chart](docs/images/tenant-dashboard.png) **Business admin dashboard.** Today against the same day last week, 30-day trend, best sellers and an SST registration reminder. |
| ![POS table plan with occupied tables in red and free tables in green](docs/images/staff-pos-tables.png) **POS table plan.** Table status comes from the orders: free, occupied or bill requested. | ![POS kitchen display with New, Preparing and Ready columns](docs/images/kitchen-display.png) **Kitchen display.** Orders move from new to preparing, ready and served, filtered by station. |
| ![Customer QR menu on a phone with category tabs and products](docs/images/qr-ordering-mobile.png) **QR menu on a phone.** Diners order from their table without an app; staff confirm the order at the POS. | ![Sales summary report with date range, branch filter, Excel and PDF buttons and a takings chart](docs/images/reports.png) **Reports.** Sales summary and other reports by date range and branch, exported to Excel or PDF. |
| ![Branch list with code, POS terminal count and active status](docs/images/branch-management.png) **Branch management.** Each branch has its own code, service charge, business-day cut-off and QR ordering settings. | ![POS terminal list with branch, code, active status and last seen](docs/images/terminal-management.png) **POS terminal management.** Terminals are first-class records, chosen at every POS sign-in. |
| ![Staff list with roles and branch assignments](docs/images/staff-management.png) **Staff and roles.** Business roles and per-branch assignment decide what each person sees. | ![Product list with category, type and price](docs/images/catalogue-products.png) **Menu catalogue.** Categories, products, modifier groups and set meals, with per-branch availability and prices. |
| ![Platform console dashboard with tenant, subscription and invitation counts](docs/images/platform-dashboard.png) **Platform console dashboard.** Tenants, subscriptions awaiting activation, suspended tenants and pending invitations. | ![Platform tenant list with plan, subscription status and a Super Impose button](docs/images/platform-tenants.png) **Tenant management.** Each tenant's plan and subscription, and the Super Impose entry point for support. |
| ![Platform plans page comparing Starter, Growth and Enterprise limits and features](docs/images/platform-plans.png) **Subscription plans.** The limits and features of each plan, enforced in the business admin. | ![Platform console sign-in page with an indigo Platform Console banner](docs/images/platform-sign-in.png) **Platform sign-in.** Separate from the business admin's sign-in, and visibly different. |
| ![Business admin sign-in page with an amber Business Admin banner](docs/images/admin-sign-in.png) **Business admin sign-in.** A correct password at the wrong sign-in page is directed to the right one. | |

## Key features

Everything listed here is implemented as of v0.7.0. What is not built yet
is under [Roadmap](#roadmap).

**Platform (RasaHub staff)**
- Tenant management, with a database created automatically for each new business
- Invitation-only registration: a token, then the business details; the company acronym is assigned by RasaHub
- Subscriptions with activation, suspension, resumption and one-month extension; three plans (Starter, Growth, Enterprise) whose limits are enforced
- **Super Impose:** a platform user can work inside one tenant's admin or POS for support, without becoming a member of it
- An append-only audit log, and a page to run central and tenant migrations

**Business admin (restaurant management)**
- Restaurant settings: SST on or off, rate, prices including or excluding SST, 5 sen rounding, refund window, receipt header and footer
- Branches with their own service charge, business-day cut-off time and kitchen timing thresholds
- POS terminals, staff with roles, branch assignment and approval PINs
- Menu: categories, products with photos, modifier groups, set meals, per-branch availability and prices, and a price history
- Floor areas and tables on a drag-and-drop floor plan, with printable QR codes
- Kitchen: stations, kitchen screens, network printers and print gateway keys
- Orders, shifts, customers (with PDPA marketing consent), payment methods and discount presets
- Dashboard and reports with Excel and PDF downloads: shift (X and Z), daily sales, sales by product, category, modifier, hour and staff, discounts, voids and refunds, SST collected, branches compared, and a group report

**Staff POS**
- Three-step sign-in: company acronym, then email and password, then terminal
- Shifts with an opening float and a cash count at close
- Dine-in and takeaway orders, table moves and merges, modifiers, set meals and kitchen notes
- Split payments by cash, card, QR payment or other methods; browser-printed receipts on 58 or 80 mm paper
- Discounts, voids, cancellations and cash refunds, with a supervisor's PIN where the cashier lacks the permission
- A kitchen display, and confirmation of incoming QR orders

**Kitchen and printing**
- Kitchen screens per branch, showing chosen stations, with orders turning amber and then red when late
- Kitchen and bar tickets, one per station, printed through the **print gateway**, a small Node.js program at each branch that sends ESC/POS to network thermal printers ([gateway/README.md](gateway/README.md))

**QR ordering**
- A QR code per table; customers browse the branch's menu on their phone, choose modifiers and set meal parts, and submit
- The restaurant designs the page (logo, banner, heading, welcome text, colours)
- Orders wait for staff to confirm unless the branch confirms them automatically; customers pay at the counter

## Technology stack

| Layer | Stack |
|---|---|
| Backend | PHP 8.5, Laravel 13, spatie/laravel-permission 8 |
| Back office UI | Filament 5 (two panels: platform console and business admin) |
| POS and QR UI | Blade, Livewire 4 and Alpine.js, styled with Tailwind CSS 4 |
| Database | MySQL 9.7: one central database and one database per tenant |
| Documents | barryvdh/laravel-dompdf (PDF reports and QR code sheets), bacon/bacon-qr-code (SVG QR codes); Excel files are written by RasaHub itself |
| Print gateway | Node.js with no dependencies, ESC/POS over TCP |
| Assets | Vite 8, Node.js 24 |
| Quality | PHPUnit 12, Laravel Pint, Node's built-in test runner for the gateway |
| Environment | Docker Compose: nginx 1.30, PHP 8.5 FPM, MySQL 9.7.2, Node 24 |

## System architecture

```mermaid
flowchart TB
    subgraph clients["Clients"]
        visitor["Visitor<br/>public website"]
        diner["Diner's phone<br/>QR menu"]
        platformUser["Platform user<br/>/platform"]
        manager["Owner / Manager<br/>/admin"]
        staff["Cashier / Waiter / Kitchen<br/>/pos"]
    end

    subgraph docker["Docker Compose: docker-local/"]
        web["web<br/>nginx"]
        vite["vite<br/>Node 24 dev server"]
        subgraph app["app: PHP 8.5 FPM, Laravel 13"]
            panels["Filament panels<br/>platform and admin"]
            pos["POS and QR menu<br/>Blade + Livewire"]
            api["Print gateway API<br/>/api/gateway/v1"]
            core["Tenancy layer<br/>TenantContext, TenantDatabase"]
            authz["Authorization<br/>roles, permissions, policies"]
            sales["Sales services<br/>Till, OrderTotals, Sequence"]
        end
        subgraph mysql["mysql: MySQL 9.7"]
            central[("rasahub<br/>central")]
            tenantA[("rasahub_dk<br/>tenant")]
            tenantB[("rasahub_…<br/>one per tenant")]
        end
    end

    subgraph branch["At each branch"]
        gateway["Print gateway<br/>Node.js"]
        printers["Network thermal printers"]
    end

    visitor & diner & platformUser & manager & staff --> web
    web --> panels & pos & api
    vite -.->|assets in development| clients
    panels & pos & api --> authz --> core
    pos --> sales --> core
    core --> central
    core --> tenantA & tenantB
    gateway -->|signed with the branch gateway key| api
    gateway -->|ESC/POS over TCP| printers
```

- **nginx** serves `public/` and passes PHP requests to **PHP-FPM**.
  Containers reach each other by service name; the database is never
  exposed beyond `127.0.0.1`.
- The **Filament panels** are the back office. The **POS** and the **QR
  menu** are separate Blade and Livewire screens built for touch use.
- Every request that touches tenant data goes through the **tenancy layer**,
  which decides which business is being acted in and points the `tenant`
  database connection at that business's database.
- The **print gateway** runs on the restaurant's network, because a browser
  cannot reach a network printer. It polls for print jobs and reports
  whether each printed. In development it can run as a Compose profile that
  writes tickets to files.

## Database and multi-tenancy

```mermaid
flowchart LR
    platform["Platform"] --> business["Business<br/>tenant"]
    business --> branch["Branch"]
    branch --> terminal["POS terminal"]
    branch --> screen["Kitchen screen"]
    branch --> area["Floor area"] --> table["Table + QR code"]
    business --> users["Staff<br/>assigned to branches"]
```

RasaHub uses **database-per-tenant** on a single MySQL server.

| Database | Holds |
|---|---|
| Central, `rasahub` | Businesses, users, roles and permissions, subscriptions, invitations, the audit log, sessions |
| Tenant, `rasahub_<acronym>` | That business's branches, terminals, branch assignments, menu, tables, orders, payments, shifts, customers, stations, printers and print jobs |

- **Users live centrally.** A platform user belongs to no tenant, and every
  sign-in page has to find the account before it knows which tenant is
  involved. `users.business_id` is `NULL` for platform users.
- **Tenant databases are provisioned by the model.** Creating a `Business`
  creates its database and runs the tenant migrations
  (`database/migrations/tenant`). Deleting a tenant is a soft delete, and a
  business cannot be permanently deleted while its database still exists.
- **IDs restart per tenant.** A branch ID only means something together with
  its business, so businesses, branches, terminals and tables also carry a
  ULID as a public identifier.
- **Migrations run at two levels:** `php artisan migrate` for the central
  database and `php artisan tenants:migrate [ACRONYM]` for every tenant (or
  one), also available from the platform console.

Full detail is in [docs/ACCESS.md](docs/ACCESS.md).

## Engineering highlights

The problems that shaped the design, and how the code solves them. Class
and method names refer to the source, so each one can be checked there.

| Problem | Approach |
|---|---|
| **Tenant data isolation** | Models in a tenant database use the `UsesTenantDatabase` trait. A query with no business in context throws `NoTenantException` rather than returning anything; a record loaded in one tenant cannot be saved, read or deleted in another (`CrossTenantWriteException`). The one central model that belongs to a business, `User`, uses `BelongsToBusiness`, a global scope that platform code must opt out of explicitly with `acrossBusinesses()`. |
| **One answer to "which business?"** | `App\Tenancy\TenantContext` is the only place that decides which business a request acts in: the user's own, none for a platform user, or the one entered under Super Impose. Scopes, policies and forms read it; nothing reads `auth()->user()->business_id` directly. `TenantDatabase` switches the `tenant` connection, and closes it whenever the signed-in user or business changes. |
| **Platform staff supporting a tenant** | **Super Impose** keeps the platform user signed in as themselves and records the entered business in the session only. They gain tenant permissions in that one business, see a red banner, and leave with one click; the platform panel redirects away while it is active. Start and exit are audit-logged, and losing the `super-impose.start` permission ends it at once. |
| **Platform and tenant permissions must never mix** | Every role and permission is a PHP enum marked as platform or tenant. `User::assignRole()` refuses a role of the wrong kind, and a single `Gate::before` rule answers every permission check: a tenant user never passes a platform permission, and a platform user never passes a tenant one outside Super Impose. There is no role that passes everything. |
| **Three sign-in pages, one user table** | The platform console, business admin and POS share one `users` table and session. `canAccessPanel()` and `canAccessPos()` are checked on every request, not only at sign-in, and the POS's Livewire requests pass the same middleware (`Livewire::addPersistentMiddleware`). A correct password at the wrong page is directed to the right one; a wrong password reveals nothing. |
| **Terminal identity** | A POS terminal is a first-class record in the tenant database. Staff choose one at every sign-in from the active terminals of their own branches; shifts, orders and payments are recorded against it, and only one shift can be open per terminal. |
| **Retries must not create duplicate payments** | The terminal generates a ULID for each payment, which doubles as an idempotency key: a repeated request returns the existing payment. The order row is locked (`lockForUpdate`) while a payment is taken, so two terminals cannot both settle the last balance. |
| **Order numbers under concurrency** | `App\Sales\Sequence` issues per-branch, per-business-day numbers (`BGR-0042`) from the tenant database so that two terminals asking at the same moment never get the same number. The business day follows a per-branch cut-off time, so a sale at 01:30 counts towards the previous day. |
| **Money and Malaysian SST** | All amounts are `DECIMAL(12,2)` and computed with `bcmath`, never floats. SST can be included in or added to prices; the service charge is worked out before SST, which is then charged on it too; totals are rounded to 5 sen before payment, so split payments and refunds always add up. Orders keep copies of names, prices, tax rate and pricing mode, so later menu edits never change past orders or reports. |
| **Corrections at the till** | Typed discounts, voids of sent items, cancellations and refunds need a permission. Without it, the dialog asks for a supervisor's 4–6 digit PIN in place (stored hashed, unique per business, five failed attempts lock approvals for a minute) and records who approved it. Every correction is audit-logged. |
| **Printing from a browser-based POS** | Print jobs are queued in the tenant database in a printer-neutral form. The branch's print gateway authenticates with a key of the form `acronym.branch-ulid.secret`; only a SHA-256 hash of the secret is stored and compared with `hash_equals`, and each key reaches only its own branch's jobs. |
| **A public ordering page** | QR codes hold 40 random characters per table and can be regenerated so that a printed code stops working. The page returns 404 unless the business is active and on a plan that includes it, the branch takes QR orders and the table is active. Submissions and staff calls are rate-limited per table and device, and the till re-checks every price and choice. |
| **A fast test suite with real tenant databases** | Almost every test creates a business, and running every tenant migration takes several seconds. `TenantSchemaCopy` builds the first tenant database from the migrations, then creates later ones directly from the saved table definitions and empties them for reuse. A safety check refuses to drop any database whose prefix is not a testing prefix. |
| **A reproducible environment** | All Docker configuration lives in `docker-local/`. Containers run as the host user so generated files stay owned by the developer; MySQL data, `vendor/` and `node_modules/` live in named volumes, so `docker compose down` never loses data. |

## Security and access control

**Hierarchy:** Platform → Business (tenant) → Branch → POS terminal, with
staff assigned to branches. Four separate questions are answered by four
separate things:

| Question | Answered by |
|---|---|
| Platform user or restaurant staff? | `users.business_id` is `NULL` for a platform user |
| Which business? | `users.business_id` |
| Which branches? | The `branch_user` assignment in the tenant database, or the `branches.access-all` permission |
| What may they do? | Roles and permissions |

| Platform role | Can |
|---|---|
| Platform Super Admin | Everything on the platform, including platform users and migrations |
| Platform Admin | Tenants, subscriptions, invitations, Super Impose, audit log |
| Platform Support | View tenants and their subscriptions |

| Business role | Can |
|---|---|
| Owner | Everything in the business, at every branch |
| Manager | Terminals, floor plans, menu, customers, kitchen set-up, orders and payments, all reports, at their branches |
| Supervisor | Orders and payments, sold-out items, shift reports, approve corrections, at their branches |
| Cashier | The POS: shifts, orders, payments, preset discounts, kitchen display |
| Waiter | The POS: orders (not payments), kitchen display |
| Kitchen | Kitchen display and kitchen screens |
| Inventory | View the menu |

Other safeguards:

- Inactive businesses, and businesses whose subscription is pending,
  suspended or expired, cannot sign in; staff already signed in are signed
  out on their next request. Super Impose still works, so that the tenant
  can be helped.
- Plan limits on branches, POS terminals and staff accounts are enforced
  for every role, including platform users in Super Impose.
- Rate limits on registration tokens, POS sign-in, QR ordering, approval
  PINs and the print gateway API.
- Policies check both the business boundary and the branch assignment.
  Hiding a menu item is never the only protection.
- An append-only audit log of privileged actions: Super Impose, platform
  sign-ins, role changes, subscription changes, invitations, registrations,
  migrations, voids, refunds, cancellations, typed discounts and cash
  drawer differences.

## Local development setup

Requires Docker (Docker Desktop with WSL 2 on Windows). PHP, Node and MySQL on
the host are not used. Full instructions, including what each command does
to your data, are in [docker-local/README.md](docker-local/README.md).

```bash
git clone git@github.com:Amira4474/rasahub.git
cd rasahub/docker-local

cp .env.example .env            # set MYSQL_PASSWORD and MYSQL_ROOT_PASSWORD
cp ../.env.example ../.env      # set DB_PASSWORD to the same MYSQL_PASSWORD
mkdir -p ../vendor ../node_modules

docker compose build
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed       # central database, roles and permissions
docker compose exec app php artisan storage:link         # serve product photos
docker compose exec app php artisan app:create-super-admin
```

`HOST_UID` and `HOST_GID` in `docker-local/.env` should match `id -u` and
`id -g`. The `vite` container installs Node packages on its first start,
which takes a minute or two.

| Service | URL |
|---|---|
| Public website | http://localhost |
| Platform console | http://localhost/platform |
| Business admin | http://localhost/admin |
| Staff POS | http://localhost/pos |
| Vite dev server | http://localhost:5173 |
| MySQL (database clients) | `127.0.0.1:3307` |

To add the first tenant, sign in to the platform console and either create
an invitation (the invited person registers at `/register`) or create the
tenant directly and add its Owner through Super Impose. Both are described
in [docs/ACCESS.md](docs/ACCESS.md#setting-up-a-new-tenant).

Daily use:

```bash
docker compose up -d      # start
docker compose down       # stop; keeps the database and dependencies
```

`docker compose down -v` deletes the volumes, **including the database**.

## Testing

```bash
docker compose exec app php artisan test     # PHPUnit: 292 tests, 1,731 assertions
docker compose exec app ./vendor/bin/pint    # code style
docker compose run --rm --no-deps -w /var/www/html/gateway vite npm test   # print gateway: 6 tests
```

Tests run against a separate `rasahub_testing` database, created when the
MySQL volume is first initialised, and real tenant databases named
`rasahub_testing_<acronym>`. They cover tenant isolation and cross-tenant
writes, the sign-in pages, roles and permissions, Super Impose,
subscriptions and plan limits, invitations and registration, migrations,
the till (totals, SST, rounding, numbering, payments, corrections), the
kitchen, QR ordering, the POS screens, reports and the admin resources.
There is no CI pipeline yet; the suite is run locally.

## Documentation

- [docs/ACCESS.md](docs/ACCESS.md): access model, tenancy, Super Impose, subscriptions, plans, invitations and migrations. Read it before adding a model or screen.
- [docs/ROADMAP.md](docs/ROADMAP.md): the decisions made and what each release contains.
- [docs/CHANGELOG.md](docs/CHANGELOG.md): what changed in each version. The current version is in [VERSION.md](VERSION.md).
- [docker-local/README.md](docker-local/README.md): the Docker environment: services, volumes, setup and common tasks.
- [gateway/README.md](gateway/README.md): installing and running the print gateway at a branch.
- [docs/SYSTEMCONCEPT.md](docs/SYSTEMCONCEPT.md): the original system concept.
- [docs/DifferentAccess.md](docs/DifferentAccess.md): the original access requirements.
- [SYSTEMARCHITECTURE.md](SYSTEMARCHITECTURE.md): the brief for the full-Docker development environment.

## Current development status

**Version:** v0.7.0 (2026-11-04), pre-1.0.

| Area | Status |
|---|---|
| Platform, tenancy, access control, Super Impose, subscriptions, invitations (v0.0.1–v0.0.2) | Built |
| Catalogue (v0.1.0), restaurant settings and tables (v0.2.0) | Built |
| Sales core: shifts, orders, payments, receipts, customers (v0.3.0) | Built |
| Discounts, voids, cancellations, refunds (v0.4.0) | Built |
| Kitchen: stations, screens, printers, print gateway (v0.5.0) | Built |
| Reports with Excel and PDF (v0.6.0) | Built |
| QR ordering (v0.7.0) | Built |
| Distinct sign-in pages, forms laid out in cards | Unreleased, on `main` |

All seven modules on the roadmap are built. Limits to be aware of:

- **Local development only.** There is no production deployment
  configuration and no CI pipeline yet.
- **No payment processing.** Card and e-wallet payments are taken on an
  external terminal and recorded with their reference. Subscriptions record
  what a tenant is entitled to; no payment is taken.
- **Refunds are paid in cash only** for now.
- **The QR menu is in English only**, for tables only (no takeaway QR code
  at the counter yet), and diners pay at the counter.

## Roadmap

These are recorded in [docs/ROADMAP.md](docs/ROADMAP.md) as kept in view.
None of them is built or scheduled yet.

- Inventory
- Offline mode for the POS
- MyInvois e-invoicing
- Loyalty points
- Online payment for QR orders
- A takeaway QR code at the counter
- Bahasa Melayu for the QR menu
- CI and a production deployment setup
