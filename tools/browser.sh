#!/bin/bash
# Start database en PHP-server (http://127.0.0.1:8081), schrijft inlogcookies naar $OBC_WORK/cookies.json
# (gebruiker: OBC_USER, standaard admin) en draait een Playwright-script.
WORK="${OBC_WORK:-$HOME/obc-env}"
pgrep mariadbd >/dev/null || (setsid nohup mysqld_safe --user=mysql >/tmp/mysqld.log 2>&1 < /dev/null &)
for i in $(seq 1 30); do mysql -uwp -pwp -e "select 1" wpobc >/dev/null 2>&1 && break; sleep 1; done
if ! curl -s -o /dev/null http://127.0.0.1:8081/; then (setsid nohup php -S 127.0.0.1:8081 -t "$WORK/wpobc" > /tmp/phpobc.log 2>&1 < /dev/null &); fi
for i in $(seq 1 30); do curl -s -o /dev/null http://127.0.0.1:8081/ && break; sleep 0.5; done
HTTP_HOST=127.0.0.1:8081 php "$WORK/cookies.php" "${OBC_USER:-admin}" 2>/dev/null > "$WORK/cookies.json"
OBC_COOKIES="$WORK/cookies.json" python3 "$@"
