#!/bin/bash
# Runs the tests against a fresh, throwaway install. Needs PHP 8.1+, Python 3 and openssl.
#   tests/run.sh             the server tests
#   tests/run.sh extras      the dashboard, people and stock
#   tests/run.sh money       tax and invoices
#   tests/run.sh bookings    opening hours, held times and fees up front
#   tests/run.sh attacks     attacks from the security reviews
#   tests/run.sh browser     the same install driven in a real browser (needs: pip install playwright)
#   ORT_PHP=8.1 tests/run.sh   the same tests on Apache with that PHP version (needs Docker)
cd "$(dirname "$0")" || exit 1
export ORT_TEST=/tmp/ort-test ORT_CERT=/tmp/ort-test
rm -rf $ORT_TEST; mkdir -p $ORT_TEST
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost -addext "subjectAltName=DNS:localhost" -keyout $ORT_TEST/key.pem -out $ORT_TEST/cert.pem 2>/dev/null
export ORT_CONFIG=$ORT_TEST/config.php ORT_STRIPE=http://127.0.0.1:8096 ORT_TURNSTILE=http://127.0.0.1:8096/turnstile ORT_CA=$ORT_TEST/cert.pem PHP_CLI_SERVER_WORKERS=8
sed "s/'setup_code' => ''/'setup_code' => 'open-sesame-123'/" ../repairs/config.sample.php > $ORT_CONFIG
python3 fakes.py > $ORT_TEST/fakes.log 2>&1 & A=$!
printf '#!/bin/sh\n(echo "args: $*"; cat) > %s/sendmail.txt\n' $ORT_TEST > $ORT_TEST/sendmail.sh; chmod 755 $ORT_TEST/sendmail.sh
INI="sys_temp_dir=$ORT_TEST sendmail_path=$ORT_TEST/sendmail.sh display_errors=0 log_errors=1 error_log=$ORT_TEST/php.log upload_max_filesize=20M post_max_size=22M"
if [ -n "$ORT_PHP" ]; then
  R=$(realpath ..); chmod 777 $ORT_TEST; chmod 666 $ORT_CONFIG; touch $ORT_TEST/php.log; chmod 666 $ORT_TEST/php.log
  printf 'Listen 8095\n<VirtualHost *:8095>\nDocumentRoot %s/repairs\n<Directory %s/repairs>\nAllowOverride All\nRequire all granted\n</Directory>\n</VirtualHost>\n' "$R" "$R" > $ORT_TEST/apache.conf
  tr ' ' '\n' <<< "$INI" > $ORT_TEST/php.ini; echo > $ORT_TEST/ports.conf
  docker run -d --rm --name ort-test --network host -v "$R:$R:ro" -v $ORT_TEST:$ORT_TEST -v $ORT_TEST/apache.conf:/etc/apache2/sites-enabled/000-default.conf:ro -v $ORT_TEST/ports.conf:/etc/apache2/ports.conf:ro \
    -v $ORT_TEST/php.ini:/usr/local/etc/php/conf.d/test.ini:ro -e ORT_CONFIG -e ORT_STRIPE -e ORT_TURNSTILE -e ORT_CA "php:$ORT_PHP-apache" > /dev/null || exit 1
  stop() { docker stop -t 1 ort-test > /dev/null; }
  for i in $(seq 40); do curl -s -o /dev/null http://127.0.0.1:8095/ && break; sleep 0.5; done
else
  setsid php $(printf -- '-d %s ' $INI) -S 127.0.0.1:8095 -t ../repairs > $ORT_TEST/server.log 2>&1 & B=$!
  stop() { kill -- -$B 2> /dev/null; }
fi
trap 'kill $A 2> /dev/null; stop' EXIT
sleep 1
python3 test_${1:-server}.py
