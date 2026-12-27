#!/usr/bin/env bash
set -euo pipefail
forms="$RUNNER_TEMP/forms"
temp="$RUNNER_TEMP/regression"
mkdir -m 700 "$temp"
run_php() { php -d disable_functions=mail -d sendmail_path=/bin/false -d allow_url_fopen=0 -d zend.exception_ignore_args=1 "$@"; }
run_php -r '
if (PHP_VERSION_ID < 80300 || PHP_INT_SIZE !== 8 || !in_array("aes-256-gcm",openssl_get_cipher_methods(),true)) exit(1);
foreach (["sodium","openssl","sqlite3","fileinfo","mysqli","intl","mbstring"] as $ext)
    if(!extension_loaded($ext)) throw new RuntimeException("Missing ".$ext);
echo "PHP ",PHP_VERSION," 64-bit, ",OPENSSL_VERSION_TEXT,", Sodium ",SODIUM_LIBRARY_VERSION,PHP_EOL;'
find yt-news "$forms/yt-forms" -name '*.php' -print0 | xargs -0 -n1 php -l > "$temp/syntax"
test "$(grep -c 'No syntax errors' "$temp/syntax")" = 167
echo "PASS 167 PHP files parsed"
for header in 0.1.0-alpha.131 1.0.0-beta.1 1.0.0-rc.1 1.0.0-rc.2 1.0.0-rc.3 1.0.0-rc.4 1.0.0-rc.5 1.0.0-rc.6 1.0.0-rc.7 1.0.0 invalid 1.0.0-alpha.131-extra '' ; do
    run_php tests/editor/release-controls.php "$header"
done
for t in profile languages campaign-articles newsletter-elements newsletter-body newsletter-projection newsletter-presets subscription-templates forms-signup forms-confirmation newsletter-token paired-tokens group-messages dispatch-services group-history; do
    run_php "tests/editor/$t.php" > "$temp/$t"
    if [[ $t == forms-confirmation || $t == group-messages ]]; then
        grep -qx 'Using the plugin token implementation' "$temp/$t"
    fi
    if [[ "$t" == newsletter-elements ]]; then grep -q '^PASS ' "$temp/$t"; fi
    echo "$t $(grep -c '^PASS ' "$temp/$t") passed"
done
run_php tests/editor/forms-signup.php "$forms/yt-forms" > "$temp/pair"
test "$(grep -c '^PASS ' "$temp/pair")" = 15
echo "PASS 15 paired submissions"
cd "$forms"
python3 -B tests/translations-test.py
for js in editor editor-locale subscription-editor subscription-save; do
    node "tests/$js-test.cjs"
done
total=0
for f in tests/*-test.php; do
    if [[ $f == tests/builder-test.php ]]; then echo "SKIP licensed Builder test"; continue; fi
    name=$(basename "$f" -test.php)
    run_php "$f" > "$temp/f-$name"
    count=$(grep -c '^PASS ' "$temp/f-$name")
    echo "$name $count passed"
    total=$((total+count))
done
test "$total" = 1092
for t in actions conditions copy notification-export spam turnstile uploads; do
    head -n 90 "$temp/f-$t" | cmp "$temp/f-contact" -
done
echo 'PASS 462 distinct Forms checks'
echo 'ac796a77b6c90a4dffaadedef59a21d82d209053ce84542fd7a90ad88e7539f7  downloads/YT_Forms_1.0.0.zip' | sha256sum -c -
unzip -q downloads/YT_Forms_1.0.0.zip -d "$temp/old"
run_php tests/upgrade/forms-upgrade.php issue "$temp/old/yt-forms" |
    run_php tests/upgrade/forms-upgrade.php read yt-forms > "$temp/upgrade"
test "$(grep -c '^PASS ' "$temp/upgrade")" = 16
echo 'PASS 16 upgrade and endpoint checks'
