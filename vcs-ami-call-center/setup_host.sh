#!/bin/bash
set -e

# Load environment variables from .env if present
if [ -f .env ]; then
    set -a
    # shellcheck disable=SC1091
    source .env
    set +a
fi

TEMP_CONTAINER="voicecall-pbx-init"
IMAGE_NAME=${IMAGE_NAME:-voicecall-pbx:22.11.0}
DATA_DIR=${DATA_DIR:-/data/voicecall}

echo "=================================================="
echo "VoiceCall PBX Data Initializer"
echo "Image:    $IMAGE_NAME"
echo "Data Dir: $DATA_DIR"
echo "=================================================="

echo "1. Cleaning up any previous temp container..."
docker rm -f "$TEMP_CONTAINER" 2>/dev/null || true

echo "2. Creating container filesystem snapshot (docker create)..."
docker create --name "$TEMP_CONTAINER" "$IMAGE_NAME" >/dev/null

echo "3. Creating host directories at $DATA_DIR..."
mkdir -p "$DATA_DIR/var/lib/asterisk"
mkdir -p "$DATA_DIR/var/spool/asterisk"
mkdir -p "$DATA_DIR/var/log/asterisk"
mkdir -p "$DATA_DIR/etc/asterisk"
mkdir -p "$DATA_DIR/etc/apache2"
mkdir -p "$DATA_DIR/var/lib/mysql"
mkdir -p "$DATA_DIR/var/www/html"

echo "4. Extracting initial data and configurations from image to host..."
if docker cp "$TEMP_CONTAINER:/defaults/var/lib/asterisk.tar.gz" /tmp/asterisk.tar.gz 2>/dev/null; then
    echo "   Extracting from optimized seed archives..."
    tar -xzf /tmp/asterisk.tar.gz -C "$DATA_DIR/var/lib/asterisk/" && rm -f /tmp/asterisk.tar.gz
    docker cp "$TEMP_CONTAINER:/defaults/var/spool/asterisk.tar.gz" /tmp/spool.tar.gz 2>/dev/null && tar -xzf /tmp/spool.tar.gz -C "$DATA_DIR/var/spool/asterisk/" && rm -f /tmp/spool.tar.gz || true
    docker cp "$TEMP_CONTAINER:/defaults/var/log/asterisk.tar.gz" /tmp/log.tar.gz 2>/dev/null && tar -xzf /tmp/log.tar.gz -C "$DATA_DIR/var/log/asterisk/" && rm -f /tmp/log.tar.gz || true
    docker cp "$TEMP_CONTAINER:/defaults/etc/asterisk.tar.gz" /tmp/etc.tar.gz 2>/dev/null && tar -xzf /tmp/etc.tar.gz -C "$DATA_DIR/etc/asterisk/" && rm -f /tmp/etc.tar.gz || true
    docker cp "$TEMP_CONTAINER:/defaults/etc/apache2.tar.gz" /tmp/apache2.tar.gz 2>/dev/null && tar -xzf /tmp/apache2.tar.gz -C "$DATA_DIR/etc/apache2/" && rm -f /tmp/apache2.tar.gz || true
    docker cp "$TEMP_CONTAINER:/defaults/var/lib/mysql.tar.gz" /tmp/mysql.tar.gz 2>/dev/null && tar -xzf /tmp/mysql.tar.gz -C "$DATA_DIR/var/lib/mysql/" && rm -f /tmp/mysql.tar.gz || true
    docker cp "$TEMP_CONTAINER:/defaults/var/www/html.tar.gz" /tmp/html.tar.gz 2>/dev/null && tar -xzf /tmp/html.tar.gz -C "$DATA_DIR/var/www/html/" && rm -f /tmp/html.tar.gz || true
else
    docker cp "$TEMP_CONTAINER:/defaults/var/lib/asterisk/." "$DATA_DIR/var/lib/asterisk/" 2>/dev/null || docker cp "$TEMP_CONTAINER:/var/lib/asterisk/." "$DATA_DIR/var/lib/asterisk/"
    docker cp "$TEMP_CONTAINER:/defaults/var/spool/asterisk/." "$DATA_DIR/var/spool/asterisk/" 2>/dev/null || docker cp "$TEMP_CONTAINER:/var/spool/asterisk/." "$DATA_DIR/var/spool/asterisk/"
    docker cp "$TEMP_CONTAINER:/defaults/var/log/asterisk/." "$DATA_DIR/var/log/asterisk/" 2>/dev/null || docker cp "$TEMP_CONTAINER:/var/log/asterisk/." "$DATA_DIR/var/log/asterisk/"
    docker cp "$TEMP_CONTAINER:/defaults/etc/asterisk/." "$DATA_DIR/etc/asterisk/" 2>/dev/null || docker cp "$TEMP_CONTAINER:/etc/asterisk/." "$DATA_DIR/etc/asterisk/"
    docker cp "$TEMP_CONTAINER:/etc/apache2/." "$DATA_DIR/etc/apache2/" 2>/dev/null || true
    docker cp "$TEMP_CONTAINER:/defaults/var/lib/mysql/." "$DATA_DIR/var/lib/mysql/" 2>/dev/null || docker cp "$TEMP_CONTAINER:/var/lib/mysql/." "$DATA_DIR/var/lib/mysql/"
    docker cp "$TEMP_CONTAINER:/defaults/var/www/html/." "$DATA_DIR/var/www/html/" 2>/dev/null || docker cp "$TEMP_CONTAINER:/var/www/html/." "$DATA_DIR/var/www/html/"
fi

echo "5. Ensuring essential Asterisk & custom dialplan configurations exist..."
if [ ! -s "$DATA_DIR/etc/asterisk/modules.conf" ]; then
    echo "   Creating seed modules.conf..."
    cat > "$DATA_DIR/etc/asterisk/modules.conf" <<'EOF'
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
fi

# Non-destructive copy of custom dialplan configs if missing or empty on host
for dialplan_file in extensions_custom.conf extensions_override_freepbx.conf; do
    if [ ! -s "$DATA_DIR/etc/asterisk/${dialplan_file}" ] && [ -s "./config/asterisk/${dialplan_file}" ]; then
        echo "   Seeding $DATA_DIR/etc/asterisk/${dialplan_file}..."
        cp "./config/asterisk/${dialplan_file}" "$DATA_DIR/etc/asterisk/${dialplan_file}"
    fi
done

echo "6. Setting least-privilege host directory permissions (AMI-9)..."
chmod 700 "$DATA_DIR/var/lib/mysql" 2>/dev/null || true
chmod 750 "$DATA_DIR/etc/asterisk" "$DATA_DIR/var/log/asterisk" 2>/dev/null || true
find "$DATA_DIR/etc/asterisk" -type d -exec chmod 750 {} + 2>/dev/null || true
find "$DATA_DIR/etc/asterisk" -type f -exec chmod 640 {} + 2>/dev/null || true
find "$DATA_DIR/var/log/asterisk" -type d -exec chmod 750 {} + 2>/dev/null || true
find "$DATA_DIR/var/log/asterisk" -type f -exec chmod 640 {} + 2>/dev/null || true
chmod 755 "$DATA_DIR/var/www/html" "$DATA_DIR/var/spool/asterisk" "$DATA_DIR/var/lib/asterisk" 2>/dev/null || true
if [ -d "$DATA_DIR/var/lib/asterisk/.ssh" ]; then
    chmod 700 "$DATA_DIR/var/lib/asterisk/.ssh" 2>/dev/null || true
    chmod 600 "$DATA_DIR/var/lib/asterisk/.ssh"/* 2>/dev/null || true
fi

echo "7. Cleaning up temporary container..."
docker rm -f "$TEMP_CONTAINER" >/dev/null 2>&1 || true

echo "=================================================="
echo "Setup completed successfully!"
echo "Data is ready at: $DATA_DIR"
echo "You can now run: docker compose up -d"
echo "=================================================="
