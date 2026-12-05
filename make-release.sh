#!/usr/bin/env bash
# Bygger Helpdesk_<version>.zip (mappen i zip-filen heter helpdesk) från ./helpdesk.
# Versionen läses från helpdesk/src/bootstrap.php.
set -euo pipefail
cd "$(dirname "$0")"

VERSION=$(grep -o "APP_VERSION', '[0-9.]*" helpdesk/src/bootstrap.php | grep -o "[0-9.]*$")
ZIP="Helpdesk_${VERSION}.zip"

rm -f "$ZIP"
zip -qr "$ZIP" helpdesk \
    -x 'helpdesk/config.php' \
    -x 'helpdesk/storage/attachments/*' \
    -x 'helpdesk/storage/backups/*' \
    -x 'helpdesk/storage/update_tmp/*' \
    -x 'helpdesk/storage/maintenance.flag' \
    -x '*.log'

# Tomma mappar som ska finnas med
zip -q "$ZIP" helpdesk/storage/attachments/.gitkeep

echo "$ZIP"
