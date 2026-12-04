# ==============================================================================
# VoiceCall PBX - Automation Makefile
# Reads configuration dynamically from .env
# ==============================================================================

ifneq (,$(wildcard ./.env))
    include .env
    export
endif

# Defaults if not defined in .env
CONTAINER_NAME ?= voicecall-pbx
IMAGE_NAME     ?= voicecall-pbx:22.11.0
DATA_DIR       ?= /data/voicecall
HTTP_PORT      ?= 80
RECORDING_PORT ?= 881
DB_PORT        ?= 3306
AMI_PORT       ?= 5038
PJSIP_PORT     ?= 5060

.PHONY: help build setup up down restart status logs sync-env reload shell backup clean

help:
	@echo "VoiceCall PBX Management Commands:"
	@echo "  make build     - Build hardened multi-stage Docker image ($(IMAGE_NAME))"
	@echo "  make setup     - Initialize host persistent data directories from image defaults"
	@echo "  make up        - Start PBX container stack using Docker Compose"
	@echo "  make down      - Stop PBX container stack"
	@echo "  make restart   - Restart PBX container stack"
	@echo "  make status    - Verify core PBX services (Asterisk, MariaDB, Apache, PHP, Recordings)"
	@echo "  make logs      - Tail container logs"
	@echo "  make sync-env  - Synchronize FreePBX, Asterisk & Apache ports with active .env"
	@echo "  make reload    - Execute fwconsole reload inside container"
	@echo "  make shell     - Open interactive bash shell inside container"
	@echo "  make backup    - List FreePBX backup jobs"
	@echo "  make clean     - Stop and remove container"

build:
	@echo "Building Docker image $(IMAGE_NAME)..."
	@docker build -t $(IMAGE_NAME) .

setup:
	@bash ./setup_host.sh

up:
	@docker compose up -d
	@echo "VoiceCall PBX container $(CONTAINER_NAME) started."

down:
	@docker compose down

restart:
	@docker compose restart

status:
	@echo "=== Container Status ==="
	@docker ps --filter "name=$(CONTAINER_NAME)" --format "table {{.Names}}\t{{.Status}}\t{{.Ports}}"
	@echo "\n=== PHP Version & Security Hardening ==="
	@-docker exec $(CONTAINER_NAME) php -v
	@-docker exec $(CONTAINER_NAME) php -i | grep -E "expose_php|allow_url_include|enable_dl|cgi.fix_pathinfo"
	@echo "\n=== Asterisk Version & Channels ==="
	@-docker exec $(CONTAINER_NAME) asterisk -rx "core show version"
	@-docker exec $(CONTAINER_NAME) asterisk -rx "core show channels"
	@echo "\n=== SIP / PJSIP Transports ==="
	@-docker exec $(CONTAINER_NAME) asterisk -rx "pjsip show transports"
	@echo "\n=== ODBC Local CDR Status ==="
	@-docker exec $(CONTAINER_NAME) asterisk -rx "odbc show"
	@echo "\n=== Core Services Status ==="
	@-docker exec $(CONTAINER_NAME) service mariadb status
	@-docker exec $(CONTAINER_NAME) service apache2 status
	@-docker exec $(CONTAINER_NAME) service cron status

logs:
	@docker compose logs -f --tail=100

sync-env:
	@echo "Synchronizing container configuration to active .env..."
	@docker exec $(CONTAINER_NAME) /usr/local/bin/voicecall-sync-env
	@docker exec $(CONTAINER_NAME) fwconsole reload

reload:
	@docker exec $(CONTAINER_NAME) fwconsole reload

shell:
	@docker exec -it $(CONTAINER_NAME) bash

backup:
	@docker exec $(CONTAINER_NAME) fwconsole backup --list

clean:
	@echo "Stopping and removing container $(CONTAINER_NAME)..."
	@docker compose down -v
