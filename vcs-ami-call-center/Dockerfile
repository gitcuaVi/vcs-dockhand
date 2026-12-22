# ==============================================================================
# STAGE 1: Builder Stage (Compile Asterisk 22 & sngrep)
# ==============================================================================
FROM debian:bookworm-slim AS builder

ENV DEBIAN_FRONTEND=noninteractive \
    ASTERISK_VERSION=22.11.0 \
    ASTERISK_SHA256=3bd5ee040509a3d3cd9b1ba9520c18e6ec0a7e7981ca68c457dcd36ba3c54d94 \
    SNGREP_VERSION=v1.10.1 \
    SNGREP_COMMIT=c1a183f \
    CACHE_BUSTER=20261202-v1

# Install build tools and header libraries
RUN apt-get update && apt-get install -y --no-install-recommends \
    tar make sox curl wget build-essential subversion uuid-dev \
    libjansson-dev libxml2-dev libsqlite3-dev libssl-dev libedit-dev git unixodbc-dev \
    libcurl4-openssl-dev libnewt-dev libsrtp2-dev libspandsp-dev pkg-config patch bzip2 \
    automake autoconf binutils-dev libtool libasound2-dev libncurses5-dev libical-dev \
    libpq-dev libradcli-dev libresample1-dev libsnmp-dev libiksemel-dev freetds-dev libosptk-dev \
    python3 python3-pip ca-certificates gcc g++ cmake libpcap-dev autotools-dev odbcinst \
    && rm -rf /var/lib/apt/lists/*

# Build sngrep (pinned tag & commit - AMI-7)
WORKDIR /usr/src
RUN git clone --depth 1 --branch "${SNGREP_VERSION}" https://github.com/irontec/sngrep.git \
    && cd sngrep \
    && git rev-parse HEAD | grep -q "^${SNGREP_COMMIT}" \
    && ./bootstrap.sh \
    && ./configure --enable-unicode --enable-ipv6 \
    && make -j$(nproc) && make install \
    && cd .. && rm -rf sngrep

# Build Asterisk 22 (pinned release + SHA-256 verification - AMI-7)
WORKDIR /usr/src
RUN wget -q "https://downloads.asterisk.org/pub/telephony/asterisk/releases/asterisk-${ASTERISK_VERSION}.tar.gz" \
    && echo "${ASTERISK_SHA256}  asterisk-${ASTERISK_VERSION}.tar.gz" | sha256sum -c - \
    && tar -xzf "asterisk-${ASTERISK_VERSION}.tar.gz" \
    && rm "asterisk-${ASTERISK_VERSION}.tar.gz" \
    && cd asterisk-22* \
    && contrib/scripts/get_mp3_source.sh \
    && ./configure --prefix=/usr --libdir=/usr/lib --with-pjproject-bundled --with-jansson-bundled --enable-dev-mode --disable-xmldoc \
    && make menuselect.makeopts \
    && menuselect/menuselect --enable chan_pjsip --enable res_pjsip --enable res_pjsip_session \
                            --enable res_pjsip_registrar --enable res_pjsip_authenticator_digest \
                            --enable res_pjsip_endpoint_identifier_ip --enable res_pjsip_endpoint_identifier_user \
                            --enable res_pjsip_outbound_registration --enable res_pjsip_caller_id \
                            --enable res_pjsip_sdp_rtp --enable res_pjsip_transport_websocket \
                            --enable res_pjsip_nat --enable res_pjsip_refer --enable res_pjsip_t38 \
                            --enable res_pjsip_dtmf_info --enable res_pjsip_rfc3326 --enable res_pjsip_notify \
                            --enable res_pjsip_mwi --enable res_pjsip_pubsub --enable res_pjsip_config_wizard \
                            --enable cdr_adaptive_odbc --enable cdr_csv --enable cdr_custom --enable cdr_manager --enable cdr_odbc \
                            --enable cdr_pgsql --enable app_cdr --enable func_cdr --enable res_odbc \
                            --enable func_odbc --enable res_config_pgsql --enable res_config_odbc \
                            --enable CORE-SOUNDS-EN-WAV --enable CORE-SOUNDS-EN-ULAW --enable CORE-SOUNDS-EN-ALAW \
                            --enable MOH-OPSOUND-WAV --enable MOH-OPSOUND-ULAW --enable MOH-OPSOUND-ALAW \
                            menuselect.makeopts \
    && make -j$(nproc) && make install && make config \
    && mkdir -p /build-out/usr/sbin \
                /build-out/usr/local/bin \
                /build-out/usr/local/lib \
                /build-out/usr/lib/asterisk/modules \
                /build-out/usr/lib/x86_64-linux-gnu \
                /build-out/var/lib/asterisk \
                /build-out/etc/asterisk \
    && cp -a /usr/local/bin/sngrep* /build-out/usr/local/bin/ 2>/dev/null || true \
    && cp -a /usr/sbin/asterisk* /build-out/usr/sbin/ 2>/dev/null || true \
    && cp -a /usr/sbin/safe_asterisk /build-out/usr/sbin/ 2>/dev/null || true \
    && cp -a /usr/local/lib/. /build-out/usr/local/lib/ 2>/dev/null || true \
    && find / -name "libpj*" -exec cp -a {} /build-out/usr/lib/ \; 2>/dev/null || true \
    && find / -name "libasterisk*" -exec cp -a {} /build-out/usr/lib/ \; 2>/dev/null || true \
    && find / -name "libasterisk*" -exec cp -a {} /build-out/usr/lib/x86_64-linux-gnu/ \; 2>/dev/null || true \
    && find /usr /var /etc -type d -name "modules" -path "*/asterisk/modules" -exec cp -a {}/. /build-out/usr/lib/asterisk/modules/ \; 2>/dev/null || true \
    && cp -a /usr/lib/asterisk/. /build-out/usr/lib/asterisk/ 2>/dev/null || true \
    && cp -a /var/lib/asterisk/. /build-out/var/lib/asterisk/ 2>/dev/null || true \
    && cp -a /etc/asterisk/. /build-out/etc/asterisk/ 2>/dev/null || true \
    && strip --strip-unneeded /build-out/usr/sbin/asterisk* 2>/dev/null || true \
    && strip --strip-unneeded /build-out/usr/local/bin/sngrep 2>/dev/null || true \
    && find /build-out/usr/lib -name "*.so*" -exec strip --strip-unneeded {} + 2>/dev/null || true \
    && cd .. && rm -rf asterisk-*

# ==============================================================================
# STAGE 2: Runtime Final Stage (Production Hardened Image)
# ==============================================================================
FROM debian:bookworm-slim

LABEL description="VoiceCall Enterprise PBX Stack (Asterisk 22 + FreePBX 17 + Hardened PHP 8.2)"
LABEL version="22.11.0"

ENV DEBIAN_FRONTEND=noninteractive \
    FREEPBX_VERSION=17.0 \
    PHP_VERSION=8.2 \
    NODE_VERSION=20 \
    SECURITY_PATCH_REV=20261202-php82-hardened

# 1. Install runtime dependencies, MariaDB, Apache, patched PHP 8.2 and clean in a single layer
RUN apt-get update && apt-get install -y --no-install-recommends \
    tar sox curl wget vim net-tools unixodbc odbcinst odbc-mariadb cron logrotate ca-certificates lsb-release \
    sudo gnupg2 libpcap0.8 libncurses6 libssl3 libedit2 libjansson4 libxml2 libsqlite3-0 \
    libcurl4 libsrtp2-1 libspandsp2 libasound2 libical3 libradcli4 libpq5 python3 \
    mariadb-server mariadb-client openssh-client rsync \
    apache2 php${PHP_VERSION} php${PHP_VERSION}-mysql php${PHP_VERSION}-curl php${PHP_VERSION}-gd \
    php${PHP_VERSION}-mbstring php${PHP_VERSION}-xml php${PHP_VERSION}-zip php${PHP_VERSION}-intl \
    php${PHP_VERSION}-bcmath php${PHP_VERSION}-ldap php${PHP_VERSION}-sqlite3 php${PHP_VERSION}-pgsql \
    php${PHP_VERSION}-soap php-xml php-simplexml php${PHP_VERSION}-cli php${PHP_VERSION}-common \
    php${PHP_VERSION}-opcache php${PHP_VERSION}-readline php${PHP_VERSION}-imap \
    php${PHP_VERSION}-xmlrpc libapache2-mod-php${PHP_VERSION} \
    && apt-get purge -y php*-cgi php*-fpm 2>/dev/null || true \
    && apt-get clean && rm -rf /var/lib/apt/lists/* /var/cache/apt/* /var/log/apt/* /var/log/dpkg.log /tmp/* /var/tmp/*

# 2. Install Node.js 20 via signed NodeSource APT keyring (no curl | bash; required by FreePBX 17 pm2/modules - AMI-7)
RUN mkdir -p /etc/apt/keyrings \
    && curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key \
       | gpg --dearmor -o /etc/apt/keyrings/nodesource.gpg \
    && echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_${NODE_VERSION}.x nodistro main" \
       > /etc/apt/sources.list.d/nodesource.list \
    && apt-get update \
    && apt-get install -y --no-install-recommends nodejs \
    && npm install -g npm@9.9.2 \
    && npm cache clean --force \
    && apt-get clean && rm -rf /var/lib/apt/lists/* /root/.npm /tmp/* /var/tmp/*

# 3. Create asterisk system user & directory structure BEFORE copying artifacts
RUN groupadd -g 1000 asterisk 2>/dev/null || groupadd asterisk \
    && useradd -r -u 1000 -d /var/lib/asterisk -g asterisk asterisk 2>/dev/null || useradd -r -d /var/lib/asterisk -g asterisk asterisk \
    && usermod -aG audio,dialout,www-data asterisk \
    && ln -s /var/lib/asterisk /home/asterisk \
    && mkdir -p /var/lib/asterisk /var/log/asterisk /var/run/asterisk /var/spool/asterisk \
                /var/spool/asterisk/backup /var/spool/asterisk/monitor /usr/lib/asterisk \
                /var/www/html /var/lib/asterisk/agi-bin /etc/asterisk

# 4. Copy compiled Asterisk & sngrep artifacts from Builder stage
COPY --from=builder /build-out/ /

# 5. Configure dynamic linker, refresh cache, and set initial directory permissions
RUN echo "/usr/lib" > /etc/ld.so.conf.d/asterisk.conf \
    && echo "/usr/local/lib" >> /etc/ld.so.conf.d/asterisk.conf \
    && echo "/usr/lib/x86_64-linux-gnu" >> /etc/ld.so.conf.d/asterisk.conf \
    && mkdir -p /usr/lib/x86_64-linux-gnu /usr/lib64 \
    && cp -a /usr/lib/libasterisk* /usr/lib/x86_64-linux-gnu/ 2>/dev/null || true \
    && cp -a /usr/lib/libasterisk* /usr/local/lib/ 2>/dev/null || true \
    && ln -s /usr/lib/asterisk /usr/lib64/asterisk 2>/dev/null || true \
    && ln -s /usr/lib/asterisk /usr/lib/x86_64-linux-gnu/asterisk 2>/dev/null || true \
    && ldconfig \
    && chown -R asterisk:asterisk /var/lib/asterisk /var/log/asterisk /var/run/asterisk /var/spool/asterisk /usr/lib/asterisk /etc/asterisk \
    && chmod -R 755 /var/lib/asterisk

# 6. Configure Asterisk core & RADIUS
RUN cat > "/etc/asterisk/asterisk.conf" <<EOF
[directories](!)
astetcdir => /etc/asterisk
astmoddir => /usr/lib/asterisk/modules
astvarlibdir => /var/lib/asterisk
astdbdir => /var/lib/asterisk
astkeydir => /var/lib/asterisk
astdatadir => /var/lib/asterisk
astagidir => /var/lib/asterisk/agi-bin
astspooldir => /var/spool/asterisk
astrundir => /var/run/asterisk
astlogdir => /var/log/asterisk
astsbindir => /usr/sbin
[options]
documentation_language = en_US
runuser = asterisk
rungroup = asterisk
EOF

RUN touch /etc/asterisk/cdr.conf /etc/asterisk/cel.conf \
    && echo '[radius]' > /etc/asterisk/cdr.conf \
    && echo 'radiuscfg => /etc/radcli/radiusclient.conf' >> /etc/asterisk/cdr.conf \
    && echo '[radius]' > /etc/asterisk/cel.conf \
    && echo 'radiuscfg => /etc/radcli/radiusclient.conf' >> /etc/asterisk/cel.conf

# 7. Setup local MariaDB database structure (pure asterisk + asteriskcdrdb; credentials generated randomly at install/init - AMI-1)
RUN mkdir -p /var/run/mysqld \
    && chown mysql:mysql /var/run/mysqld \
    && echo "#!/bin/sh\nexit 0" > /usr/sbin/policy-rc.d && chmod 755 /usr/sbin/policy-rc.d \
    && service mariadb start \
    && mysql -e "CREATE DATABASE asterisk; CREATE DATABASE asteriskcdrdb;" \
    && service mariadb stop \
    && rm -f /usr/sbin/policy-rc.d

# 8. Configure Apache2 & PHP 8.2 (CVE Hardening + Static-Only Recording Security)
RUN sed -i 's/^\(User\|Group\).*/\1 asterisk/' /etc/apache2/apache2.conf \
    && sed -i 's/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf \
    && mkdir -p /var/lib/php/sessions \
    && chown -R asterisk:asterisk /var/lib/php/sessions \
    && chmod -R 755 /var/lib/php/sessions \
    && for conf in cli apache2; do \
        [ -f /etc/php/${PHP_VERSION}/$conf/php.ini ] || continue; \
        sed -i 's/\(^upload_max_filesize = \).*/\11024M/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/memory_limit = .*/memory_limit = 1024M/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/\(^max_execution_time = \).*/\13600/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/\(^post_max_size = \).*/\11024M/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?expose_php\s*=.*/expose_php = Off/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?allow_url_include\s*=.*/allow_url_include = Off/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?enable_dl\s*=.*/enable_dl = Off/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?cgi\.fix_pathinfo\s*=.*/cgi.fix_pathinfo = 0/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?cgi\.force_redirect\s*=.*/cgi.force_redirect = 1/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?session\.cookie_httponly\s*=.*/session.cookie_httponly = 1/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
        sed -i 's/^\(;*\)\?session\.use_strict_mode\s*=.*/session.use_strict_mode = 1/' /etc/php/${PHP_VERSION}/$conf/php.ini; \
    done \
    && sed -i "s/;session.save_path.*/session.save_path = \"\/var\/lib\/php\/sessions\"/" /etc/php/${PHP_VERSION}/apache2/php.ini \
    && sed -i "s/session.save_handler.*/session.save_handler = files/" /etc/php/${PHP_VERSION}/apache2/php.ini \
    && a2dismod -f cgi cgid proxy_fcgi ssl >/dev/null 2>&1 || true \
    && a2enmod rewrite headers php${PHP_VERSION} \
    && update-alternatives --set php /usr/bin/php${PHP_VERSION} \
    && sed -i 's/^ServerTokens .*/ServerTokens Prod/' /etc/apache2/conf-available/security.conf \
    && sed -i 's/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf \
    && sed -i 's/^TraceEnable .*/TraceEnable Off/' /etc/apache2/conf-available/security.conf \
    && printf '%s\n' \
        '# Block direct access to hidden files (.git, .env, .ssh, .htaccess)' \
        '<FilesMatch "^\.(?!well-known)">' \
        '    Require all denied' \
        '</FilesMatch>' \
        '' \
        '# Mitigate CVE-2024-4577 / PHP-CGI Argument Injection' \
        '<LocationMatch "(?i)\.(php|phtml|phar|php[3-8]|inc|cgi|pl|py|sh)(/|$)">' \
        '    RewriteEngine On' \
        '    RewriteCond %{QUERY_STRING} ^(?:%ad|%2d|-)[a-zA-Z] [NC]' \
        '    RewriteRule .* - [F,L]' \
        '</LocationMatch>' \
        '' \
        '# Strictly block script execution in spool/recording and static asset directories' \
        '<DirectoryMatch "^(/var/spool/asterisk|/var/www/html/admin/(assets|images)|/var/www/html/ucp/assets)">' \
        '    Options -Indexes -ExecCGI' \
        '    AllowOverride None' \
        '    <FilesMatch "(?i)\.(php|phtml|phar|php[3-8]|inc|cgi|pl|py|sh|bash)$">' \
        '        Require all denied' \
        '    </FilesMatch>' \
        '</DirectoryMatch>' \
        > /etc/apache2/conf-available/security-hardening.conf \
    && a2enconf security-hardening >/dev/null 2>&1 \
    && cat > "/etc/apache2/sites-available/000-default.conf" <<EOF
<VirtualHost *:80>
    ServerAdmin webmaster@localhost
    DocumentRoot /var/www/html
    DirectoryIndex index.php index.html
    <Directory /var/www/html>
        Options -Indexes -ExecCGI +FollowSymLinks
        AllowOverride All
        Require ip 127.0.0.1 ::1
    </Directory>
    <Location />
        AuthMerging And
        Require ip 127.0.0.1 ::1
    </Location>
    RedirectMatch ^/$ /admin/
    ErrorLog \${APACHE_LOG_DIR}/error.log
    CustomLog \${APACHE_LOG_DIR}/access.log combined
</VirtualHost>
EOF

# 9. Configure MariaDB Connector/ODBC (Local asteriskcdrdb only)
RUN ln -sf /usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so /usr/lib/x86_64-linux-gnu/libmaodbc.so \
    && cat > "/etc/odbcinst.ini" <<EOF
[MariaDB Unicode]
Driver=/usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so
Description=MariaDB Connector/ODBC(Unicode)
Threading=0
UsageCount=1

[MariaDB ODBC Driver]
Driver=/usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so
Description=MariaDB Connector/ODBC
Threading=0
UsageCount=1

[MySQL ODBC 5.3 Driver]
Driver=/usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so
Description=MariaDB Connector/ODBC (Compatibility Alias)
Threading=0
UsageCount=1

[MySQL ODBC 5.3 Unicode Driver]
Driver=/usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so
Description=MariaDB Connector/ODBC (Compatibility Alias)
Threading=0
UsageCount=1

[MySQL ODBC 8.0 Driver]
Driver=/usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so
Description=MariaDB Connector/ODBC (Compatibility Alias)
Threading=0
UsageCount=1
EOF

RUN cat > "/etc/odbc.ini" <<EOF
[MySQL-asteriskcdrdb]
Description=Local MariaDB ODBC connection to 'asteriskcdrdb'
driver=MariaDB Unicode
server=localhost
database=asteriskcdrdb
Port=3306
Socket=/run/mysqld/mysqld.sock
option=3
Charset=utf8mb4
EOF

# 10. Configure Asterisk Modules, Local CDR ODBC & Logging
RUN cat > "/etc/asterisk/modules.conf" <<EOF
[modules]
autoload=yes
preload => pbx_config.so
preload => chan_local.so
preload => func_db.so
preload => res_odbc.so
preload => res_config_odbc.so
preload => cdr_adaptive_odbc.so
noload => chan_sip.so
load => format_wav.so
load => format_pcm.so
load => format_mp3.so
load => res_musiconhold.so
load => cdr_csv.so
load => cdr_custom.so
EOF

RUN cat > "/etc/asterisk/cdr_custom.conf" <<'EOF'
[mappings]
Master.csv => ${CSV_QUOTE(${CDR(clid)})},${CSV_QUOTE(${CDR(src)})},${CSV_QUOTE(${CDR(dst)})},${CSV_QUOTE(${CDR(dcontext)})},${CSV_QUOTE(${CDR(channel)})},${CSV_QUOTE(${CDR(dstchannel)})},${CSV_QUOTE(${CDR(lastapp)})},${CSV_QUOTE(${CDR(lastdata)})},${CSV_QUOTE(${CDR(start)})},${CSV_QUOTE(${CDR(answer)})},${CSV_QUOTE(${CDR(end)})},${CSV_QUOTE(${CDR(duration)})},${CSV_QUOTE(${CDR(billsec)})},${CSV_QUOTE(${CDR(disposition)})},${CSV_QUOTE(${CDR(amaflags)})},${CSV_QUOTE(${CDR(accountcode)})},${CSV_QUOTE(${CDR(uniqueid)})},${CSV_QUOTE(${CDR(userfield)})},${CDR(sequence)}
EOF

RUN cat > "/etc/asterisk/res_odbc.conf" <<EOF
#include res_odbc_custom.conf
#include res_odbc_additional.conf
EOF

RUN cat > "/etc/asterisk/res_odbc_additional.conf" <<EOF
[asteriskcdrdb]
enabled => yes
dsn => MySQL-asteriskcdrdb
username => asterisk
password => PLACEHOLDER_ROTATED_AT_BUILD_AND_INIT
pre-connect => yes
max_connections => 5
database => asteriskcdrdb
EOF

RUN cat > "/etc/asterisk/cdr_adaptive_odbc.conf" <<EOF
[asteriskcdrdb]
connection=asteriskcdrdb
loguniqueid=yes
table=cdr
alias start => calldate
EOF

RUN cat > "/etc/asterisk/extconfig.conf" <<EOF
[settings]
queue_log => odbc,asteriskcdrdb,queue_log
EOF

RUN cat > "/etc/asterisk/manager.conf" <<EOF
[general]
enabled = yes
port = 5038
bindaddr = 127.0.0.1
displayconnects = yes
#include manager_additional.conf
#include manager_custom.conf
EOF

RUN cat > "/etc/asterisk/rtp.conf" <<EOF
[general]
rtpstart=10000
rtpend=20000
#include rtp_additional.conf
#include rtp_custom.conf
EOF

RUN mkdir -p /var/log/asterisk \
    && touch /var/log/asterisk/console /var/log/asterisk/messages /var/log/asterisk/full \
    && cat > "/etc/asterisk/logger.conf" <<'EOF'
[general]
#include logger_general_additional.conf
#include logger_general_custom.conf
[logfiles]
#include logger_logfiles_additional.conf
#include logger_logfiles_custom.conf
EOF

RUN cat > "/etc/asterisk/logger_general_additional.conf" <<'EOF'
dateformat=%F %T
rotatestrategy=rotate
queue_log=yes
queue_log_to_file=yes
appendhostname=no
EOF

RUN cat > "/etc/asterisk/logger_general_custom.conf" <<'EOF'
queue_log=yes
queue_log_to_file=yes
EOF

RUN cat > "/etc/asterisk/logger_logfiles_additional.conf" <<'EOF'
console => error,notice,warning
full => error,notice,warning
EOF

RUN mkdir -p /etc/logrotate.d && cat > "/etc/logrotate.d/asterisk" <<'EOF'
/var/log/asterisk/full /var/log/asterisk/messages /var/log/asterisk/security /var/log/asterisk/queue_log {
    daily
    rotate 30
    missingok
    notifempty
    compress
    delaycompress
    create 640 asterisk asterisk
    postrotate
        /usr/sbin/asterisk -rx 'logger reload' >/dev/null 2>&1 || true
    endscript
}
EOF

RUN touch /etc/asterisk/res_odbc_custom.conf /etc/asterisk/logger_general_custom.conf \
          /etc/asterisk/logger_logfiles_custom.conf /etc/asterisk/cel_general_custom.conf \
          /etc/asterisk/manager_additional.conf /etc/asterisk/manager_custom.conf \
          /etc/asterisk/rtp_additional.conf /etc/asterisk/rtp_custom.conf \
    && echo "enable=no" > /etc/asterisk/cel_general_custom.conf \
    && echo '[blacklist]' > /etc/asterisk/freepbx_chown.conf \
    && echo 'directory = /var/spool/asterisk/monitor/' >> /etc/asterisk/freepbx_chown.conf \
    && chmod 644 /etc/asterisk/freepbx_chown.conf \
    && chown asterisk:asterisk /etc/asterisk/freepbx_chown.conf

RUN cat > "/opt/pre_reload.sh" <<EOF
#!/usr/bin/env bash
asterisk -rx "database deltree CW"
EOF

# Ensure /etc/machine-id & /var/lib/dbus/machine-id exist for FreePBX 17 Module Admin (PHP 8.2)
RUN cat /proc/sys/kernel/random/uuid | tr -d '-' > /etc/machine-id \
    && chmod 444 /etc/machine-id \
    && mkdir -p /var/lib/dbus \
    && ln -sf /etc/machine-id /var/lib/dbus/machine-id

# Bake custom dialplan templates into the image (preserved on host volumes during first init)
COPY config/asterisk/extensions_custom.conf /defaults/etc/asterisk_custom/extensions_custom.conf
COPY config/asterisk/extensions_override_freepbx.conf /defaults/etc/asterisk_custom/extensions_override_freepbx.conf
COPY config/asterisk/confbridge_custom.conf /defaults/etc/asterisk_custom/confbridge_custom.conf

RUN chown -R asterisk:asterisk /etc/asterisk /var/log/asterisk \
    && chmod 644 /etc/asterisk/* 2>/dev/null || true \
    && chmod 755 /var/log/asterisk /opt/pre_reload.sh

# 11. Install FreePBX 17, initialize local database, embed custom dialplans & build compact seed archives
# Note (AMI-7): Upstream freepbx-17.0-latest.tgz is a rolling pointer; pass --build-arg FREEPBX_SHA256=<sha256> in CI/MOP to enforce checksum verification.
ARG FREEPBX_SHA256=""
WORKDIR /usr/src
RUN wget -q "https://mirror.freepbx.org/modules/packages/freepbx/freepbx-${FREEPBX_VERSION}-latest.tgz" \
    && if [ -n "${FREEPBX_SHA256}" ]; then echo "${FREEPBX_SHA256}  freepbx-${FREEPBX_VERSION}-latest.tgz" | sha256sum -c -; fi \
    && tar xzf "freepbx-${FREEPBX_VERSION}-latest.tgz" \
    && rm -f "freepbx-${FREEPBX_VERSION}-latest.tgz" \
    && echo "#!/bin/sh\nexit 0" > /usr/sbin/policy-rc.d && chmod 755 /usr/sbin/policy-rc.d \
    && service mariadb start && sleep 5 \
    && BUILD_DB_PASS=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n') \
    && BUILD_AMI_PASS=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n') \
    && mysql -u root -e "CREATE USER IF NOT EXISTS 'asterisk'@'localhost' IDENTIFIED BY '${BUILD_DB_PASS}'; ALTER USER 'asterisk'@'localhost' IDENTIFIED BY '${BUILD_DB_PASS}'; CREATE USER IF NOT EXISTS 'asterisk'@'127.0.0.1' IDENTIFIED BY '${BUILD_DB_PASS}'; ALTER USER 'asterisk'@'127.0.0.1' IDENTIFIED BY '${BUILD_DB_PASS}'; GRANT ALL PRIVILEGES ON asterisk.* TO 'asterisk'@'localhost'; GRANT ALL PRIVILEGES ON asteriskcdrdb.* TO 'asterisk'@'localhost'; GRANT ALL PRIVILEGES ON asterisk.* TO 'asterisk'@'127.0.0.1'; GRANT ALL PRIVILEGES ON asteriskcdrdb.* TO 'asterisk'@'127.0.0.1'; FLUSH PRIVILEGES;" \
    && sed -i "s/^[[:space:]]*password[[:space:]]*=>.*/password => ${BUILD_DB_PASS}/g" /etc/asterisk/res_odbc_additional.conf \
    && chmod 640 /etc/asterisk/res_odbc_additional.conf \
    && mkdir -p /var/run/asterisk /var/log/asterisk /var/spool/asterisk /var/lib/asterisk \
    && chown -R asterisk:asterisk /var/run/asterisk /var/log/asterisk /var/spool/asterisk /var/lib/asterisk /etc/asterisk \
    && chmod 750 /var/run/asterisk \
    && asterisk -U asterisk -G asterisk \
    && for i in $(seq 1 15); do asterisk -rx "core show version" && break || sleep 1; done \
    && cd /usr/src/freepbx \
    && ./install -n --dbuser=asterisk --dbpass="${BUILD_DB_PASS}" --dbname=asterisk \
    && chmod +x /var/lib/asterisk/bin/fwconsole \
    && ln -sf /var/lib/asterisk/bin/fwconsole /usr/sbin/fwconsole \
    && ln -sf /var/lib/asterisk/bin/fwconsole /usr/local/sbin/fwconsole \
    && ln -sf /var/lib/asterisk/bin/fwconsole /usr/bin/fwconsole \
    && printf '<?php\n$amp_conf["AMPDBUSER"] = "asterisk";\n$amp_conf["AMPDBPASS"] = "%s";\n$amp_conf["AMPDBHOST"] = "localhost";\n$amp_conf["AMPDBPORT"] = "3306";\n$amp_conf["AMPDBNAME"] = "asterisk";\n$amp_conf["AMPDBENGINE"] = "mysql";\n$amp_conf["datasource"] = "";\n\nrequire_once("/var/www/html/admin/bootstrap.php");\n?>\n' "${BUILD_DB_PASS}" > /etc/freepbx.conf \
    && chown asterisk:asterisk /etc/freepbx.conf \
    && chmod 640 /etc/freepbx.conf \
    && /var/lib/asterisk/bin/fwconsole setting AMPMGRPASS "${BUILD_AMI_PASS}" \
    && sed -i "s/^[[:space:]]*secret[[:space:]]*=.*/secret = ${BUILD_AMI_PASS}/" /etc/asterisk/manager.conf \
    && asterisk -rx "manager reload" \
    && /var/lib/asterisk/bin/fwconsole chown \
    && /var/lib/asterisk/bin/fwconsole reload \
    && /var/lib/asterisk/bin/fwconsole ma enablerepo standard extended \
    && /var/lib/asterisk/bin/fwconsole ma downloadinstall arimanager asteriskinfo filestore backup bulkhandler timeconditions \
    && /var/lib/asterisk/bin/fwconsole ma disable ucp \
    && /var/lib/asterisk/bin/fwconsole reload \
    && mysql -u root asteriskcdrdb -e "CREATE TABLE IF NOT EXISTS queue_log (id INT PRIMARY KEY AUTO_INCREMENT, time VARCHAR(26) DEFAULT NULL, callid VARCHAR(32) DEFAULT NULL, queuename VARCHAR(32) DEFAULT NULL, agent VARCHAR(32) DEFAULT NULL, event VARCHAR(32) DEFAULT NULL, data1 VARCHAR(100) DEFAULT NULL, data2 VARCHAR(100) DEFAULT NULL, data3 VARCHAR(100) DEFAULT NULL, data4 VARCHAR(100) DEFAULT NULL, data5 VARCHAR(100) DEFAULT NULL, created TIMESTAMP DEFAULT CURRENT_TIMESTAMP);" \
    && mysql -u root asterisk -e "UPDATE freepbx_settings SET value='yes' WHERE keyword='DEVICE_SIP_SENDRPID'; UPDATE freepbx_settings SET value='90' WHERE keyword='TRUNK_RING_TIMER'; UPDATE freepbx_settings SET value='WAV' WHERE keyword='MIXMON_FORMAT'; UPDATE freepbx_settings SET value='Asia/Ho_Chi_Minh' WHERE keyword='PHPTIMEZONE'; UPDATE freepbx_settings SET value='1' WHERE keyword IN ('SIGNATURECHECK','AMPDISABLELOG','PM2DISABLELOG','AS_DISPLAY_READONLY_SETTINGS','AS_OVERRIDE_READONLY','SYS_STATS_DISABLE','DEVICE_REMOVE_MAILBOX','SERVERINTITLE','MODULEADMINWGET'); UPDATE freepbx_settings SET value='0' WHERE keyword IN ('CEL_ENABLED','VIEW_FW_STATUS','LAUNCH_AGI_AS_FASTAGI','AMPBADNUMBER','LOG_OUT_MESSAGES','USERESMWIBLF'); UPDATE freepbx_settings SET value='/opt/pre_reload.sh' WHERE keyword='PRE_RELOAD';" \
    && /var/lib/asterisk/bin/fwconsole stop || true \
    && asterisk -rx "core stop now" || true \
    && service mariadb stop \
    && touch /etc/freepbx.initialized \
    && cp /defaults/etc/asterisk_custom/extensions_custom.conf /etc/asterisk/extensions_custom.conf \
    && cp /defaults/etc/asterisk_custom/extensions_override_freepbx.conf /etc/asterisk/extensions_override_freepbx.conf \
    && chown asterisk:asterisk /etc/asterisk/extensions_custom.conf /etc/asterisk/extensions_override_freepbx.conf \
    && chmod 664 /etc/asterisk/extensions_custom.conf /etc/asterisk/extensions_override_freepbx.conf \
    && mkdir -p /defaults/etc /defaults/var/lib /defaults/var/www /defaults/var/spool /defaults/var/log \
    && tar -czf /defaults/etc/asterisk.tar.gz -C /etc/asterisk . \
    && tar -czf /defaults/etc/apache2.tar.gz -C /etc/apache2 . \
    && tar -czf /defaults/var/lib/asterisk.tar.gz -C /var/lib/asterisk . \
    && tar -czf /defaults/var/lib/mysql.tar.gz -C /var/lib/mysql . \
    && tar -czf /defaults/var/www/html.tar.gz -C /var/www/html . \
    && tar -czf /defaults/var/spool/asterisk.tar.gz -C /var/spool/asterisk . \
    && tar -czf /defaults/var/log/asterisk.tar.gz -C /var/log/asterisk . \
    && find /var/lib/asterisk -type d -name ".ssh" -exec rm -rf {} + 2>/dev/null || true \
    && find /root -type d -name ".ssh" -exec rm -rf {} + 2>/dev/null || true \
    && find / -type f -name "id_rsa*" -delete 2>/dev/null || true \
    && find / -type f -name "id_dsa*" -delete 2>/dev/null || true \
    && find / -type f -name "id_ecdsa*" -delete 2>/dev/null || true \
    && find / -type f -name "id_ed25519*" -delete 2>/dev/null || true \
    && find / -type f -name "known_hosts" -delete 2>/dev/null || true \
    && find / -type f -name "authorized_keys" -delete 2>/dev/null || true \
    && chown -R asterisk:asterisk /etc/freepbx.conf /var/www/html /var/lib/asterisk \
    && chmod 640 /etc/freepbx.conf \
    && chmod -R 755 /var/www/html /var/lib/asterisk \
    && usermod -a -G asterisk www-data \
    && usermod -a -G www-data asterisk \
    && rm -f /var/www/html/index.html \
    && rm -f /usr/sbin/policy-rc.d \
    && cd / && rm -rf /usr/src/freepbx* /root/.npm /root/.cache /var/lib/apt/lists/* /tmp/* /var/tmp/*

# 12. Copy startup script and helper synchronizer
COPY devops/voicecall-sync-env /usr/local/bin/voicecall-sync-env
COPY start.sh /start.sh
RUN chmod +x /usr/local/bin/voicecall-sync-env /start.sh

# 13. Healthcheck definition
HEALTHCHECK --interval=20s --timeout=10s --retries=3 --start-period=60s \
  CMD asterisk -rx "core show version" || exit 1

# 14. Expose standard VoIP & Recording ports
EXPOSE 80/tcp 881/tcp 443/tcp 5060/udp 5060/tcp 5061/tcp 10000-20000/udp

# 15. Entrypoint
ENTRYPOINT ["/start.sh"]
