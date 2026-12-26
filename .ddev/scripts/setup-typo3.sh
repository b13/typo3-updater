#!/usr/bin/env bash
# Resets the TYPO3 instance in Build/ to a fresh install of the TYPO3 major in TYPO3_VERSION
# (.ddev/.env, default 13), and installs this checkout as a global Composer plugin.
# Runs on every "ddev start".
set -euo pipefail

ROOT=/var/www/html
BUILD="${ROOT}/Build"
VERSION="${TYPO3_VERSION:-13}"
TEMPLATE="${ROOT}/.ddev/typo3/composer-${VERSION}.json"
ADMIN_USER=admin
ADMIN_PASS='Password.1'

if [ ! -f "${TEMPLATE}" ]; then
    echo "TYPO3_VERSION=${VERSION} is not supported, use one of: $(cd "${ROOT}/.ddev/typo3" && ls composer-*.json | sed 's/composer-\(.*\)\.json/\1/' | tr '\n' ' ')" >&2
    exit 1
fi

echo "--- typo3-updater as global Composer plugin"
composer global config --quiet allow-plugins.b13/typo3-updater true
composer global config --quiet repositories.typo3-updater '{"type": "path", "url": "/var/www/html", "options": {"symlink": true}}'
composer global require --quiet --no-interaction 'b13/typo3-updater:*@dev'

echo "--- reset Build/ to TYPO3 ${VERSION}"
# fileadmin may be a mount (DDEV upload_dirs), so only its contents go
mkdir -p "${BUILD}/public"
find "${BUILD}" -mindepth 1 -maxdepth 1 ! -name public -exec rm -rf {} +
find "${BUILD}/public" -mindepth 1 -maxdepth 1 ! -name fileadmin -exec rm -rf {} +
[ -d "${BUILD}/public/fileadmin" ] && find "${BUILD}/public/fileadmin" -mindepth 1 -delete
cp "${TEMPLATE}" "${BUILD}/composer.json"
composer install --working-dir="${BUILD}" --no-interaction --no-progress

echo "--- database"
mysql -h db -u root -proot -e "DROP DATABASE IF EXISTS db; CREATE DATABASE db;"
cd "${BUILD}"
if [ "${VERSION}" -lt 12 ]; then
    # TYPO3 11 has no "typo3 setup"
    vendor/bin/typo3cms install:setup --no-interaction --force \
        --database-driver=mysqli --database-host-name=db --database-port=3306 --database-name=db \
        --database-user-name=db --database-user-password=db --use-existing-database \
        --admin-user-name="${ADMIN_USER}" --admin-password="${ADMIN_PASS}" \
        --site-name="TYPO3 ${VERSION}" --site-setup-type=no --web-server-config=none
else
    vendor/bin/typo3 setup --no-interaction --force \
        --driver=mysqli --host=db --port=3306 --dbname=db --username=db --password=db \
        --admin-username="${ADMIN_USER}" --admin-user-password="${ADMIN_PASS}" \
        --admin-email=typo3@example.com --project-name="TYPO3 ${VERSION}" --server-type=other
fi
mkdir -p config/system
cp "${ROOT}/.ddev/typo3/additional.php" config/system/additional.php
if [ -f public/typo3conf/LocalConfiguration.php ]; then
    cp "${ROOT}/.ddev/typo3/additional.php" public/typo3conf/AdditionalConfiguration.php
fi

echo
echo "TYPO3 $(composer show --no-ansi typo3/cms-core | sed -n 's/^versions : \* //p'): ${DDEV_PRIMARY_URL}/typo3/  (${ADMIN_USER} / ${ADMIN_PASS})"
echo "Try the updater: ddev typo3-updater core:update ^$((VERSION + 1)) --dry-run"
