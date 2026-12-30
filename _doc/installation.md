# Installation

This guide is for a shared hosting with SSH access, where PHP, the web server and the database are managed by the host.

## Requirements

- PHP 8.4 (also for the command line: check with `php -v`)
- Composer, Git and Node.js 22.12 or higher
- A database (MariaDB, MySQL or PostgreSQL)
- An email account (SMTP)
- HTTPS enabled on the domain
- Cron jobs

If Node.js is not available on the hosting, run `npm ci && npm run build` on your computer and upload the `public/build` folder.

## Installation

1. Create an empty database in the control panel of the hosting.

2. Get the code and install the packages:

   ```bash
   git clone https://github.com/GrinwaldFlo/SapinSolidaire.git
   cd SapinSolidaire
   composer install --no-dev --optimize-autoloader
   npm ci --omit=dev
   npm run build
   ```

3. In the control panel, set the web root of the domain to the `public` folder of the project. The other folders, and above all `.env`, must never be reachable from the web.

4. Create the configuration file:

   ```bash
   cp .env.example .env
   ```

   Edit at least these values in `.env`:

   | Value | Content |
   |---|---|
   | `APP_ENV` | `production` |
   | `APP_URL` | Exact address of the site, with `https://` (passkeys depend on it) |
   | `DB_...` | Database access |
   | `MAIL_...` | SMTP access and sender address |
   | `SWISSPOST_API_...` | Swiss Post access, optional: without it, addresses are not checked |

5. Generate the key, create the tables and the first administrator:

   ```bash
   php artisan key:generate
   php artisan migrate --seed --force
   php artisan users:create-admin
   ```

6. Add these two cron jobs, both every minute (`* * * * *`). Adapt the paths of PHP and of the project:

   ```bash
   cd /path/to/SapinSolidaire && php artisan schedule:run
   cd /path/to/SapinSolidaire && php artisan queue:work --stop-when-empty --max-time=55
   ```

   The first one runs the daily cleanups, the second one sends the emails. **Without the second one, no email is sent.**

7. Log in at `/login` on your domain, then invite the rest of the team from the users page.

## Update

```bash
bash update.sh
```

The script gets the latest version, updates the packages and the database, and clears the caches. Everyone has to log in again afterwards.

After any change in `.env`, run:

```bash
php artisan optimize:clear
php artisan queue:restart
```

## In case of problem

- Errors are written in `storage/logs/laravel.log`.
- Emails are not sent: check the second cron job and the `MAIL_...` values.
- An administrator or organizer lost their passkey or phone: `php artisan users:reset-second-factor person@example.com`.

Back up the database, the `storage` folder and `.env` regularly.

## Development on a computer

1. Copy `.env.example` to `.env`, then set `APP_ENV=local`, `APP_URL=http://localhost:8000`, `SESSION_SECURE_COOKIE=false` and the database access.
2. Run:

   ```bash
   composer install
   npm install
   php artisan key:generate
   php artisan migrate --seed
   php artisan users:create-admin
   composer run dev
   ```

3. Open http://localhost:8000/login. `composer run dev` starts the web server, the queue worker and Vite.
