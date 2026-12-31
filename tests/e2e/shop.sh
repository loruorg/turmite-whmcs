#!/usr/bin/env bash
# A WHMCS for the end-to-end tests, on a Linux host with Docker. All containers use the host network.
#
#   shop.sh image       build the PHP image
#   shop.sh up          install WHMCS with demo data
#   shop.sh deploy      unpack dist/turmite.zip into it
#   shop.sh down        remove the containers and their data
#
# WHMCS is not free software, so this repository has no copy of it:
#   WHMCS_DIR           the unpacked folder `whmcs` of a full package
#   WHMCS_LICENSE_FILE  a file with the license key. A license is for one installation at a time.
# Settings: SHOP_NAME (default tm-whmcs), SHOP_PORT (default 18650). MariaDB gets the next port.
set -euo pipefail

NAME=${SHOP_NAME:-tm-whmcs}
PORT=${SHOP_PORT:-18650}
IMAGE=${SHOP_IMAGE:-tm-whmcs-php}
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)

case ${1:-} in
image) docker build --network host -t "$IMAGE" "$HERE" ;;
up)
	: "${WHMCS_DIR:?the unpacked folder whmcs of a full package}" "${WHMCS_LICENSE_FILE:?a file with the license key}"
	"$0" down
	docker run -d --label fleet=1 --name "$NAME-db" --network host --tmpfs /var/lib/mysql -e MARIADB_ROOT_PASSWORD=shop -e MARIADB_DATABASE=whmcs \
		mariadb:11.4 --port=$((PORT + 1)) --bind-address=127.0.0.1 --innodb-flush-log-at-trx-commit=0 --sql-mode=NO_ENGINE_SUBSTITUTION >/dev/null
	docker run -d --label fleet=1 --name "$NAME" --network host --entrypoint sh "$IMAGE" -c \
		"sed -i 's/^Listen 80\$/Listen 127.0.0.1:$PORT/' /etc/apache2/ports.conf; sed -i 's/:80>/:$PORT>/' /etc/apache2/sites-available/*.conf
		echo 'ServerName localhost' >>/etc/apache2/apache2.conf; exec apache2-foreground" >/dev/null
	tar -C "$WHMCS_DIR" -cf - . | docker exec -i "$NAME" tar -xf - -C /var/www/html
	docker exec "$NAME" chown -R www-data:www-data .
	# The license is for one address, and the command line takes it from the host name.
	docker exec "$NAME" sh -c 'sed "s/^127\.0\.1\.1/127.0.0.1/" /etc/hosts >/tmp/hosts && cat /tmp/hosts >/etc/hosts'
	for _ in $(seq 60); do
		docker exec "$NAME-db" mariadb -h127.0.0.1 -P$((PORT + 1)) -uroot -pshop -e 'select 1' whmcs >/dev/null 2>&1 && break
		sleep 1
	done
	docker exec -i "$NAME" sh -c 'cat >/tmp/license' <"$WHMCS_LICENSE_FILE"
	docker exec -i "$NAME" env PORT="$PORT" php <"$HERE/install.php"
	docker exec "$NAME" rm -rf install
	docker exec "$NAME" chown -R www-data:www-data .
	docker exec -i -u www-data "$NAME" env PORT="$PORT" php <"$HERE/seed.php"
	;;
deploy)
	docker cp -q "$ROOT/dist/turmite.zip" "$NAME:/tmp/turmite.zip"
	docker exec "$NAME" sh -c 'rm -rf modules/gateways/turmite modules/gateways/turmite.php modules/gateways/callback/turmite.php && unzip -q -o /tmp/turmite.zip -d . && chown -R www-data:www-data modules/gateways'
	;;
down) docker rm -fv "$NAME" "$NAME-db" >/dev/null 2>&1 || true ;;
*)
	sed -n '2,13p' "$0"
	exit 2
	;;
esac
