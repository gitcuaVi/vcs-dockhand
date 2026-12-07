# VoiceCall PBX Deployment Package

Production-ready containerized VoIP PBX stack built on **Debian 12 (Bookworm Slim)**, **Asterisk 22**, **FreePBX 17**, **Hardened PHP 8.2**, and **Local MariaDB** (`asterisk` + `asteriskcdrdb`).

## 1. Architecture Overview

- **Multi-Stage Docker Image**: Compiles Asterisk 22 and `sngrep` in a builder stage, strips debug symbols, and copies only runtime artifacts into a minimal `debian:bookworm-slim` final image.
- **Pure Local CDR Database**: Uses local MariaDB (`asterisk` and `asteriskcdrdb`) via native `odbc-mariadb` (`libmaodbc.so`). No external database connections are configured.
- **Dedicated Static Recording Port (`RECORDING_PORT=881`)**: Apache serves call recordings from `/var/spool/asterisk/monitor` on `RECORDING_PORT` as **static audio files only** (`.wav`, `.mp3`, `.ogg`, `.gsm`, `.ulaw`, `.alaw`). PHP execution, CGI, directory indexing, and `.htaccess` overrides are strictly disabled on the recording VirtualHost.
- **Baked & Non-Destructive Custom Dialplans**: `extensions_custom.conf` and `extensions_override_freepbx.conf` are embedded in the Docker image (`/defaults/etc/asterisk_custom/` and `/defaults/etc/asterisk.tar.gz`) and seeded automatically to `${DATA_DIR}/etc/asterisk/` on first initialization. Existing host edits are preserved across restarts and redeployments.

## 2. Directory Structure

```text
voicecall_vcs/
├── Dockerfile                                    # Multi-stage Asterisk 22 + FreePBX 17 + Hardened PHP 8.2
├── docker-compose.yml                            # Host-network Docker Compose V2 stack definition
├── .env                                          # Active deployment environment configuration
├── .env.example                                  # Environment configuration template
├── Makefile                                      # Operational shortcuts (build, setup, up, status, sync-env)
├── setup_host.sh                                 # Extracts image seed archives to host DATA_DIR
├── start.sh                                      # Container entrypoint, port patching, hardening & watchdog
├── config/
│   └── asterisk/
│       ├── extensions_custom.conf                # Custom ConfBridge, RoundRobin, Barge & AgentQueue dialplans
│       └── extensions_override_freepbx.conf      # SIP header, recording check & callerid overrides
└── devops/
    └── voicecall-sync-env                        # Runtime port & configuration synchronizer
```

## 3. Environment & Port Matrix (`.env`)

| Variable | Default | Protocol | Description |
| :--- | :--- | :--- | :--- |
| `CONTAINER_NAME` | `voicecall-pbx` | - | Docker container name |
| `PBX_HOSTNAME` | `voicecall-pbx` | - | Container hostname |
| `IMAGE_NAME` | `voicecall-pbx:22.11.0` | - | Target Docker image tag |
| `DATA_DIR` | `/data/voicecall` | - | Host path for persistent volumes |
| `TZ` | `Asia/Ho_Chi_Minh` | - | System timezone |
| `HTTP_PORT` | `80` | TCP | FreePBX Web Admin Portal (Apache) |
| `HTTPS_PORT` | `443` | TCP | Reserved HTTPS port |
| `RECORDING_PORT` | `881` | TCP | Static call recordings server (`/var/spool/asterisk/monitor`) |
| `DB_PORT` | `3306` | TCP | Local MariaDB port (`asterisk` & `asteriskcdrdb`) |
| `AMI_PORT` | `5038` | TCP | Asterisk Manager Interface (AMI) |
| `PJSIP_PORT` | `5060` | UDP/TCP | Primary SIP (PJSIP) signaling port |
| `SIP_PORT` | `5160` | TCP | Secondary/TLS SIP port |
| `RTP_START` - `RTP_END` | `10000` - `20000` | UDP | RTP media audio stream port range |

## 4. Deployment Workflow

### Step 1: Configure Environment
Review and adjust `.env` for the target host (especially `DATA_DIR`, `HTTP_PORT`, `RECORDING_PORT`, `PJSIP_PORT`, and `RTP_START`/`RTP_END`):

```bash
cp -n .env.example .env
vim .env
```

### Step 2: Build Image (or Load Pre-built Image)
```bash
make build
```

### Step 3: Initialize Host Persistent Data
Extracts default FreePBX, Asterisk, MariaDB, Apache, and custom dialplan configurations from the image to `${DATA_DIR}`:

```bash
make setup
```

### Step 4: Start the PBX Stack
```bash
make up
make status
```

## 5. Custom Dialplan Persistence & Audit

- Custom dialplan files (`extensions_custom.conf` and `extensions_override_freepbx.conf`) are stored in `config/asterisk/` and baked into the Docker image at build time.
- On first startup (`make setup` or `make up` on an empty volume), they are populated into `${DATA_DIR}/etc/asterisk/`.
- On subsequent restarts or image upgrades, `start.sh` checks whether `${DATA_DIR}/etc/asterisk/extensions_custom.conf` and `extensions_override_freepbx.conf` are already non-empty. **Existing host files are never overwritten**, allowing safe live edits and configuration audits without conflicts.

## 6. Security Hardening Summary

- **PHP 8.2 Hardening**: `php*-cgi` and `php*-fpm` purged; `expose_php = Off`, `allow_url_include = Off`, `enable_dl = Off`, `cgi.fix_pathinfo = 0`, `cgi.force_redirect = 1`, `session.cookie_httponly = 1`, `session.use_strict_mode = 1`.
- **Apache Hardening (`/etc/apache2/conf-available/security-hardening.conf`)**:
  - `ServerTokens Prod`, `ServerSignature Off`, `TraceEnable Off`.
  - Denies direct access to dotfiles (`.git`, `.env`, `.ssh`, `.htaccess`).
  - Mitigates CVE-2024-4577 PHP-CGI argument injection patterns.
  - Strictly denies script execution (`.php`, `.phtml`, `.phar`, `.cgi`, `.sh`, `.py`, etc.) across `/var/spool/asterisk` and static asset directories.
- **Static Recording Isolation (`001-recordings.conf`)**: `php_flag engine off`, `Options -Indexes -ExecCGI -FollowSymLinks`, `AllowOverride None`, and allowlist restricted strictly to audio extensions (`wav`, `mp3`, `ogg`, `gsm`, `ulaw`, `alaw`).
