# SPDX-FileCopyrightText: 2026 pierrearma
# SPDX-License-Identifier: AGPL-3.0-or-later

app_name := $(shell sed -n 's:.*<id>\(.*\)</id>.*:\1:p' appinfo/info.xml | head -n 1)
version := $(shell sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml | head -n 1)
build_dir := build
artifact := $(build_dir)/artifacts/$(app_name)-$(version).tar.gz

.PHONY: all l10n build check-manifest test lint appstore clean

all: l10n build

l10n:
	node scripts/sync-l10n.mjs

build: l10n
	npm ci
	npm run build

check-manifest:
	mkdir -p $(build_dir)
	curl -sSfo $(build_dir)/info.xsd https://apps.nextcloud.com/schema/apps/info.xsd
	xmllint --noout --schema $(build_dir)/info.xsd appinfo/info.xml

test:
	composer test:unit

lint:
	composer psalm
	composer cs:check

appstore: check-manifest build
	rm -rf $(build_dir)/$(app_name)
	mkdir -p $(build_dir)/artifacts $(build_dir)/$(app_name)
	rsync -a --exclude-from=.nextcloudignore ./ $(build_dir)/$(app_name)/
	tar -czf $(artifact) -C $(build_dir) $(app_name)
	@echo "$(artifact)"
	@tar -tzf $(artifact) | grep -cE '\.(php|mjs|css|xml|json|js|svg)$$' | xargs printf '%s runtime files packaged\n'

clean:
	rm -rf $(build_dir) node_modules vendor
