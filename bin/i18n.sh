#!/bin/sh

# Output colorized strings
#
# Color codes:
# 0 - black
# 1 - red
# 2 - green
# 3 - yellow
# 4 - blue
# 5 - magenta
# 6 - cian
# 7 - white
output() {
	echo "$(tput setaf "$1")$2$(tput sgr0)"
}

wp i18n make-pot ./ ./i18n/languages/shiptastic-for-woocommerce.pot --ignore-domain --exclude="assets/,release/,node_modules/,plugins/"

# Plugins maintained within the monorepo (plugins/*) keep their own text domain and POT file. Translations of plugins
# available on wordpress.org are managed via translate.wordpress.org.
for PLUGIN in $(php bin/plugin-info.php --list); do
	PLUGIN_DIR="./plugins/$PLUGIN"
	PLUGIN_TEXT_DOMAIN=$(php bin/plugin-info.php "$PLUGIN" text-domain)

	output 3 "Updating POT file of plugins/$PLUGIN..."

	mkdir -p "$PLUGIN_DIR/i18n/languages"
	wp i18n make-pot "$PLUGIN_DIR" "$PLUGIN_DIR/i18n/languages/$PLUGIN_TEXT_DOMAIN.pot" --slug="$PLUGIN_TEXT_DOMAIN" --domain="$PLUGIN_TEXT_DOMAIN" --exclude="assets/,.github,vendor/,node_modules/,build/,tests/,bin/" || exit 1
done

# Run composer update to make sure POT file paths are being updated
composer update