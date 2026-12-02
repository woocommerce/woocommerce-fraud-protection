#!/usr/bin/env bash
#
# Install WordPress test environment.
#
# Usage: ./install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version] [wc-version] [skip-database-creation]
#

if [ $# -lt 3 ]; then
	echo "Usage: $0 <db-name> <db-user> <db-pass> [db-host] [wp-version] [wc-version] [skip-database-creation]"
	exit 1
fi

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=${4-localhost}
WP_VERSION=${5-latest}
WC_VERSION=${6-latest}
SKIP_DB_CREATE=${7-false}

TMPDIR=${TMPDIR-/tmp}
TMPDIR=$(echo $TMPDIR | sed -e "s/\/$//")
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress/}
SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)

# WP-CLI 3.0 skips the cron run after WooCommerce is installed, and the first
# command after it then prints nothing, so the WooCommerce version can't be read.
# Update this version on purpose, after the install works with the new one.
WP_CLI_VERSION=2.12.0
WP_CLI_PHAR="$TMPDIR/wp-cli-$WP_CLI_VERSION.phar"

download() {
	if [ $(which curl) ]; then
		curl -sL "$1" > "$2";
	elif [ $(which wget) ]; then
		wget -nv -O "$2" "$1"
	fi
}

wp() {
	WORKING_DIR="$PWD"
	cd "$WP_CORE_DIR"

	if [ ! -f "$WP_CLI_PHAR" ]; then
		# Keep the phar only when the download succeeds, so a failed download is retried on the next run.
		if ! curl -fsSL -o "$WP_CLI_PHAR.part" "https://github.com/wp-cli/wp-cli/releases/download/v$WP_CLI_VERSION/wp-cli-$WP_CLI_VERSION.phar"; then
			rm -f "$WP_CLI_PHAR.part"
			echo "Could not download WP-CLI $WP_CLI_VERSION." >&2
			exit 1
		fi
		mv "$WP_CLI_PHAR.part" "$WP_CLI_PHAR"
	fi
	php "$WP_CLI_PHAR" "$@"

	cd "$WORKING_DIR"
}

get_db_connection_flags() {
	# parse DB_HOST for port or socket references
	local DB_HOST_PARTS=(${DB_HOST//\:/ })
	local DB_HOSTNAME=${DB_HOST_PARTS[0]};
	local DB_SOCK_OR_PORT=${DB_HOST_PARTS[1]};
	local EXTRA_FLAGS=""

	if ! [ -z $DB_HOSTNAME ] ; then
		if [ $(echo $DB_SOCK_OR_PORT | grep -e '^[0-9]\{1,\}$') ]; then
			EXTRA_FLAGS=" --host=$DB_HOSTNAME --port=$DB_SOCK_OR_PORT --protocol=tcp"
		elif ! [ -z $DB_SOCK_OR_PORT ] ; then
			EXTRA_FLAGS=" --socket=$DB_SOCK_OR_PORT"
		elif ! [ -z $DB_HOSTNAME ] ; then
			EXTRA_FLAGS=" --host=$DB_HOSTNAME --protocol=tcp"
		fi
	fi

	echo "--user=$DB_USER --password=$DB_PASS $EXTRA_FLAGS";
}

wait_db() {
	local MYSQLADMIN_FLAGS=$(get_db_connection_flags)
	local WAITS=0

	set +e
	mysqladmin status $MYSQLADMIN_FLAGS > /dev/null 2>&1
	while [[ $? -ne 0 ]]; do
		((WAITS++))
		if [ $WAITS -ge 6 ]; then
			echo "Maximum database wait time exceeded"
			exit 1
		fi;
		echo "Waiting until the database is available..."
		sleep 5s
		mysqladmin status $MYSQLADMIN_FLAGS > /dev/null 2>&1
	done
	set -e
}

if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+\-(beta|RC)[0-9]+$ ]]; then
	WP_BRANCH=${WP_VERSION%\-*}
	WP_TESTS_TAG="branches/$WP_BRANCH"

elif [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
	WP_TESTS_TAG="branches/$WP_VERSION"
elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0-9]+ ]]; then
	if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
		# version x.x.0 means the first release of the major version, so strip off the .0 and download version x.x
		WP_TESTS_TAG="tags/${WP_VERSION%??}"
	else
		WP_TESTS_TAG="tags/$WP_VERSION"
	fi
elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
	WP_TESTS_TAG="trunk"
else
	# http serves a single offer, whereas https serves multiple. we only want one
	download http://api.wordpress.org/core/version-check/1.7/ /tmp/wp-latest.json
	grep '[0-9]+\.[0-9]+(\.[0-9]+)?' /tmp/wp-latest.json
	LATEST_VERSION=$(grep -o '"version":"[^"]*' /tmp/wp-latest.json | sed 's/"version":"//')
	if [[ -z "$LATEST_VERSION" ]]; then
		echo "Latest WordPress version could not be found"
		exit 1
	fi
	WP_TESTS_TAG="tags/$LATEST_VERSION"
fi
set -e

install_wp() {
	if [ -d $WP_CORE_DIR ]; then
		return;
	fi

	mkdir -p $WP_CORE_DIR

	wp core download --version=$WP_VERSION

	download https://raw.github.com/markoheijnen/wp-mysqli/master/db.php $WP_CORE_DIR/wp-content/db.php
}

configure_wp() {
	# portable in-place argument for both GNU sed and Mac OSX sed
	if [[ $(uname -s) == 'Darwin' ]]; then
		local ioption='-i.bak'
	else
		local ioption='-i'
	fi

	WP_SITE_URL="http://local.wordpress.test"
	wait_db

	if [[ ! -f "$WP_CORE_DIR/wp-config.php" ]]; then
		wp core config --dbname=$DB_NAME --dbuser=$DB_USER --dbpass=$DB_PASS --dbhost=$DB_HOST --dbprefix=wptests_
	fi

	# MySQL default reporting level has changed in PHP 8.1, here we forcing it to be the same in all tested PHP versions
	sed $ioption -E "s/(Happy publishing.+)/\1\nmysqli_report(MYSQLI_REPORT_OFF);/" "$WP_CORE_DIR/wp-config.php"

	wp core install --url="$WP_SITE_URL" --title="Example" --admin_user=admin --admin_password=password --admin_email=info@example.com --skip-email
}

install_test_suite() {
	# portable in-place argument for both GNU sed and Mac OSX sed
	if [[ $(uname -s) == 'Darwin' ]]; then
		local ioption='-i.bak'
	else
		local ioption='-i'
	fi

	# set up testing suite if it doesn't yet exist
	if [ ! -d $WP_TESTS_DIR ]; then
		# set up testing suite
		mkdir -p $WP_TESTS_DIR
		svn co --quiet https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/includes/ $WP_TESTS_DIR/includes
		svn co --quiet https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/data/ $WP_TESTS_DIR/data
	fi

	if [ ! -f "$WP_TESTS_DIR/wp-tests-config.php" ]; then
		download https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php "$WP_TESTS_DIR"/wp-tests-config.php

		# MySQL default reporting level has changed in PHP 8.1, here we forcing it to be the same in all tested PHP versions
		sed $ioption -E "s/(youremptytestdbnamehere.+)/\1\nmysqli_report(MYSQLI_REPORT_OFF);/" "$WP_TESTS_DIR/wp-tests-config.php"

		# remove all forward slashes in the end
		WP_CORE_DIR=$(echo $WP_CORE_DIR | sed "s:/\+$::")
		sed $ioption "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR/':" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/youremptytestdbnamehere/$DB_NAME/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/yourusernamehere/$DB_USER/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/yourpasswordhere/$DB_PASS/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s|localhost|${DB_HOST}|" "$WP_TESTS_DIR"/wp-tests-config.php
	fi
}

install_db() {
	if [ ${SKIP_DB_CREATE} = "true" ]; then
		return 0
	fi

	wait_db
	local MYSQLADMIN_FLAGS=$(get_db_connection_flags)

	# drop database if exists
	set +e
	mysqladmin drop --force $DB_NAME $MYSQLADMIN_FLAGS &> /dev/null
	set -e

	# create database
	mysqladmin create $DB_NAME $MYSQLADMIN_FLAGS
}

install_woocommerce() {
	WC_INSTALL_EXTRA=''
	INSTALLED_WC_VERSION=$(wp plugin get woocommerce --field=version 2>/dev/null || echo "")

	if [[ $WC_VERSION == 'beta' ]] || [[ $WC_VERSION == 'rc' ]]; then
		# Get the latest non-trunk version number from the .org repo. This will usually be the latest release, beta, or rc.
		WC_VERSION=$(curl -s https://api.wordpress.org/plugins/info/1.0/woocommerce.json | grep -o '"version":"[^"]*' | sed 's/"version":"//' | head -1)
	fi

	if [[ -n $INSTALLED_WC_VERSION ]] && [[ $WC_VERSION == 'latest' ]]; then
		# WooCommerce is already installed, we just must update it to the latest stable version
		wp plugin update woocommerce
		wp plugin activate woocommerce
	else
		if [[ -n $INSTALLED_WC_VERSION ]] && [[ $INSTALLED_WC_VERSION != $WC_VERSION ]]; then
			# WooCommerce is installed but it's the wrong version, overwrite the installed version
			WC_INSTALL_EXTRA+=" --force"
		fi
		if [[ $WC_VERSION != 'latest' ]] && [[ $WC_VERSION != 'beta' ]]; then
			WC_INSTALL_EXTRA+=" --version=$WC_VERSION"
		fi
		wp plugin install woocommerce --activate$WC_INSTALL_EXTRA
	fi

	# Run cron to ensure database tables are installed
	wp cron event run --due-now
}

install_dummy_gateway() {
	# Install WooCommerce Dummy Gateway for testing payments
	DUMMY_GATEWAY_URL="https://github.com/woocommerce/woocommerce-gateway-dummy/releases/download/1.10.0/woocommerce-gateway-dummy.zip"
	DUMMY_GATEWAY_ZIP="$TMPDIR/woocommerce-gateway-dummy.zip"

	if [ ! -d "$WP_CORE_DIR/wp-content/plugins/woocommerce-gateway-dummy" ]; then
		echo "Installing WooCommerce Dummy Gateway..."
		download "$DUMMY_GATEWAY_URL" "$DUMMY_GATEWAY_ZIP"
		unzip -q "$DUMMY_GATEWAY_ZIP" -d "$WP_CORE_DIR/wp-content/plugins/"
		wp plugin activate woocommerce-gateway-dummy
	fi
}

overlay_wc_test_framework() {
	# The WooCommerce plugin distributed on wordpress.org (and its git tag
	# archives) excludes the test framework: WooCommerce marks tests/ as
	# export-ignore in .gitattributes. Our PHPUnit bootstrap requires that
	# framework, so pull just the tests/ tree from the matching source tag with a
	# shallow, sparse, blobless clone (git clone ignores export-ignore) and
	# overlay it onto the installed plugin.
	local wc_plugin_dir="$WP_CORE_DIR/wp-content/plugins/woocommerce"

	if [ -f "$wc_plugin_dir/tests/legacy/framework/class-wc-unit-test-case.php" ]; then
		# Already a source checkout that ships tests/; nothing to overlay.
		return
	fi

	local wc_version
	wc_version=$(wp plugin get woocommerce --field=version 2>/dev/null || echo "")
	if [ -z "$wc_version" ]; then
		echo "Could not determine installed WooCommerce version; cannot overlay test framework." >&2
		exit 1
	fi

	"$SCRIPT_DIR/install-wc-test-framework.sh" "$wc_plugin_dir" "$wc_version"
}

install_wp
install_db
configure_wp
install_test_suite
install_woocommerce
overlay_wc_test_framework
install_dummy_gateway
