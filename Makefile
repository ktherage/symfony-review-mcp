.DEFAULT_GOAL := help

# ── Colors & style ──────────────────────────────────────────────
BOLD  := \033[1m
DIM   := \033[2m
CYAN  := \033[36m
GREEN := \033[32m
YELLOW:= \033[33m
RESET := \033[0m

export UID := $(shell id -u)
export GID := $(shell id -g)
export APP_VERSION := $(shell git describe --tags --always --dirty)

.PHONY: help install up down build serve inspector test stan cs clean-logs

help: ## ✨ Show this fancy help
	@printf "$(BOLD)$(CYAN)╭────────────────────────────────────────╮$(RESET)\n"
	@printf "$(BOLD)$(CYAN)│  Symfony Reviewer MCP  ·  make help    │$(RESET)\n"
	@printf "$(BOLD)$(CYAN)╰────────────────────────────────────────╯$(RESET)\n\n"
	@awk 'BEGIN {FS = ":.*##"} /^[a-zA-Z_-]+:.*##/ {printf "  $(GREEN)%-10s$(RESET) %s\n", $$1, $$2}' $(MAKEFILE_LIST)
	@printf "\n$(DIM)Tip: make <target>  ·  e.g. make up build test$(RESET)\n"

install: ## 📦 Install PHP dependencies
	composer install

up: down ## 🚀 Build & start containers (detached)
	docker compose build --no-cache
	docker compose up -d

down: ## 🛑 Stop containers
	docker compose down

build: ## 🧠 Build the RAG (dataset → Qdrant)
	docker compose run --rm -T cli php bin/console mcp:build

serve: ## 📡 Start the MCP server (stdio)
	docker compose run --rm -T cli php bin/console mcp:server

clean-logs: ## 🧹 Empty var/log files (truncate, so tail -F keeps following)
	docker compose run --rm -T cli sh -c ': > var/log/dev.log; : > var/log/prod.log'

inspector: ## 🔍 Launch MCP inspector (needs npx + image built via make up)
	-pkill -f '[.]bin/inspector'
	-docker rm -f mcp-inspector-srv 2>/dev/null
	npx -y @modelcontextprotocol/inspector docker run -i --rm --init --user $(UID):$(GID) -v $(CURDIR)/var/log:/srv/var/log --name mcp-inspector-srv --add-host=host.docker.internal:host-gateway -e QDRANT_DSN=http://host.docker.internal:6333 -e OLLAMA_DSN=http://host.docker.internal:11434 symfony-reviewer-mcp-cli

test: ## 🧪 Run PHPUnit suite
	docker compose exec -T cli vendor/bin/phpunit

stan: ## 🔬 Run PHPStan analysis
	docker compose exec -T cli vendor/bin/phpstan analyse --memory-limit=1G

cs: ## 🎨 Check code style (dry-run)
	docker compose exec -T cli vendor/bin/php-cs-fixer fix --dry-run --diff
