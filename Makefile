# This file is licensed under the Affero General Public License version 3 or
# later. See the COPYING file.
#
# Thin wrapper around the shared Makefile of the build-system submodule,
# only the app-specific settings and rules live here.

SRCDIR = .
ABSSRCDIR = $(CURDIR)
DEV_LIB_DIR = $(ABSSRCDIR)/dev-scripts/lib

MAKEFILE_DEP = Makefile

APP_DEV_SETUP_DEPS = ts-app-config
APP_MOSTLYCLEAN_FILES = wrapper-build-hash
TIDE_ENTRY = $(SRCDIR)/src/main.ts

# The shared defaults name "composer" and "config" which this app does not
# ship, so the list is given explicitly. templates/ is added by the
# optional files of the shared Makefile.
APPSTORE_FILES =\
 appinfo\
 css\
 js\
 img\
 l10n\
 lib\
 vendor\
 vendor-wrapped\
 CHANGELOG.md\
 COPYING\
 README.md

# the Vue components of the app are bundled from the sources of the
# node module, too
JS_FILES_EXTRA = $(shell if [ -d "$(ABSSRCDIR)/node_modules/@rotdrop/nextcloud-vue-components" ]; then find $(ABSSRCDIR)/node_modules/@rotdrop/nextcloud-vue-components \( -name "*.js" -o -name "*.vue" -o -name "*.ts" \); fi)

# Use the locked PHP development tools of the shared build-system, except
# for PHPUnit which needs app-specific dependencies (see below).
SHARED_VENDOR_BIN = 1
PHPUNIT = $(ABSSRCDIR)/vendor-bin/phpunit/vendor/bin/phpunit

ORM_CLI = $(PHP) $(SRCDIR)/dev-scripts/orm-cmd.php

include $(DEV_LIB_DIR)/makefile/app.mk

include $(DEV_LIB_DIR)/makefile/phpunit.mk
include $(DEV_LIB_DIR)/makefile/phpdoc.mk

toolkit-l10n: $(SCOPED_VENDOR_DIR)/autoload.php
vue-components-l10n: node_modules

###############################################################################
#
# OpenAPI specification

# The extractor cannot digest the full appinfo/routes.php with its
# non-OCS web controllers. Therefore it is run on a scratch app directory
# with an empty route list; the routes are found from the route attributes of
# the controllers which carry an OpenAPI attribute.
openapi: $(OPENAPI_EXTRACTOR) $(SCOPED_VENDOR_DIR)/autoload.php ## Generates openapi.json from the annotated controllers
	tmpdir=$$(mktemp -d) && trap 'rm -rf "$$tmpdir"' EXIT \
	&& mkdir "$$tmpdir/appinfo" \
	&& cp $(ABSSRCDIR)/appinfo/info.xml "$$tmpdir/appinfo/" \
	&& echo '<?php return [ "routes" => [] ];' > "$$tmpdir/appinfo/routes.php" \
	&& ln -s $(ABSSRCDIR)/lib "$$tmpdir/lib" \
	&& cd "$$tmpdir" \
	&& OPENAPI_APP_DIR=$(ABSSRCDIR) $(PHP) -d auto_prepend_file=$(ABSSRCDIR)/dev-scripts/openapi-prepend.php \
	  $(OPENAPI_EXTRACTOR) \
	&& cp "$$tmpdir/openapi.json" $(ABSSRCDIR)/openapi.json
.PHONY: openapi

OPENAPI_BRANCH ?= chore/update-openapi

commit-openapi: openapi ## Regenerates openapi.json and opens a draft pull request (no-op if unchanged)
	if git diff --quiet HEAD -- openapi.json; then\
	  echo "openapi.json is unchanged, nothing to do.";\
	else\
	  base=$$(git rev-parse --abbrev-ref HEAD) && \
	  git checkout -B "$(OPENAPI_BRANCH)" && \
	  git commit -m "chore(openapi): update openapi.json" -- openapi.json && \
	  git push --force-with-lease -u origin "$(OPENAPI_BRANCH)" && \
	  { gh pr create --draft --base "$$base" --head "$(OPENAPI_BRANCH)" \
	      --title "chore(openapi): update openapi.json" \
	      --body "Automated regeneration of openapi.json." \
	    || echo "A pull request for $(OPENAPI_BRANCH) may already exist."; }; \
	  status=$$?; git checkout "$$base"; exit $$status;\
	fi
.PHONY: commit-openapi

###############################################################################
#
# PHPUnit

vendor-bin/phpunit/composer.lock: vendor-bin/phpunit/composer.json
	$(COMPOSER) bin phpunit update

$(PHPUNIT): composer.lock vendor-bin/phpunit/composer.lock
	$(COMPOSER) bin phpunit install

phpunit-server: $(PHPUNIT_DEPS) ## Runs the PHP tests which need a Nextcloud server (database and app container)
	$(PHP) $(PHPCOVERAGE) $(PHPUNIT) -c phpunit.server.xml --no-coverage --display-all-issues
.PHONY: phpunit-server

# The phpunitfilter target comes from phpunit.mk. Use
# PHPUNIT_CONFIG=phpunit.server.xml for the tests needing a server.

orm-clear-cache: $(ABSSRCDIR)/vendor
	$(ORM_CLI) orm:clear-cache:metadata
.PHONY: orm-clear-cache

.PHONY: verifydb
verifydb: $(ABSSRCDIR)/vendor orm-clear-cache
	$(ORM_CLI) orm:validate-schema

###############################################################################
#
# START DOCS

# The default of phpdoc -Playout=smetana sometimes errors out, here it
# seems to work ...
PHPDOC_PLANTUML_ARGUMENTS = -Playout=smetana
# The plantuml default layout engine dot takes a huge amount of time,
# more than 2 hours ...
PHPDOC_PLANTUML_TIMEOUT_SECONDS = 120
# The shared default is to disable graphs, but they work here.
PHPDOC_GRAPHS = true
PHPDOC_PREREQ_TARGET = composer

doc: phpdoc ## Build the documentation. May take a long time
.PHONY: doc
