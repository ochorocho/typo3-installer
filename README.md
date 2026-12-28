# TYPO3 Installer

A self-contained single-file installer for TYPO3 CMS that works on any web hosting - no SSH or Composer required!

## Features

- **Single PHAR file** - Upload one file and you're ready to install
- **Web-based GUI** - Modern, step-by-step installation wizard
- **No SSH required** - Works on shared hosting
- **No Composer required** - Composer is embedded in the installer
- **Multi-step validation** - System requirements check, database testing
- **Real-time progress** - Watch the installation progress live
- **Automatic setup** - Database, admin user, and site configuration

## Requirements

- PHP 8.2 or higher
- SQLite / MySQL 8.0+ / MariaDB 10.4+ or PostgreSQL 10+
- Web server (Apache, Nginx, etc.)
- Write permissions in the upload directory (document root) and it's parent
  directory (project root)

## Quick Start

### For End Users

1. Download `typo3-installer.php`
2. Upload to your web server
3. Access via browser: `https://your-domain.com/typo3-installer.php`
4. Follow the installation wizard
5. Access your TYPO3 backend when complete!
6. Click "Delete Installer" on the last page, or delete `typo3-installer.php` from your web server yourself

The installer refuses to run if TYPO3 is already installed. To install again,
delete `config/system/settings.php` in the project root first.

### For Developers

#### Setup Development Environment

```bash
# Clone the repository
git clone https://github.com/your-repo/typo3-installer.git
cd typo3-installer

# Start DDEV
ddev start

# Install dependencies
ddev composer install
ddev npm install

# Build the installer
ddev composer run build
```

#### Development Workflow

```bash
# Rebuild after every change in src/ or Assets/
ddev composer run build

# Open https://typo3-installer.ddev.site/typo3-installer.php
# Reset the installed TYPO3 and the databases
ddev typo3:reset
```

There is no dev server. The installation only runs from the built file, because
it empties the directory above it.

#### Build PHAR

```bash
# Build everything (frontend + PHAR)
ddev composer run build

# The output is: test-installer-root/public/typo3-installer.php
# Build with PHP 8.5 or lower, humbug/box does not support PHP 8.6 yet
```

## Installation Steps

1. **System Requirements** - Checks PHP version, extensions, and permissions
2. **Database Configuration** - Configure and test database connection
3. **Admin Account** - Create TYPO3 administrator account
4. **Site Configuration** - Set site name and base URL
5. **Installation** - Automatic TYPO3 installation with progress tracking

## Testing

```bash
# Unit tests
ddev composer run test:unit
ddev npm test

# E2E tests (Playwright)
ddev exec "cd tests/e2e && npm install"  # First time only
ddev typo3:reset
ddev playwright test --dir=tests/e2e --project=sqlite

# Installation on a host that only has php-cgi, needs Docker and the built PHAR
tests/php-cgi/run.sh

# Static analysis
ddev composer run phpstan
```

## Contributing

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request


## Notes and quirks

* IONOS: php.ini
    ```
    sys_temp_dir= "/var/tmp"
    upload_tmp_dir = "/var/tmp"
    session.save_path = "/var/tmp"
    memory_limit = 256M
    error_reporting = E_ALL;
    log_errors = On;
    display_errors = Off;
    error_log = "/home/www/log/php_errors.log"
    ```

## License

GPL-2.0-or-later

## Credits

Built with ❤️
