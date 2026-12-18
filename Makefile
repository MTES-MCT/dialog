.PHONY: assets
.SILENT: data/aires_de_stockage.php

# Allow non-Docker overrides for CI.
BIN_SHELL = docker compose exec php
_SYMFONY = ${BIN_SHELL} symfony
BIN_PHP = ${BIN_SHELL} php
BIN_CONSOLE = ${_SYMFONY} console
BIN_COMPOSER = ${_SYMFONY} composer
BIN_NPM = ${BIN_SHELL} npm
BIN_NPX = ${BIN_SHELL} npx

# No TTY commands.
_DOCKER_EXEC_PHP_NO_TTY = docker compose exec -T php
_SYMFONY_NO_TTY = ${_DOCKER_EXEC_PHP_NO_TTY} symfony
BIN_PHP_NO_TTY = ${_DOCKER_EXEC_PHP_NO_TTY} php
BIN_CONSOLE_NO_TTY = ${_SYMFONY_NO_TTY} console

##
## ----------------
## General
## ----------------
##

all: help

help: ## Display this message
	@grep -E '(^[a-zA-Z0-9_\-\.]+:.*?##.*$$)|(^##)' Makefile | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[32m%-30s\033[0m %s\n", $$1, $$2}' | sed -e 's/\[32m## /[33m/'

install: build start install_deps dbinstall assets blog_install ## Bootstrap project

install_deps: ## Install dependencies
	make composer CMD="install -n --prefer-dist"
	$(BIN_NPM) ci
	$(BIN_NPX) playwright install chromium-headless-shell
	$(BIN_SHELL) chmod -R 777 public/storage

update_deps:
	make composer CMD="update"
	$(BIN_NPM) update

start: ## Start container
	docker compose up -d
	docker compose start

stop: ## Stop containers
	docker compose stop

ps: ## Display containers
	docker compose ps

restart: stop start ## Restart containers

build: ## Build containers
	docker compose build

rm: ## Remove containers
	make stop
	docker compose rm

##
## ----------------
## Database
## ----------------
##

dbinstall: ## Setup databases
	make dbmigrate
	make data_install
	make console CMD="doctrine:database:create --env=test --if-not-exists"
	make dbmigrate ARGS="--env=test"
	make metabase_migrate ARGS="--env=test"
	make data_install ARGS="--env=test"
	make dbfixtures

dbmigration: ## Generate new db migration
	${BIN_CONSOLE} doctrine:migrations:diff

dbmigrate: ## Run db migration
	${BIN_CONSOLE} doctrine:migrations:migrate -n --all-or-nothing ${ARGS}

createdb: ## Create branch db from dialog db
	docker compose exec database createdb -U dialog -T dialog dialog_${NAME}

usedb: ## Update .env.local files with branch DATABASE_URL
	@if [ -z ${NAME} ]; then\
		sed -i -r 's/^DATABASE_URL=.+/DATABASE_URL="postgresql:\/\/dialog:dialog@database:5432\/dialog"/' .env.local;\
		sed -i -r 's/^DATABASE_URL=.+/DATABASE_URL="postgresql:\/\/dialog:dialog@database:5432\/dialog"/' .env.test.local;\
	else\
		sed -i -r 's/^DATABASE_URL=.+/DATABASE_URL="postgresql:\/\/dialog:dialog@database:5432\/dialog_${NAME}"/' .env.local;\
		sed -i -r 's/^DATABASE_URL=.+/DATABASE_URL="postgresql:\/\/dialog:dialog@database:5432\/dialog_${NAME}"/' .env.test.local;\
	fi

dropdb: ## Remove branch db
	docker compose exec database dropdb --if-exists -U dialog dialog_${NAME}
	docker compose exec database dropdb --if-exists -U dialog dialog_${NAME}_test

listdb: ## Show local databases
	docker compose exec database psql -U dialog -c "\l"
	
bdtopo_reset: ## Reset BD TOPO database
	docker compose exec database dropdb --if-exists -U dialog dialog_bdtopo
	$(MAKE) bdtopo_create
	./tools/bdtopo_download_and_update --skip-download --url "postgresql://dialog:dialog@localhost:5432/dialog_bdtopo" --overwrite -y

bdtopo_create: ## Crée la base de donnée bdtopo
	docker compose exec database createdb -U dialog dialog_bdtopo
	$(MAKE) bdtopo_migrate ARGS="App\\\Infrastructure\\\Persistence\\\Doctrine\\\BdTopoMigrations\\\Version20250507085352"

bdtopo_migration: ## Generate new db migration for bdtopo
	${BIN_CONSOLE} doctrine:migrations:generate --configuration ./config/packages/bdtopo/doctrine_migrations.yaml

bdtopo_migrate: ## Run db migrations for bdtopo
	${BIN_CONSOLE} doctrine:migrations:migrate -n --all-or-nothing --configuration ./config/packages/bdtopo/doctrine_migrations.yaml ${ARGS}

bdtopo_setup_indexes: ## Create BD TOPO indexes, extensions, and functions
	${BIN_CONSOLE} app:bdtopo:setup_indexes ${ARGS}

bdtopo_update_local: ## Télécharge, concatène et importe la BD TOPO dans la base locale (mode archive locale, sans S3)
	./tools/bdtopo_download_and_update \
		--local-archive \
		--url "postgresql://dialog:dialog@localhost:5432/dialog_bdtopo" \
		--overwrite \
		-y \
		$$([ "$(SKIP_DOWNLOAD)" = "true" ] && echo "--skip-download") \
		$$([ "$(SKIP_IMPORT)" = "true" ] && echo "--skip-import") \
		$$([ "$(KEEP_ARCHIVES)" = "true" ] && echo "--keep-archives")

metabase_migration: ## Generate new migration for metabase
	${BIN_CONSOLE} doctrine:migrations:generate --configuration ./config/packages/metabase/doctrine_migrations.yaml

metabase_migrate: ## Run db migrations for metabase
	${BIN_CONSOLE} doctrine:migrations:migrate -n --all-or-nothing --configuration ./config/packages/metabase/doctrine_migrations.yaml ${ARGS}

dbshell: ## Connect to the database
	docker compose exec database psql postgresql://dialog:dialog@database:5432/dialog

dbfixtures: ## Load tests fixtures
	make console CMD="doctrine:fixtures:load --env=test -n --purge-with-truncate"

droptestdb: ## Drop test database
	make console CMD="doctrine:database:drop --env=test --force"

redisshell: ## Connect to the Redis container
	docker compose exec redis redis-cli

data_install: data_init ## Load data into database
	make console CMD="app:data:fr_city ${ARGS}"

data_init: data/fr_city.sql ## Initialize data sources

data_update: ## Update data sources
	rm -f data/fr_city.sql data/communes.json
	make data_init

data/fr_city.sql: data/communes.json
	${BIN_PHP} tools/mkfrcitysql.php ./data/communes.json ./data/fr_city.sql

data/communes.json:
	curl -L https://unpkg.com/@etalab/decoupage-administratif/data/communes.json > data/communes.json

data_bac_idf_import: # Import BAC-IDF decrees as regulation orders
	make console CMD="app:bac_idf:import ${ARGS}"

data/bac_idf/decrees.json: ## Create BAC-IDF decrees file
	./tools/bacidfinstall

data/aires_de_stockage.php:
	make --silent console CMD="app:storage_area:generate data/aires_de_stockage.csv" > data/aires_de_stockage.php
	make console CMD="doctrine:migrations:generate -n"
	@echo "Ajoutez le contenu du fichier PHP data/aires_de_stockage.php ci-dessus dans le up() de la nouvelle migration"

##
## ----------------
## Executable
## ----------------
##

composer: ## Run composer commands
	${BIN_COMPOSER} ${CMD}

console: ## Run console command
	${BIN_CONSOLE} ${CMD}

cc: ## Run clear cache command
	${BIN_CONSOLE} cache:clear

watch: ## Watch assets
	$(BIN_NPM) run watch

assets: ## Build assets
	$(BIN_NPM) run build

shell: ## Connect to the container
	docker compose exec php bash

##
## ----------------
## Quality
## ----------------
##

# Individual tools

phpstan: ## PHP Stan
	${BIN_PHP} ./vendor/bin/phpstan analyse -l 5 src

phpstan_no_tty: ## PHP Stan without TTY
	${BIN_PHP_NO_TTY} ./vendor/bin/phpstan analyse -l 5 src

php_lint: ## PHP linter
	${BIN_PHP} ./vendor/bin/php-cs-fixer fix -n ${ARGS}

php_lint_no_tty: ## PHP linter without TTY
	${BIN_PHP_NO_TTY} ./vendor/bin/php-cs-fixer fix -n ${ARGS}

twig_lint: ## Twig linter
	${BIN_CONSOLE} lint:twig -n templates/

twig_lint_no_tty: ## Twig linter without TTY
	${BIN_CONSOLE_NO_TTY} lint:twig -n templates/

security_check: ## Security checks
	${_SYMFONY} security:check

psr_lint: ## Check PSR autoloading
	${BIN_COMPOSER} dump-autoload --strict-psr

# All-in-one commands

check: ## Run checks
	make php_lint ARGS="--dry-run"
	make psr_lint
	make twig_lint
	make phpstan
	${BIN_CONSOLE} doctrine:schema:validate

husky: ## Husky pre-commit hook
	make php_lint_no_tty ARGS="--dry-run"
	make phpstan_no_tty
	make twig_lint_no_tty

format: php_lint ## Format code

##
## ----------------
## Tests
## ----------------
##

test: ## Run the test suite
	${BIN_PHP} ${OPTIONS} ./bin/phpunit ${ARGS}

test_cov: ## Run the test suite (with code coverage)
	make test OPTIONS="-d xdebug.mode=coverage" ARGS="${ARGS} --coverage-html coverage --coverage-clover coverage.xml"

test_unit: ## Run unit tests only
	${BIN_PHP} ./bin/phpunit --testsuite=Unit ${ARGS}

test_integration: ## Run integration tests only
	${BIN_PHP} ./bin/phpunit --testsuite=Integration ${ARGS}

test_reset_db: ## Reset test database and run the test suite
	$(MAKE) droptestdb
	$(MAKE) console CMD="doctrine:database:create --env=test --if-not-exists"
	$(MAKE) dbmigrate ARGS="--env=test"
	$(MAKE) metabase_migrate ARGS="--env=test"
	$(MAKE) data_install ARGS="--env=test"
	$(MAKE) dbfixtures

test_all: ## Run the test suite (with coverage)
	make test_cov

test_js: ## Run JS tests (Vitest)
	$(BIN_NPM) test

test_tools: ## Run Python tests of the tools/ scripts
	python3 -m unittest discover -b -s tools/tests -v

##
## ----------------
## Blog
## ----------------
##

blog_install: blog_install_deps blog_build ## Bootstrap blog

blog_install_deps: ## Install blog dependencies
	${BIN_NPM} run blog_install

blog_build: ## Build blog
	${BIN_NPM} run blog_build

##
## ----------------
## CI
## ----------------
##

ci: ## Run CI steps
	make install_deps
	make assets
	make dbinstall
	make dbfixtures
	make check
	make test_all
	make test_js

ci_eudonet_paris_import: ## Run CI steps for Eudonet Paris Import workflow
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel ${EUDONET_PARIS_IMPORT_APP} --host-url --port 10000 & ./tools/wait-for-it.sh 127.0.0.1:10000
	make console CMD="app:eudonet_paris:import"

ci_litteralis_import: ## Run CI steps for Litteralis Import workflow
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel dialog --host-url --port 10000 & ./tools/wait-for-it.sh 127.0.0.1:10000
	make console CMD="app:litteralis:import"

ci_litteralis_import_communication: ## Run CI steps for Litteralis Communication Import workflow
	make console CMD="app:litteralis:import-communication"

ci_bdtopo_migrate: ## Run CI steps for BD TOPO Migrate workflow
	make composer CMD="install -n --prefer-dist"
	make bdtopo_migrate

# Ouvre un tunnel Scalingo vers la base BD TOPO cible (BDTOPO_TARGET = 2025 par défaut, ou 2025_2),
# puis lance ./tools/bdtopo_download_and_update --url <tunnel> $(1), et referme le tunnel.
# On utilise `scalingo db-tunnel` directement car scalingodbtunnel nécessite Docker.
# --bind 0.0.0.0 : le conteneur gdal joint le tunnel via host.docker.internal (loopback non routé sous Linux).
define bdtopo_download_and_update_through_tunnel
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	if [ "$(BDTOPO_TARGET)" = "2025_2" ]; then \
		BDTOPO_APP="dialog-bdtopo-2025-2"; \
		SOURCE_URL="$$BDTOPO_2025_2_DATABASE_URL"; \
	else \
		BDTOPO_APP="dialog-bdtopo-2025"; \
		SOURCE_URL="$$BDTOPO_2025_DATABASE_URL"; \
	fi; \
	scalingo --app $$BDTOPO_APP db-tunnel --bind 0.0.0.0 -p 10002 DATABASE_URL > /dev/null 2>&1 & \
	TUNNEL_PID=$$!; \
	BDTOPO_TUNNEL_URL=$$(echo "$$SOURCE_URL" | sed 's|@[^/]*|@127.0.0.1:10002|'); \
	./tools/wait-for-it.sh 127.0.0.1:10002 && ./tools/bdtopo_download_and_update --url "$$BDTOPO_TUNNEL_URL" $(1); \
	EXIT_CODE=$$?; \
	kill $$TUNNEL_PID 2>/dev/null || true; \
	exit $$EXIT_CODE
endef

ci_bdtopo_prepare: ## BD TOPO Update (matrice) : extrait les geopackages cibles de l'archive IGN et les uploade sur S3, sans import
	# Étape 1 de la matrice : download IGN + extraction sélective + upload des geopackages et du manifest sur S3.
	# Aucun tunnel ni PHP nécessaire ici (pas d'import).
	# SKIP_DOWNLOAD=true : ne retélécharge rien, vérifie seulement que le manifest S3 d'un run précédent existe.
	./tools/bdtopo_download_and_update \
		--s3 \
		--skip-import \
		$$([ "$(SKIP_DOWNLOAD)" = "true" ] && echo "--skip-download") \
		$$([ "$(KEEP_ARCHIVES)" = "true" ] && echo "--keep-archives")

ci_bdtopo_import_table: ## BD TOPO Update (matrice) : importe une seule table (BDTOPO_TABLE) depuis le geopackage S3
	# Étape 2 de la matrice : un job par table, en parallèle. Le geopackage de la table est
	# téléchargé depuis S3 sur le disque du runner puis importé via ogr2ogr.
	# --skip-download : réutilise les geopackages et le manifest déjà sur S3 (étape prepare).
	# --skip-migrate : les index sont recréés une seule fois à l'étape finalize.
	$(call bdtopo_download_and_update_through_tunnel,--s3 --skip-download --skip-migrate --table "$(BDTOPO_TABLE)" --overwrite -y)

ci_bdtopo_finalize: ## BD TOPO Update (matrice) : recrée les index et enregistre le millésime, une fois toutes les tables importées
	# Étape 3 de la matrice : lit le manifest sur S3, détecte le millésime et (re)crée
	# tous les index/fonctions. Nécessite PHP (bin/console) et donc composer.
	make composer CMD="install -n --prefer-dist"
	$(call bdtopo_download_and_update_through_tunnel,--setup-indexes-only)

ci_bdtopo_notify: ## BD TOPO Update (matrice) : envoie une notification Tchap avec le résultat global du pipeline
	# Étape finale : notifie sur Tchap le résultat global, calculé à partir des résultats
	# des jobs (PREPARE_RESULT, IMPORT_RESULT, FINALIZE_RESULT = success/failure/cancelled/skipped),
	# avec le millésime (MILLESIME, YYYY-MM-DD) lu dans le manifest S3 par le job prepare.
	# Aucun tunnel ni base nécessaire : la notification doit partir même quand le pipeline a échoué.
	make composer CMD="install -n --prefer-dist"
	$(BIN_CONSOLE) app:bdtopo:notify \
		--target "$(BDTOPO_TARGET)" \
		--result "prepare=$(PREPARE_RESULT)" \
		--result "import=$(IMPORT_RESULT)" \
		--result "finalize=$(FINALIZE_RESULT)" \
		--millesime "$(MILLESIME)" \
		--run-url "$(RUN_URL)" \
		$$([ "$(SKIP_IMPORT)" = "true" ] && echo "--skip-import")

ci_metabase_migrate: ## Run CI steps for Metabase Migrate workflow
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel dialog-metabase --host-url --port 10001 & ./tools/wait-for-it.sh 127.0.0.1:10001
	make metabase_migrate

ci_metabase_export: ## Export data to Metabase
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel dialog --host-url --port 10000 & ./tools/wait-for-it.sh 127.0.0.1:10000
	./tools/scalingodbtunnel dialog-metabase --host-url --port 10001 & ./tools/wait-for-it.sh 127.0.0.1:10001
	make console CMD="app:metabase:export"

ci_grist_sync: ## Run CI steps for Grist Sync workflow
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel dialog --host-url --no-docker --port 10000 & ./tools/wait-for-it.sh 127.0.0.1:10000 -t 60
	make console CMD="app:grist:sync-organizations"
	make console CMD="app:grist:sync-users"

ci_ign_sync_report_statuses: ## Run CI steps for IGN Sync Report Statuses workflow
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel dialog --host-url --port 10000 & ./tools/wait-for-it.sh 127.0.0.1:10000
	make console CMD="app:ign:sync-report-statuses"

ci_process_inactive_accounts: ## Run CI steps for Inactive Accounts workflow
	make composer CMD="install -n --prefer-dist"
	scalingo login --ssh --ssh-identity ~/.ssh/id_rsa
	./tools/scalingodbtunnel dialog --host-url --no-docker --port 10000 & ./tools/wait-for-it.sh 127.0.0.1:10000 -t 60
	make console CMD="app:user:process-inactive-accounts ${ARGS}"

##
## ----------------
## Supervision
## ----------------
##

workers_status:
	docker compose exec supervisor supervisorctl status

workers_restart:
	docker compose exec supervisor supervisorctl restart messenger-worker:*

##
## ----------------
## Prod
## ----------------
##

scalingo-node-postbuild: ## Scalingo postbuild hook for the Node buildpack
	make assets
	npx playwright install chromium-headless-shell
	make blog_install

scalingo-postdeploy: ## Scalingo postdeploy hook
	@echo 'Setup BD dump from last prod backup'
	$(MAKE) scalingo-review-app-init
	@echo 'Executing migrations...'
	php bin/console doctrine:migrations:migrate --no-interaction
	@echo 'Update top organizations'
	php bin/console app:map:refresh-top-published-organizations

##
## ----------------
## Hooks Scalingo
## ----------------
##

scalingo-restore-from-prod: ## Restore prod data into the current Scalingo app and anonymize (run as one-off)
	python3 tools/restore_from_prod.py --target remote

scalingo-review-app-init: ## Initial deploy hook for review apps: restore + anonymize prod data
	@if [ "$$IS_PROD" = "true" ]; then \
		echo 'IS_PROD=true : skip restore, deploiement standard.'; \
	elif [ "$$BASE_URL" = "https://dialog.beta.gouv.fr" ]; then \
		echo 'BASE_URL correspond a la prod : skip restore, deploiement standard.'; \
	elif [ -z "$$SCALINGO_API_TOKEN" ]; then \
		echo 'SCALINGO_API_TOKEN absent : skip restore, deploiement standard.'; \
	else \
		$(MAKE) scalingo-restore-from-prod; \
	fi

restore-from-prod: ## Restore prod data into the local Docker database (anonymized).
	python3 tools/restore_from_prod.py --target local
