#!/bin/sh
# Sets up WordPress, WooCommerce and the invented goods. Safe to run again.
set -eu
cd /var/www/html

wp core is-installed || wp core install --url="$SHOP_URL" --title="Beta Shop" --admin_user=shopleitung \
	--admin_password="$ADMIN_PASSWORD" --admin_email=shop.beta@example.test --skip-email

# The language files come from wordpress.org. Without them the shop runs in English.
wp language core install de_DE --activate || echo "Deutsche Sprachdateien fehlen, der Shop bleibt vorerst englisch."

wp plugin is-installed woocommerce || wp plugin install \
	"${WOOCOMMERCE_PACKAGE:-https://github.com/woocommerce/woocommerce/releases/download/$WOOCOMMERCE_VERSION/woocommerce.zip}"
wp plugin activate woocommerce gtb-checkout
wp language plugin install woocommerce de_DE || true

wp rewrite structure '/%postname%/' --hard
wp eval-file /setup/setup.php
wp rewrite flush --hard
