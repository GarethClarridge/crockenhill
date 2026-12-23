#!/bin/bash
set -e

# Fix ownership on Docker-mounted volumes (created as root)
# storage/app/livestream is PERMANENT: original uploaded recordings, which are
# not moving to Spaces. A root-owned volume here is a silent upload failure.
chown -R www:www /var/www/html/storage/app/temp \
                 /var/www/html/storage/app/livewire-tmp \
                 /var/www/html/storage/app/public \
                 /var/www/html/storage/app/livestream \
                 /var/www/html/storage/logs

chmod -R 775 /var/www/html/storage/app/temp \
             /var/www/html/storage/app/livewire-tmp \
             /var/www/html/storage/app/public \
             /var/www/html/storage/app/livestream \
             /var/www/html/storage/logs

# Keep both roots private without changing individual file permissions on every boot.
chown www:www /var/www/html/storage/app/private
chmod 700 /var/www/html/storage/app/private
chown www:www /var/www/html/storage/app/private/historic-quarantine
chmod 700 /var/www/html/storage/app/private/historic-quarantine

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
