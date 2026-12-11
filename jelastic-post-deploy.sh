#!/bin/sh
set -eu

export APP_ENV=prod
export APP_DEBUG=0

cd /var/www/webroot/ROOT

# Install dependencies (composer post-install-cmd triggers importmap:install,
# which downloads vendor JS into assets/vendor/)
composer install --no-dev --optimize-autoloader

# Clear cache and build frontend assets
php bin/console cache:clear
php bin/console assets:install
php bin/console sass:build
php bin/console asset-map:compile
