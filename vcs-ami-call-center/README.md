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
│       └── extensions_override_freepbx.conf      # SIP header, recording check & callerid overrides, 45s ring limit for blind transfers
└── devops/
    ├── voicecall-recordings.php                  # Lists finished recordings for cti-backend, deletes old WAV files already on S3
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
| `RECORDING_WAV_KEEP_DAYS` | `0` | - | Days to keep original `.wav` / `.WAV` recordings once S3 has them; `0` = never delete |
| `DB_PORT` | `3306` | TCP | Local MariaDB port (`asterisk` & `asteriskcdrdb`) |
| `AMI_PORT` | `5038` | TCP | Asterisk Manager Interface (AMI) |
| `PJSIP_PORT` | `5060` | UDP/TCP | Primary SIP (PJSIP) signaling port |
| `SIP_PORT` | `5160` | TCP | Secondary/TLS SIP port |
| `RTP_START` - `RTP_END` | `10000` - `20000` | UDP | RTP media audio stream port range |
| `DB_BIND_ADDRESS` | `127.0.0.1` | TCP | MariaDB bind address (`AMI-1`) |
| `RECORDING_ALLOWED_IPS` | `127.0.0.1 ::1` | TCP | Allowed IPs/CIDRs for recording port `881` (`AMI-2`) |
| `AMI_BIND_ADDR` | `127.0.0.1` | TCP | Asterisk AMI bind address (`AMI-3`) |
| `ADMIN_ALLOWED_IPS` | `127.0.0.1 ::1` | TCP | Allowed IPs/CIDRs for FreePBX Web Admin port `80` (`AMI-4`) |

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
- **Static Recording Isolation (`001-recordings.conf`)**: `php_flag engine off`, `Options -Indexes -ExecCGI -FollowSymLinks`, `AllowOverride None`, audio-only extension allowlist (`wav`, `mp3`, `ogg`, `gsm`, `ulaw`, `alaw`), restricted by `Require ip ${RECORDING_ALLOWED_IPS}` (`AMI-2`).
- **Least-Privilege Runtime & Logging (`AMI-5`, `AMI-6`, `AMI-9`)**: Container runs without `privileged: true` (only `NET_RAW`, `NET_ADMIN`), FreePBX module signature check remains enabled (`SIGNATURECHECK=1`), UCP stays disabled, no automatic `upgradeall`/`enableall`, `full` log excludes `debug` with 30-day `logrotate` retention, and sensitive directories (`/var/lib/mysql`, `/etc/asterisk`, `/var/log/asterisk`) use least-privilege permissions.

## 7. Security Deployment Checklist (HDCĐ / MOP)

1. **Initial FreePBX Admin Account (`AMI-4`)**: Immediately after `make up`, access the FreePBX Web Admin portal via the management network (or TLS reverse proxy) matching `ADMIN_ALLOWED_IPS` and create the initial Admin user before opening access to any additional management IP.
2. **MariaDB Password Rotation for Existing Volumes (`AMI-1`)**: Fresh volumes automatically generate a unique random MariaDB password on first boot (tracked via `/var/lib/mysql/.db_secret_initialized`). For existing volumes upgraded from older images, rotate the password manually:
   ```bash
   NEW_PASS=$(openssl rand -hex 24)
   docker exec voicecall-pbx mysql -u root -e "ALTER USER 'asterisk'@'localhost' IDENTIFIED BY '${NEW_PASS}'; FLUSH PRIVILEGES;"
   docker exec voicecall-pbx sed -i -E "s/([\$]amp_conf\[['\"]AMPDBPASS['\"]\][[:space:]]*=[[:space:]]*).*/\1'${NEW_PASS}';/" /etc/freepbx.conf
   docker exec voicecall-pbx sed -i "s/^[[:space:]]*password[[:space:]]*=>.*/password => ${NEW_PASS}/" /etc/asterisk/res_odbc_additional.conf
   docker exec voicecall-pbx sh -c "printf '%s\n' '${NEW_PASS}' > /var/lib/mysql/.db_secret_initialized && chmod 600 /var/lib/mysql/.db_secret_initialized"
   ```
   Update the corresponding DB credentials in `cti-backend/.env` if `cti-backend` connects to MariaDB.
3. **Recording Port IP Restriction (`AMI-2`)**: Set `RECORDING_ALLOWED_IPS="127.0.0.1 ::1 <CTI_BACKEND_IP>"` in `.env` (and enforce host firewall rules on port `881`).
4. **AMI Binding & CTI Connector User (`AMI-3`)**: Set `AMI_BIND_ADDR` to `127.0.0.1` (or the private LAN IP if `node-connector` runs on another host). Create a dedicated AMI user for `node-connector` in `${DATA_DIR}/etc/asterisk/manager_custom.conf` with strict IP restriction:
   ```ini
   [cti_connector]
   secret = <RANDOM_STRONG_SECRET>
   deny = 0.0.0.0/0.0.0.0
   permit = <NODE_CONNECTOR_IP>/255.255.255.255
   read = system,call,log,verbose,command,agent,user,originate
   write = system,call,log,verbose,command,agent,user,originate
   ```
5. **Reproducible Image Build (`AMI-7`)**: Asterisk (`22.11.0`) and `sngrep` (`v1.10.1`) are version-pinned with checksum/commit verification. When building FreePBX 17 in CI/MOP, pass `--build-arg FREEPBX_SHA256=<expected_sha256>` to verify the downloaded archive. Module upgrades must be executed manually per MOP (`fwconsole ma ...`) with `SIGNATURECHECK=1`.
6. **Recording Archive & WAV Cleanup (`AMI-10`)**: Every minute a cron job lists finished recordings in `asteriskcdrdb.recording_archive`, using its own MariaDB account `voicecall_recordings`. That account can only use this table; `start.sh` gives it a new random password on every start (`/run/voicecall-recordings.key`, readable by root only). `cti-backend` (when it stores recordings on S3) pushes each one and marks it `stored`. After the first start of this image, allow the `cti-backend` database user to update that table only:
   ```bash
   docker exec voicecall-pbx mysql -u root -e "GRANT UPDATE ON asteriskcdrdb.recording_archive TO '<CTI_DB_USER>'@'<CTI_BACKEND_IP>';"
   ```
   With `RECORDING_WAV_KEEP_DAYS` greater than `0`, original `.wav` / `.WAV` files older than that are deleted hourly, but only when marked `stored` with an unchanged size, or when they contain no audio (unanswered calls). Files S3 does not have yet are kept and counted in `docker logs`. Preview without deleting anything:
   ```bash
   docker exec voicecall-pbx php /usr/local/bin/voicecall-recordings.php clean --days=10 --dry-run
   ```
