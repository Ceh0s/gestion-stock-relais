# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

Laravel 13 (PHP 8.4) web app for tracking IT equipment inventory across multiple physical sites (`gestion-stock-relais`): each physical item is a row in `materiels` (not a quantity count), moved between locations, assigned to users, sent to repair, or returned to stock, with every state change logged immutably in `mouvements`. See `README.md` for the full feature/deployment description.

## Environment: no PHP/Composer on the host

This machine has no PHP, Composer, or `sudo` TTY access. Every PHP-related command must run inside the Docker dev container — never try `php artisan ...` or `composer ...` directly on the host, it will fail with "command not found".

```bash
# One-time build / whenever composer.json or the Dockerfile changes
docker compose build

# Everyday PHP commands (artisan, composer, tests) all go through this container
docker compose run --rm app php artisan migrate
docker compose run --rm app php artisan test
docker compose run --rm app php artisan test --filter=test_profile_information_can_be_updated
docker compose run --rm app composer require <package>

# Start the app (serves on http://localhost:8000) + MariaDB
docker compose up -d
```

Files created by `docker compose run` are owned by `root` on the host. After any command that creates/modifies files from inside the container, reclaim ownership:

```bash
docker run --rm -v ~/gestion-stock-relais:/app alpine chown -R 1000:1000 /app
```

Node/npm **do** run directly on the host (no container needed) for front-end assets:

```bash
npm install
npm run dev     # Vite dev server / HMR
npm run build   # production build consumed by @vite() in Blade
```

Database is MariaDB via the `db` service (`DB_HOST=db` in `.env`, credentials in `docker-compose.yml`). Tests use in-memory SQLite instead (see `phpunit.xml`), so `docker compose run --rm app php artisan test` doesn't touch the dev database.

Demo accounts (password `password` for all): `admin@gestion-stock.local` (administrateur), `gestionnaire@gestion-stock.local` (gestionnaire_stock), `technicien@gestion-stock.local` (technicien), `consultation@gestion-stock.local` (consultation), `auditeur@gestion-stock.local` (auditeur). Re-seed with `docker compose run --rm app php artisan migrate:fresh --seed`.

## Architecture

**Business logic lives in `app/Services/MaterielService.php`, not in controllers.** All state-changing operations on a `Materiel` (ajouter, deplacer, attribuer, retournerEnStock, mettreEnReparation) go through this service: each wraps its write in `DB::transaction()`, row-locks the `Materiel` with `lockForUpdate()`, bumps its optimistic-locking `version` column, and writes a `Mouvement` record capturing the before/after state. `MaterielController` only validates request input and delegates — new state-changing actions should follow the same service-method + transaction + `Mouvement` pattern rather than mutating `Materiel` directly in a controller.

**Domain model** (see migrations in `database/migrations/` for exact columns):
- `sites` → `emplacements` (site has many emplacements) → `materiels` (belongs to one emplacement, optionally one `utilisateur`).
- `mouvements` is an append-only audit log (no `updated_at`, never deleted) recording every emplacement/statut/utilisateur transition plus who performed it (`user_id`) and why (`motif`, `commentaire`).
- `imports` logs each Excel/CSV import attempt. Import is **all-or-nothing**: `app/Imports/MaterielsImport.php` validates every row first (duplicate reference/numero_serie, unknown site/emplacement, invalid enum values) and only persists via a single transaction if zero errors were collected — never do a partial/row-by-row import.
- `users` doubles as both login accounts and the directory of staff that equipment can be assigned to; `role` (`administrateur`, `gestionnaire_stock`, `technicien`, `consultation`, `auditeur`) drives both UI visibility (`User::peutGerer()`, `User::estAdministrateur()`) and route access.

**Authorization** is route-level, not policy-based: the `role` middleware alias (`App\Http\Middleware\EnsureUserHasRole`, registered in `bootstrap/app.php`) takes a list of allowed roles per route group in `routes/web.php`. When adding a new protected route, add it to the matching `Route::middleware('role:...')` group rather than checking roles inline in the controller.

**Route ordering matters**: static sub-paths under `/materiels` (e.g. `/materiels/creer`) must be declared before the catch-all `/materiels/{materiel}` show route, or Laravel's implicit route-model binding will try to resolve the static segment as a `Materiel` id/key and 404. Keep this ordering in mind when adding new `/materiels/...` routes.

**No self-service registration or email verification** — accounts are created by an administrateur via `UserController`. Breeze's register/verify-email controllers, routes, and views were deliberately removed; don't re-add them without being asked.

**Excel import/export** uses `maatwebsite/excel` (`app/Imports/MaterielsImport.php`, `app/Exports/MaterielsExport.php`), not a hand-rolled CSV parser.

## Deployment

**Production target: an Ubuntu Server VM (first a test VM on an IT-team PC running Hyper-V, then moved by Hyper-V export/import or reinstalled on the company's Dell R450; 26.04 LTS recommended there), reachable only from the LAN, strictly offline.** Stack: Apache + PHP-FPM + MariaDB. `installer.sh` picks PHP by Ubuntu version: 26.04 → PHP 8.5 from Ubuntu's own archive; 22.04/24.04 → PHP 8.4 from `ppa:ondrej/php` (that PPA has no 26.04 packages). The app must therefore keep working on both PHP 8.4 (dev Docker image) and 8.5. `deploy/vm/construire-archive.sh` builds `dist/GestionStock-vm-<date>.tar.gz`; with `--hors-ligne 22.04 26.04` it builds one archive per Ubuntu version that also embeds every `.deb` (`paquets/`, downloaded by `telecharger-paquets.sh`), and `installer.sh` then installs with no Internet. The system package list lives only in `deploy/vm/paquets.sh`. `desinstaller.sh` sets the data aside in `/var/backups/gestion-stock/`, which `installer.sh --restaurer <dir>` restores; on the VM, `installer.sh` does the one-time setup (no demo seed, creates one or more admins via `app:create-admin`, cron for `schedule:run`, ufw) and `mettre-a-jour.sh` deploys a new version while preserving `.env` and `storage/`. The source/asset/`composer --no-dev` preparation is shared with the Windows pack in `deploy/commun/preparer-app.sh`. Network, DNS and NAS changes go through the company's external IT provider. Decisions and open questions: `deploy/PASSAGE-EN-PRODUCTION.md`. Nothing in the app may load resources from the Internet at runtime (no CDN fonts/scripts — bundle them through Vite).

**Test/demo environment: a Windows PC on the LAN**, running a portable pack (PHP + MariaDB + app + `.bat` scripts) built on Linux by `deploy/windows/construire-pack.sh` into `dist/` (git-ignored). The `.bat` files must stay ASCII (no accents) with CRLF line endings (enforced by `.gitattributes` and the build script). See the "Pack de test sur un PC Windows" section of `README.md`.

Former target (kept for reference only): Plesk (Laravel Toolkit extension) deploying via Git from GitHub, with **no SSH access** — see the "Deploiement sur Plesk" section of `README.md` for the exact deploy-action commands and required PHP version (8.4).
