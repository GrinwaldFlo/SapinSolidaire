# SapinSolidaire - Production Installation Guide

A Laravel 13 + Livewire application for managing Christmas gift donations to families in need.

## System Requirements

### Server

- **OS**: Linux (Ubuntu 22.04+ recommended), or CentOS 8+
- **PHP**: 8.4 or higher
- **Composer**: 2.2 or higher
- **Node.js**: 22.12 or higher
- **npm**: 9.x or higher

### Databases

Choose one:
- **PostgreSQL**: 14+ (recommended for production)
- **MySQL**: 8.0+ / MariaDB 10.7+
- **SQLite**: 3.35+ (for small deployments only)

### Optional Services

- **Email Server**: SMTP access or AWS SES / SendGrid (for production emails)
- **SSL Certificate**: Required for HTTPS (highly recommended)

---

## Pre-Installation Checklist

Before starting, ensure you have:

- [ ] SSH access to your server
- [ ] Sudo or root privileges
- [ ] Domain name pointing to server
- [ ] SSL certificate or ability to generate one (Let's Encrypt)
- [ ] Database credentials
- [ ] SMTP credentials (or email service API key)
- [ ] Web server configured (Nginx or Apache)

---

## Production Installation

### Step 1: Install System Dependencies

```bash
# Update system packages
sudo apt update && sudo apt upgrade -y

# Install PHP and extensions
sudo apt install -y php8.4 php8.4-cli php8.4-fpm php8.4-pgsql php8.4-mbstring \
  php8.4-xml php8.4-curl php8.4-zip php8.4-bcmath php8.4-gd php8.4-intl

# Install Node.js and npm
curl -fsSL https://deb.nodesource.com/setup_22.x | sudo -E bash -
sudo apt install -y nodejs

# Install Composer
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

### Step 2: Prepare Application Directory

```bash
# Create application directory
sudo mkdir -p /var/www/sapin-solidaire
cd /var/www/sapin-solidaire

# Download/clone the application (example using git)
sudo git clone <repository-url> .
# OR: sudo cp -r /local/path/* .

# Create cache folders
mkdir -p storage/framework/{views,cache,sessions} storage/logs bootstrap/cache

# Set proper permissions
chmod -R ug+rwX storage bootstrap/cache
```

### Step 3: Install PHP Dependencies

```bash
cd /var/www/sapin-solidaire

# Install Composer packages
composer install --no-dev --optimize-autoloader

# Clear cache
php artisan optimize:clear
```

### Step 4: Install Frontend Dependencies

```bash
# Install Node dependencies
npm ci --omit=dev

# Build assets for production
npm run build
```

### Step 5: Configure Environment

```bash
# Copy environment template
cp .env.example .env

# Generate application key
php artisan key:generate
```

Edit `.env` with production values:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://your-domain.com

# Database Configuration
DB_CONNECTION=pgsql
DB_HOST=localhost
DB_PORT=5432
DB_DATABASE=sapin_solidaire
DB_USERNAME=sapin_user
DB_PASSWORD=<strong-password>

# Mail Configuration (SMTP)
MAIL_MAILER=smtp
MAIL_HOST=smtp.mailtrap.io
MAIL_PORT=2525
MAIL_USERNAME=<your-smtp-user>
MAIL_PASSWORD=<your-smtp-password>
MAIL_FROM_ADDRESS="noreply@your-domain.com"
MAIL_FROM_NAME="SapinSolidaire"

# Session (use 'database' for distributed setups)
SESSION_DRIVER=file
CACHE_DRIVER=file
QUEUE_CONNECTION=database

# Optional: For production email providers
# AWS_ACCESS_KEY_ID=
# AWS_SECRET_ACCESS_KEY=
# AWS_DEFAULT_REGION=us-east-1
# AWS_BUCKET=
```

### Step 6: Set Up Database

```bash
# Create PostgreSQL user and database (run as postgres user)
sudo -u postgres psql <<EOF
CREATE USER sapin_user WITH PASSWORD '<strong-password>';
CREATE DATABASE sapin_solidaire OWNER sapin_user;
GRANT ALL PRIVILEGES ON DATABASE sapin_solidaire TO sapin_user;
EOF

# Run migrations with seed data
php artisan migrate --force --seed
```

### Step 7: Configure Web Server

#### Nginx Configuration

Create `/etc/nginx/sites-available/sapin-solidaire`:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name your-domain.com www.your-domain.com;

    # Redirect HTTP to HTTPS
    return 301 https://$server_name$request_uri;
}

server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name your-domain.com www.your-domain.com;

    # SSL Certificates (use Let's Encrypt)
    ssl_certificate /etc/letsencrypt/live/your-domain.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/your-domain.com/privkey.pem;

    # SSL Configuration
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;
    ssl_prefer_server_ciphers on;

    root /var/www/sapin-solidaire/public;
    index index.php;

    # Logging
    access_log /var/log/nginx/sapin-solidaire-access.log;
    error_log /var/log/nginx/sapin-solidaire-error.log;

    # The security headers are sent by the application (see "Security Headers"): do not add them here,
    # they would replace the stricter ones of some pages

    # Disable access to sensitive files
    location ~ /\.(?!well-known).* {
        deny all;
        return 404;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        fastcgi_index index.php;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
}
```

Enable the site:
```bash
sudo ln -s /etc/nginx/sites-available/sapin-solidaire /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl restart nginx
```

#### Apache Configuration (Alternative)

Create `/etc/apache2/sites-available/sapin-solidaire.conf`:

```apache
<VirtualHost *:80>
    ServerName your-domain.com
    ServerAlias www.your-domain.com
    Redirect permanent / https://your-domain.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName your-domain.com
    ServerAlias www.your-domain.com
    DocumentRoot /var/www/sapin-solidaire/public

    SSLEngine on
    SSLCertificateFile /etc/letsencrypt/live/your-domain.com/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/your-domain.com/privkey.pem

    ErrorLog ${APACHE_LOG_DIR}/sapin-solidaire-error.log
    CustomLog ${APACHE_LOG_DIR}/sapin-solidaire-access.log combined

    <Directory /var/www/sapin-solidaire/public>
        AllowOverride All
        Require all granted
        <IfModule mod_rewrite.c>
            RewriteEngine On
            RewriteCond %{REQUEST_FILENAME} !-f
            RewriteCond %{REQUEST_FILENAME} !-d
            RewriteRule ^ index.php [QSA,L]
        </IfModule>
    </Directory>
</VirtualHost>
```

Enable the site:
```bash
sudo a2ensite sapin-solidaire
sudo a2enmod rewrite ssl
sudo apache2ctl configtest
sudo systemctl restart apache2
```

### Step 8: Set Up SSL Certificate (Let's Encrypt)

```bash
# Install Certbot
sudo apt install -y certbot python3-certbot-nginx

# Generate certificate
sudo certbot certonly --nginx -d your-domain.com -d www.your-domain.com

# Auto-renewal
sudo systemctl enable certbot.timer
sudo systemctl start certbot.timer
```

### Step 9: Set Up Queue Worker (for emails)

Create `/etc/systemd/system/sapin-queue.service`:

```ini
[Unit]
Description=SapinSolidaire Queue Worker
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=/var/www/sapin-solidaire
ExecStart=/usr/bin/php artisan queue:work --wait=3
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
```

Enable the service:
```bash
sudo systemctl enable sapin-queue
sudo systemctl start sapin-queue
sudo systemctl status sapin-queue
```

### Step 10: Set Up Cron Jobs

```bash
# Add to crontab (run as www-data user)
sudo -u www-data crontab -e

# Add these lines:
* * * * * /usr/bin/php /var/www/sapin-solidaire/artisan schedule:run >> /dev/null 2>&1
```

### Step 11: Post-Installation Setup

```bash
cd /var/www/sapin-solidaire

# Clear all caches
php artisan cache:clear
php artisan config:clear
php artisan route:clear
php artisan view:clear

# Create the first admin user (asks for name, email and password)
php artisan users:create-admin
```

Log in at `https://your-domain.com/login`, then invite the other users from the Users page: there is no public registration.

---

## Updating Production Deployment

Run the update script from the project directory:

```bash
cd /var/www/sapin-solidaire
./update.sh
```

It pulls the latest changes, installs dependencies, builds assets, runs migrations and seeders, clears all caches (`php artisan optimize:clear`), restarts the queue workers (`php artisan queue:restart`), flushes sessions and sets permissions.

### After editing `.env`

`.env` changes are not picked up while the configuration is cached, and the queue worker (which sends all emails) keeps the configuration it loaded at startup. After any `.env` change, run:

```bash
php artisan optimize:clear
php artisan queue:restart
```

Avoid running `php artisan config:cache` manually: while the config cache exists, `.env` is ignored.

---

## Monitoring & Maintenance

### Check Application Health

```bash
# View recent logs
tail -f /var/www/sapin-solidaire/storage/logs/laravel.log

# Check queue worker status
sudo systemctl status sapin-queue

# Monitor database
php artisan tinker
# Check counts: GiftRequest::count(), Family::count(), etc.
```

### Lock The Site Between Two Seasons

In `.env`:
```env
SITE_LOCKED=true
```

Then run `php artisan config:clear`. Only the home page stays available: the administration, the login and the
family forms are closed, even if a season is active. Scheduled commands and queued emails keep running.
Set it back to `false` to create the next season. Files served directly by the web server
(`server-diag.php`) are not affected.

### Security Headers

The application sends the security headers itself (Content-Security-Policy, Strict-Transport-Security, Referrer-Policy...).
**On a server installed before this change**, remove the `add_header` lines (`X-Content-Type-Options`, `X-Frame-Options`,
`X-XSS-Protection`, `Referrer-Policy`) from the Nginx site, then `sudo nginx -t && sudo systemctl reload nginx`. Check:
```bash
curl -sI https://your-domain.com/ | grep -iE "content-security|strict-transport|referrer|x-frame|x-content"
```

Each header must appear once. If `strict-transport-security` is missing, the application does not see the request as https:
set `TRUSTED_PROXIES` (reverse proxy).

Once a browser has visited the site in https, it refuses plain http for one year: keep the certificate valid. To go back
to http, set `HSTS_MAX_AGE=0` first.

### Check The Swiss Post Address Service

When Swiss Post cannot be reached, or the server does not trust its certificate, addresses are accepted **without being
checked**. The admins get an alert email (at most one every 24 hours) and the details are in
`storage/logs/laravel.log`. After an installation or an update, check that it answers:
```bash
sudo -u www-data php artisan tinker --execute="dump(app(App\\Services\\AddressValidationService::class)->buildingverification4('Place Pestalozzi', '1', '1400', 'Yverdon-les-Bains'));"
```

The address details must be shown. If the result is empty and the log says `cURL error 60`, update the certificates:
`sudo apt install --reinstall ca-certificates`.

### Lost Passkey Or Phone

Admins and organizers must log in with a passkey or a 2FA code. A person who lost the device (and the recovery codes)
is reset on the server, after checking who is asking:
```bash
sudo -u www-data php artisan users:reset-second-factor person@example.com
```

### Passkeys

`APP_URL` must be the exact address used by the staff (`https://`, same host): passkeys are tied to it. After a change of
domain, the users log in with their password and create their passkeys again.

### Deletion Of The Proofs Of Habitation

The scheduler (Step 10) deletes the proofs of habitation every night at 03:30, from the 7th day after the last day
of their season. This is permanent and includes every past season. To list what would be deleted, without deleting:
```bash
sudo -u www-data php artisan proofs:purge --dry-run
```

Copies in backups are not deleted: limit how long the backups are kept.

### Backup Database

```bash
# PostgreSQL backup
sudo -u postgres pg_dump sapin_solidaire > backup-$(date +%Y%m%d).sql

# Backup files
tar -czf sapin-files-backup-$(date +%Y%m%d).tar.gz /var/www/sapin-solidaire/storage
```

### Enable Debug Logging (Temporary)

If issues occur, temporarily enable debug mode:
```env
APP_DEBUG=true
```

Then restart PHP-FPM:
```bash
sudo systemctl restart php8.4-fpm
```

---

## Troubleshooting

| Issue | Solution |
|-------|----------|
| 500 error on pages | Check `/storage/logs/laravel.log` for errors |
| Email not sending | Verify SMTP credentials in `.env`; check `php artisan queue:work` is running |
| Uploads not working | Ensure `/storage` directory is writable by `www-data` |
| Database connection error | Verify database credentials and PostgreSQL is running |
| Assets not loading (404) | Run `npm run build` and clear browser cache |
| Permission denied errors | Run: `sudo chown -R www-data:www-data /var/www/sapin-solidaire` |

---

## Support

For detailed documentation, see:
- [Architecture Overview](/_doc/implementation.md)
- [Database Schema](/_doc/database.md)
- [Email Templates](/_doc/emails.md)
- [Missing Features](/_doc/missingFeatures.md)
