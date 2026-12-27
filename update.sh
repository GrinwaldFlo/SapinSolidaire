#!/bin/bash

# SapinSolidaire Website Update Script
# This script handles all necessary tasks when updating the website
# Including migrations, dependency installation, and asset compilation

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Functions
print_info() {
    echo -e "${BLUE}[INFO]${NC} $1"
}

print_success() {
    echo -e "${GREEN}[SUCCESS]${NC} $1"
}

print_warning() {
    echo -e "${YELLOW}[WARNING]${NC} $1"
}

print_error() {
    echo -e "${RED}[ERROR]${NC} $1"
}

# Value of APP_ENV in the .env file (last definition, without quotes, comment or spaces)
read_app_env() {
    [ -f .env ] || return 0
    sed -nE 's/^[[:space:]]*APP_ENV[[:space:]]*=[[:space:]]*["'"'"']?([A-Za-z0-9_-]+).*$/\1/p' .env | tail -n 1
}

# Main update process
main() {
    print_info "Starting SapinSolidaire website update..."

    # Development packages (tests, linter) are only installed when APP_ENV=local.
    # Any other value, or no .env file, is handled as a server.
    local app_env
    app_env="$(read_app_env)"
    local composer_options=(--no-interaction --optimize-autoloader)
    local npm_command=(npm ci --omit=dev)
    if [ "$app_env" = "local" ]; then
        print_info "APP_ENV=local: development packages included"
        npm_command=(npm install)
    else
        print_info "APP_ENV=${app_env:-not set}: development packages excluded"
        composer_options+=(--no-dev)
    fi
    
    # Step 1: Pull latest changes
    print_info "Pulling latest changes from Git..."
    git pull origin || print_warning "Git pull failed, continuing anyway..."
    
    # Step 2: Install/Update PHP dependencies
    print_info "Installing PHP dependencies with Composer..."
    if command -v composer &> /dev/null; then
        composer install "${composer_options[@]}"
        print_success "Composer dependencies installed"
    else
        print_warning "Composer not found, skipping PHP dependencies"
    fi
    
    # Step 3: Install/Update Node dependencies
    print_info "Installing Node dependencies..."
    if command -v npm &> /dev/null; then
        "${npm_command[@]}"
        print_success "Node dependencies installed"
    else
        print_warning "npm not found, skipping Node dependencies"
    fi
    
    # Step 4: Build frontend assets
    print_info "Building frontend assets with Vite..."
    npm run build || print_warning "Frontend asset build failed, continuing anyway..."
    print_success "Frontend assets built"
    
    # Step 5: Run database migrations
    print_info "Running database migrations..."
    if command -v php &> /dev/null; then
        php artisan migrate --force
        print_success "Database migrations completed"
    else
        print_error "PHP not found, cannot run migrations"
        exit 1
    fi

    # Step 5b: Run database seeders
    print_info "Running database seeders..."
    php artisan db:seed --force
    print_success "Database seeding completed"
    
    # Step 6: Clear caches
    print_info "Clearing application caches..."
    php artisan optimize:clear
    print_success "Caches cleared"

    # Step 6b: Restart queue workers (long-running workers keep the old .env/config until restarted)
    print_info "Restarting queue workers..."
    php artisan queue:restart
    print_success "Queue workers will restart after their current job"

    # Step 7: Flush sessions (forces re-login, clears stale session data)
    print_info "Flushing sessions..."
    if [ -d "storage/framework/sessions" ]; then
        find storage/framework/sessions -type f ! -name .gitignore -delete 2>/dev/null
        print_success "File sessions flushed"
    fi
    php artisan tinker --execute="try { DB::table('sessions')->truncate(); echo 'DB sessions flushed'; } catch (\Throwable \$e) {}" 2>/dev/null || true
    print_success "Sessions flushed"

    # Step 8: Set permissions (if running on Linux/macOS)
    if [[ "$OSTYPE" != "msys" && "$OSTYPE" != "win32" ]]; then
        print_info "Setting directory permissions..."
        chmod -R 775 storage bootstrap/cache
        print_success "Permissions set"
    fi
    
    # Completion message
    echo ""
    print_success "Website update completed successfully!"
    echo -e "${BLUE}═══════════════════════════════════════${NC}"
    print_info "Next steps:"
    echo "  1. Verify the website is running correctly"
    echo "  2. Check the application logs: tail -f storage/logs/laravel.log"
    echo "  3. Monitor performance and error rates"
    echo -e "${BLUE}═══════════════════════════════════════${NC}"
}

# Error handling
trap 'print_error "Update script failed at line $LINENO"; exit 1' ERR

# Run main function
main
