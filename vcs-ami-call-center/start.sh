#!/bin/bash
set -e

# ==============================================================================
# 1. Environment & Port Configurations
# ==============================================================================
HTTP_PORT=${HTTP_PORT:-80}
HTTPS_PORT=${HTTPS_PORT:-443}
RECORDING_PORT=${RECORDING_PORT:-881}
DB_PORT=${DB_PORT:-3306}
AMI_PORT=${AMI_PORT:-5038}
PJSIP_PORT=${PJSIP_PORT:-5060}
SIP_PORT=${SIP_PORT:-5160}
RTP_START=${RTP_START:-10000}
RTP_END=${RTP_END:-20000}
DB_BIND_ADDRESS=${DB_BIND_ADDRESS:-127.0.0.1}
AMI_BIND_ADDR=${AMI_BIND_ADDR:-127.0.0.1}
AMI_LOCAL_HOST="${AMI_BIND_ADDR}"
[ "${AMI_LOCAL_HOST}" = "0.0.0.0" ] && AMI_LOCAL_HOST="127.0.0.1"
RECORDING_ALLOWED_IPS=$(echo "${RECORDING_ALLOWED_IPS:-127.0.0.1 ::1}" | tr ',' ' ' | xargs)
ADMIN_ALLOWED_IPS=$(echo "${ADMIN_ALLOWED_IPS:-127.0.0.1 ::1}" | tr ',' ' ' | xargs)
[ -z "${RECORDING_ALLOWED_IPS}" ] && RECORDING_ALLOWED_IPS="127.0.0.1 ::1"
[ -z "${ADMIN_ALLOWED_IPS}" ] && ADMIN_ALLOWED_IPS="127.0.0.1 ::1"

# Defensive guard against Asterisk ARI / WebRTC port 8088 collision
if [ "${HTTP_PORT}" = "8088" ]; then
    echo "[WARNING] HTTP_PORT cannot be 8088 (reserved for Asterisk ARI/WebRTC). Auto-switching to 8078..."
    HTTP_PORT=8078
fi
if [ "${RECORDING_PORT}" = "8088" ]; then
    echo "[WARNING] RECORDING_PORT cannot be 8088 (reserved for Asterisk ARI/WebRTC). Auto-switching to 881..."
    RECORDING_PORT=881
fi

# Số ngày giữ file ghi âm WAV gốc; 0 (mặc định) = không xóa, giá trị sai định dạng cũng coi như không xóa
RECORDING_WAV_KEEP_DAYS=${RECORDING_WAV_KEEP_DAYS:-0}
if ! [[ "${RECORDING_WAV_KEEP_DAYS}" =~ ^(0|[1-9][0-9]{0,3})$ ]]; then
    echo "[WARNING] RECORDING_WAV_KEEP_DAYS must be a whole number of days: WAV recordings will not be deleted."
    RECORDING_WAV_KEEP_DAYS=0
fi

# Persist active runtime environment for background utilities & post-restore hooks
cat > /etc/voicecall.env <<EOF
HTTP_PORT=${HTTP_PORT}
HTTPS_PORT=${HTTPS_PORT}
RECORDING_PORT=${RECORDING_PORT}
DB_PORT=${DB_PORT}
AMI_PORT=${AMI_PORT}
PJSIP_PORT=${PJSIP_PORT}
SIP_PORT=${SIP_PORT}
RTP_START=${RTP_START}
RTP_END=${RTP_END}
DB_BIND_ADDRESS='${DB_BIND_ADDRESS}'
AMI_BIND_ADDR='${AMI_BIND_ADDR}'
RECORDING_ALLOWED_IPS='${RECORDING_ALLOWED_IPS}'
ADMIN_ALLOWED_IPS='${ADMIN_ALLOWED_IPS}'
EOF
chown root:asterisk /etc/voicecall.env 2>/dev/null || true
chmod 640 /etc/voicecall.env

echo "=================================================="
echo "Starting VoiceCall PBX Container"
echo "HTTP: $HTTP_PORT | RECORDING: $RECORDING_PORT | DB: $DB_PORT | AMI: $AMI_PORT"
echo "PJSIP: $PJSIP_PORT | SIP: $SIP_PORT | RTP: $RTP_START-$RTP_END"
echo "=================================================="

# ==============================================================================
# 2. Volume Auto-Seeding (From /defaults if mounted volume is empty)
# ==============================================================================
auto_seed_volume() {
    local target_dir=$1
    local seed_path=$2
    local check_file=$3

    if [ ! -e "${target_dir}/${check_file}" ]; then
        echo "[Auto-Init] Volume ${target_dir} is empty. Seeding from ${seed_path}..."
        mkdir -p "${target_dir}"
        if [ -f "${seed_path}.tar.gz" ]; then
            tar -xzf "${seed_path}.tar.gz" -C "${target_dir}"
        elif [ -d "${seed_path}" ]; then
            cp -rp "${seed_path}/." "${target_dir}/"
        fi
    fi
}

auto_seed_volume "/etc/asterisk" "/defaults/etc/asterisk" "asterisk.conf"
auto_seed_volume "/etc/apache2" "/defaults/etc/apache2" "apache2.conf"
auto_seed_volume "/var/lib/asterisk" "/defaults/var/lib/asterisk" "bin"
auto_seed_volume "/var/www/html" "/defaults/var/www/html" "admin"
auto_seed_volume "/var/lib/mysql" "/defaults/var/lib/mysql" "mysql"
auto_seed_volume "/var/spool/asterisk" "/defaults/var/spool/asterisk" "monitor"
auto_seed_volume "/var/log/asterisk" "/defaults/var/log/asterisk" "full"

# Populate any missing default Asterisk config files without overwriting existing host configs
if [ -d /defaults/etc/asterisk ]; then
    cp -n -rp /defaults/etc/asterisk/. /etc/asterisk/ 2>/dev/null || true
elif [ -f /defaults/etc/asterisk.tar.gz ] && [ ! -f /etc/asterisk/asterisk.conf ]; then
    tar -xzf /defaults/etc/asterisk.tar.gz -C /etc/asterisk/ 2>/dev/null || true
fi

# Non-destructive seeding of custom dialplan files (never overwrites host edits/audits)
for dialplan_file in extensions_custom.conf extensions_override_freepbx.conf confbridge_custom.conf; do
    if [ ! -s "/etc/asterisk/${dialplan_file}" ] && [ -s "/defaults/etc/asterisk_custom/${dialplan_file}" ]; then
        echo "[Auto-Init] Seeding /etc/asterisk/${dialplan_file} from image defaults..."
        cp "/defaults/etc/asterisk_custom/${dialplan_file}" "/etc/asterisk/${dialplan_file}"
        chown asterisk:asterisk "/etc/asterisk/${dialplan_file}" 2>/dev/null || true
        chmod 664 "/etc/asterisk/${dialplan_file}" 2>/dev/null || true
    fi
done

# ConfBridge: make sure confbridge.conf loads confbridge_custom.conf (conference / supervisor listen profiles)
touch /etc/asterisk/confbridge.conf
grep -qE '^[[:space:]]*#include[[:space:]]+confbridge_custom\.conf' /etc/asterisk/confbridge.conf \
    || echo '#include confbridge_custom.conf' >> /etc/asterisk/confbridge.conf

# NAT settings for PJSIP, rendered from env on every start (file is ours: marker line below).
# PBX_EXTERNAL_IP: public IP seen by phones / trunks. PBX_LOCAL_NETS: comma separated CIDRs that are NOT NATed.
NAT_CONF=/etc/asterisk/pjsip.transports_custom_post.conf
NAT_MARKER="; managed-by-start.sh (PBX_EXTERNAL_IP / PBX_LOCAL_NETS)"
if [ -n "${PBX_EXTERNAL_IP:-}" ]; then
    if [ ! -s "$NAT_CONF" ] || head -n 1 "$NAT_CONF" | grep -qF "$NAT_MARKER"; then
        {
            echo "$NAT_MARKER"
            for transport in 0.0.0.0-udp 0.0.0.0-tcp; do
                echo "[${transport}](+)"
                echo "external_media_address=${PBX_EXTERNAL_IP}"
                echo "external_signaling_address=${PBX_EXTERNAL_IP}"
                echo "${PBX_LOCAL_NETS:-}" | tr ',' '\n' | sed 's/[[:space:]]//g' | grep -v '^$' | sed 's/^/local_net=/'
                echo
            done
        } > "$NAT_CONF"
        chown asterisk:asterisk "$NAT_CONF" 2>/dev/null || true
        chmod 664 "$NAT_CONF" 2>/dev/null || true
        echo "[Init] Wrote $NAT_CONF (external IP ${PBX_EXTERNAL_IP})"
    else
        echo "[WARNING] $NAT_CONF was edited by hand; PBX_EXTERNAL_IP ignored."
    fi
elif [ -s "$NAT_CONF" ] && head -n 1 "$NAT_CONF" | grep -qF "$NAT_MARKER"; then
    : > "$NAT_CONF"
    echo "[Init] PBX_EXTERNAL_IP is empty: cleared generated $NAT_CONF"
fi

# WebRTC (WSS gốc của Asterisk), dựng lại từ biến môi trường mỗi lần khởi động vào các khối có đánh dấu,
# nên các dòng viết tay trong cùng file được giữ nguyên. WEBRTC_EXTENSIONS rỗng thì các khối bị xoá.
#   WEBRTC_EXTENSIONS : máy nhánh đăng ký từ trình duyệt, ví dụ "2000-2004,2008"
#   WEBRTC_WSS_PORT   : cổng HTTPS/WSS của Asterisk (mặc định 8089)
#   WEBRTC_CERT_FILE / WEBRTC_KEY_FILE : chuỗi chứng chỉ và khóa riêng của tên miền WSS (đường dẫn trong container).
#                       Để trống thì giữ chứng chỉ mặc định của FreePBX.
AST_ETC=${AST_ETC:-/etc/asterisk}

# set_managed_block FILE ID CONTENT: thay khối đánh dấu ID trong FILE bằng CONTENT (CONTENT rỗng thì xoá khối).
set_managed_block() {
    local file=$1 id=$2 content=$3
    local begin="; BEGIN managed-by-start.sh ${id}"
    local end="; END managed-by-start.sh ${id}"
    touch "$file"
    # Bỏ khối cũ và các dòng trống cuối file để mỗi lần chạy cho cùng một kết quả
    awk -v b="$begin" -v e="$end" '
        $0 == b { skip = 1; next }
        $0 == e { skip = 0; next }
        skip { next }
        /^[[:space:]]*$/ { blanks++; next }
        { while (blanks > 0) { print ""; blanks-- } print }
    ' "$file" > "${file}.tmp"
    cat "${file}.tmp" > "$file"
    rm -f "${file}.tmp"
    if [ -n "$content" ]; then
        [ -s "$file" ] && echo >> "$file"
        printf '%s\n%s\n%s\n' "$begin" "$content" "$end" >> "$file"
    fi
    chown asterisk:asterisk "$file" 2>/dev/null || true
    chmod 664 "$file" 2>/dev/null || true
}

# expand_extension_list "2000-2002,2008": in mỗi máy nhánh một dòng; mục sai định dạng bị bỏ qua kèm cảnh báo.
expand_extension_list() {
    local item first last
    for item in $(echo "$1" | tr ',' ' '); do
        case "$item" in
            *-*)
                first=${item%-*}
                last=${item#*-}
                if [[ "$first" =~ ^[0-9]+$ && "$last" =~ ^[0-9]+$ && "$first" -le "$last" ]]; then
                    seq "$first" "$last"
                else
                    echo "[WARNING] WEBRTC_EXTENSIONS: ignoring '${item}'" >&2
                fi
                ;;
            *)
                if [[ "$item" =~ ^[0-9]+$ ]]; then
                    echo "$item"
                else
                    echo "[WARNING] WEBRTC_EXTENSIONS: ignoring '${item}'" >&2
                fi
                ;;
        esac
    done
}

# ICE: công bố IP công khai thay cho IP nội bộ trong candidate của Asterisk. Trình duyệt ngoài mạng nội bộ
# (hoặc ở VLAN khác) không tới được IP nội bộ nên mất tiếng cả hai chiều nếu thiếu khai báo này.
#   PBX_INTERNAL_IP : IP nội bộ của máy chủ PBX (vd 10.10.210.61); PBX_EXTERNAL_IP : IP công khai.
render_webrtc_ice_config() {
    local rtp_file="${AST_ETC}/rtp_custom.conf"
    set_managed_block "$rtp_file" webrtc-ice ""
    if [ -z "${PBX_EXTERNAL_IP:-}" ] || [ -z "${PBX_INTERNAL_IP:-}" ]; then
        echo "[WARNING] PBX_INTERNAL_IP / PBX_EXTERNAL_IP not both set: WebRTC browsers outside the PBX network will have no audio."
        return 0
    fi
    if grep -qE '^\[ice_host_candidates\]' "$rtp_file"; then
        echo "[WARNING] $rtp_file already has [ice_host_candidates] by hand; not adding one."
        return 0
    fi
    set_managed_block "$rtp_file" webrtc-ice "$(printf '[ice_host_candidates]\n%s => %s,include_local' "$PBX_INTERNAL_IP" "$PBX_EXTERNAL_IP")"
}

render_webrtc_config() {
    local wss_port=${WEBRTC_WSS_PORT:-8089}
    local exts endpoints="" http="" transport=""
    local transport_file="${AST_ETC}/pjsip.transports_custom.conf"

    exts=$(expand_extension_list "${WEBRTC_EXTENSIONS:-}")

    if [ -n "$exts" ]; then
        endpoints=$(for ext in $exts; do printf '[%s](+)\nwebrtc=yes\n' "$ext"; done)
        http=$(printf 'enabled=yes\ntlsenable=yes\ntlsbindaddr=0.0.0.0:%s' "$wss_port")

        if [ -n "${WEBRTC_CERT_FILE:-}" ] && [ -n "${WEBRTC_KEY_FILE:-}" ]; then
            if [ -s "$WEBRTC_CERT_FILE" ] && [ -s "$WEBRTC_KEY_FILE" ]; then
                chown asterisk:asterisk "$WEBRTC_CERT_FILE" "$WEBRTC_KEY_FILE" 2>/dev/null || true
                chmod 600 "$WEBRTC_KEY_FILE" 2>/dev/null || true
                http=$(printf '%s\ntlscertfile=%s\ntlsprivatekey=%s' "$http" "$WEBRTC_CERT_FILE" "$WEBRTC_KEY_FILE")
            else
                echo "[WARNING] WEBRTC_CERT_FILE / WEBRTC_KEY_FILE not found: keeping the default HTTPS certificate."
            fi
        fi
    fi

    set_managed_block "${AST_ETC}/pjsip.endpoint_custom_post.conf" webrtc-endpoints "$endpoints"
    set_managed_block "${AST_ETC}/http_custom.conf" webrtc-http "$http"

    # Transport wss: bỏ qua nếu đã có khối viết tay (tránh khai báo trùng)
    set_managed_block "$transport_file" webrtc-wss ""
    if [ -n "$exts" ]; then
        if grep -qE '^[[:space:]]*protocol[[:space:]]*=[[:space:]]*wss' "$transport_file"; then
            echo "[WARNING] $transport_file already defines a wss transport by hand; not adding one."
        else
            transport=$(printf '[0.0.0.0-wss]\ntype=transport\nprotocol=wss\nbind=0.0.0.0')
            if [ -n "${PBX_EXTERNAL_IP:-}" ]; then
                transport=$(printf '%s\nexternal_media_address=%s\nexternal_signaling_address=%s' "$transport" "$PBX_EXTERNAL_IP" "$PBX_EXTERNAL_IP")
                local local_nets
                local_nets=$(echo "${PBX_LOCAL_NETS:-}" | tr ',' '\n' | sed 's/[[:space:]]//g' | grep -v '^$' | sed 's/^/local_net=/' || true)
                [ -n "$local_nets" ] && transport=$(printf '%s\n%s' "$transport" "$local_nets")
            fi
            set_managed_block "$transport_file" webrtc-wss "$transport"
        fi
        render_webrtc_ice_config
        echo "[Init] WebRTC enabled for extensions: $(echo "$exts" | tr '\n' ' ')(WSS port ${wss_port})"
    else
        set_managed_block "${AST_ETC}/rtp_custom.conf" webrtc-ice ""
        echo "[Init] WEBRTC_EXTENSIONS is empty: WebRTC blocks removed"
    fi
}
render_webrtc_config

# Ensure modules.conf exists and enforces cdr_csv.so + cdr_custom.so
if [ ! -s /etc/asterisk/modules.conf ]; then
    echo "[Init] Creating /etc/asterisk/modules.conf..."
    cat > /etc/asterisk/modules.conf <<EOF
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
    chown asterisk:asterisk /etc/asterisk/modules.conf 2>/dev/null || true
    chmod 644 /etc/asterisk/modules.conf 2>/dev/null || true
else
    sed -i '/^[[:space:]]*noload[[:space:]]*=>\?[[:space:]]*cdr_csv\.so/d' /etc/asterisk/modules.conf 2>/dev/null || true
    sed -i '/^[[:space:]]*noload[[:space:]]*=>\?[[:space:]]*cdr_custom\.so/d' /etc/asterisk/modules.conf 2>/dev/null || true
    grep -qE '^[[:space:]]*load[[:space:]]*=>?[[:space:]]*cdr_csv\.so' /etc/asterisk/modules.conf || echo "load = cdr_csv.so" >> /etc/asterisk/modules.conf
    grep -qE '^[[:space:]]*load[[:space:]]*=>?[[:space:]]*cdr_custom\.so' /etc/asterisk/modules.conf || echo "load = cdr_custom.so" >> /etc/asterisk/modules.conf
fi

# Ensure cdr_custom.conf exists for cdr_custom.so (Master.csv)
if [ ! -s /etc/asterisk/cdr_custom.conf ] || ! grep -q "Master.csv" /etc/asterisk/cdr_custom.conf 2>/dev/null; then
    echo "[Init] Creating /etc/asterisk/cdr_custom.conf (Master.csv)..."
    cat > /etc/asterisk/cdr_custom.conf <<'EOF'
[mappings]
Master.csv => ${CSV_QUOTE(${CDR(clid)})},${CSV_QUOTE(${CDR(src)})},${CSV_QUOTE(${CDR(dst)})},${CSV_QUOTE(${CDR(dcontext)})},${CSV_QUOTE(${CDR(channel)})},${CSV_QUOTE(${CDR(dstchannel)})},${CSV_QUOTE(${CDR(lastapp)})},${CSV_QUOTE(${CDR(lastdata)})},${CSV_QUOTE(${CDR(start)})},${CSV_QUOTE(${CDR(answer)})},${CSV_QUOTE(${CDR(end)})},${CSV_QUOTE(${CDR(duration)})},${CSV_QUOTE(${CDR(billsec)})},${CSV_QUOTE(${CDR(disposition)})},${CSV_QUOTE(${CDR(amaflags)})},${CSV_QUOTE(${CDR(accountcode)})},${CSV_QUOTE(${CDR(uniqueid)})},${CSV_QUOTE(${CDR(userfield)})},${CDR(sequence)}
EOF
    chown asterisk:asterisk /etc/asterisk/cdr_custom.conf 2>/dev/null || true
    chmod 664 /etc/asterisk/cdr_custom.conf 2>/dev/null || true
fi

# Ensure [csv] section exists in cdr_non_general_custom.conf for cdr_csv.so
if ! grep -q "\[csv\]" /etc/asterisk/cdr_non_general_custom.conf 2>/dev/null; then
    echo "[Init] Configuring [csv] in /etc/asterisk/cdr_non_general_custom.conf..."
    cat >> /etc/asterisk/cdr_non_general_custom.conf <<'EOF'

[csv]
usegmtime=yes
loguniqueid=yes
loguserfield=yes
accountlogs=yes
newcdrcolumns=yes
EOF
    chown asterisk:asterisk /etc/asterisk/cdr_non_general_custom.conf 2>/dev/null || true
    chmod 664 /etc/asterisk/cdr_non_general_custom.conf 2>/dev/null || true
fi

# Ensure queue_log & queue_log_to_file are enabled in logger_general_custom.conf
touch /etc/asterisk/logger_general_custom.conf
grep -qE '^[[:space:]]*queue_log[[:space:]]*=' /etc/asterisk/logger_general_custom.conf || echo "queue_log=yes" >> /etc/asterisk/logger_general_custom.conf
grep -qE '^[[:space:]]*queue_log_to_file[[:space:]]*=' /etc/asterisk/logger_general_custom.conf || echo "queue_log_to_file=yes" >> /etc/asterisk/logger_general_custom.conf
chown asterisk:asterisk /etc/asterisk/logger_general_custom.conf 2>/dev/null || true
chmod 664 /etc/asterisk/logger_general_custom.conf 2>/dev/null || true

# Ensure CDR Master.csv and queue_log files exist with correct asterisk ownership
mkdir -p /var/log/asterisk/cdr-csv /var/log/asterisk/cdr-custom
touch /var/log/asterisk/cdr-csv/Master.csv /var/log/asterisk/cdr-custom/Master.csv /var/log/asterisk/queue_log
chown -R asterisk:asterisk /var/log/asterisk/cdr-csv /var/log/asterisk/cdr-custom /var/log/asterisk/queue_log 2>/dev/null || true
chmod 664 /var/log/asterisk/cdr-csv/Master.csv /var/log/asterisk/cdr-custom/Master.csv /var/log/asterisk/queue_log 2>/dev/null || true

# ==============================================================================
# 3. Runtime Directories, Machine-ID & Permissions
# ==============================================================================
if [ ! -s /etc/machine-id ]; then
    cat /proc/sys/kernel/random/uuid | tr -d '-' > /etc/machine-id
    chmod 444 /etc/machine-id
fi
mkdir -p /var/lib/dbus
ln -sf /etc/machine-id /var/lib/dbus/machine-id

rm -f /run/mysqld/mysqld.sock /run/mysqld/mysqld.pid /tmp/mysql.sock 2>/dev/null || true
rm -f /var/run/asterisk/asterisk.pid /var/run/asterisk/asterisk.ctl 2>/dev/null || true
mkdir -p /run/mysqld /var/run/asterisk /var/log/asterisk /var/log/asterisk/cdr-custom /var/log/asterisk/cdr-csv /var/lib/asterisk /var/spool/asterisk /var/spool/asterisk/backup /var/spool/asterisk/monitor
chown -R mysql:mysql /run/mysqld /var/lib/mysql
chmod 755 /run/mysqld
chmod 700 /var/lib/mysql 2>/dev/null || true

# Fast least-privilege permission sync (avoid recursive chown on /var/spool/asterisk/monitor)
echo "[Init] Setting up least-privilege directory permissions..."
chown -R asterisk:asterisk /var/run/asterisk /var/log/asterisk /var/lib/asterisk /etc/asterisk /var/www/html 2>/dev/null || true
chmod 750 /var/run/asterisk /var/log/asterisk /etc/asterisk 2>/dev/null || true
find /etc/asterisk -type d -exec chmod 750 {} + 2>/dev/null || true
find /etc/asterisk -type f -exec chmod 640 {} + 2>/dev/null || true
find /var/log/asterisk -type d -exec chmod 750 {} + 2>/dev/null || true
find /var/log/asterisk -type f -exec chmod 640 {} + 2>/dev/null || true
find /var/www/html -type d -exec chmod 755 {} + 2>/dev/null || true
find /var/www/html -type f -exec chmod 644 {} + 2>/dev/null || true
chmod 755 /var/lib/asterisk 2>/dev/null || true
if [ -f /etc/freepbx.conf ]; then
    chown asterisk:asterisk /etc/freepbx.conf 2>/dev/null || true
    chmod 640 /etc/freepbx.conf 2>/dev/null || true
fi

chown asterisk:asterisk /var/spool/asterisk /var/spool/asterisk/monitor /var/spool/asterisk/backup 2>/dev/null || true
chmod 750 /var/spool/asterisk /var/spool/asterisk/monitor /var/spool/asterisk/backup 2>/dev/null || true

# ------------------------------------------------------------------------------
# SSH & Backup/Restore Environment Setup
# ------------------------------------------------------------------------------
if [ ! -e /home/asterisk ]; then
    ln -s /var/lib/asterisk /home/asterisk 2>/dev/null || true
fi

mkdir -p /var/spool/asterisk/backup
chown -R asterisk:asterisk /var/spool/asterisk/backup
chmod 775 /var/spool/asterisk/backup

mkdir -p /var/lib/asterisk/.ssh
touch /var/lib/asterisk/.ssh/authorized_keys

if [ ! -s /var/lib/asterisk/.ssh/id_ecdsa ] || [ ! -s /var/lib/asterisk/.ssh/id_ecdsa.pub ]; then
    echo "[Init] Generating Asterisk ECDSA 521 SSH keypair for FreePBX Backup..."
    rm -f /var/lib/asterisk/.ssh/id_ecdsa /var/lib/asterisk/.ssh/id_ecdsa.pub 2>/dev/null || true
    ssh-keygen -t ecdsa -b 521 -f /var/lib/asterisk/.ssh/id_ecdsa -N "" -C "asterisk@${HOSTNAME:-pbx}" 2>/dev/null || true
fi

if [ ! -s /var/lib/asterisk/.ssh/id_rsa ] || [ ! -s /var/lib/asterisk/.ssh/id_rsa.pub ]; then
    echo "[Init] Generating Asterisk RSA 4096 SSH keypair..."
    ssh-keygen -t rsa -b 4096 -f /var/lib/asterisk/.ssh/id_rsa -N "" -C "asterisk@${HOSTNAME:-pbx}" 2>/dev/null || true
fi

chmod 700 /var/lib/asterisk/.ssh
chmod 600 /var/lib/asterisk/.ssh/authorized_keys 2>/dev/null || true
chmod 600 /var/lib/asterisk/.ssh/id_* 2>/dev/null || true
chmod 644 /var/lib/asterisk/.ssh/id_*.pub 2>/dev/null || true
chown -R asterisk:asterisk /var/lib/asterisk/.ssh

# ------------------------------------------------------------------------------
# PHP 8.2 Security Hardening Verification
# ------------------------------------------------------------------------------
for php_conf in /etc/php/*/apache2/php.ini /etc/php/*/cli/php.ini; do
    if [ -f "$php_conf" ]; then
        sed -i 's/\(^upload_max_filesize = \).*/\11024M/' "$php_conf" 2>/dev/null || true
        sed -i 's/\(^post_max_size = \).*/\11024M/' "$php_conf" 2>/dev/null || true
        sed -i 's/\(^memory_limit = \).*/\11024M/' "$php_conf" 2>/dev/null || true
        sed -i 's/\(^max_execution_time = \).*/\13600/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?expose_php\s*=.*/expose_php = Off/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?allow_url_include\s*=.*/allow_url_include = Off/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?enable_dl\s*=.*/enable_dl = Off/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?cgi\.fix_pathinfo\s*=.*/cgi.fix_pathinfo = 0/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?cgi\.force_redirect\s*=.*/cgi.force_redirect = 1/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?session\.cookie_httponly\s*=.*/session.cookie_httponly = 1/' "$php_conf" 2>/dev/null || true
        sed -i 's/^\(;*\)\?session\.use_strict_mode\s*=.*/session.use_strict_mode = 1/' "$php_conf" 2>/dev/null || true
    fi
done

# PATH & fwconsole symlinks
export PATH=$PATH:/var/lib/asterisk/bin
if [ -f /var/lib/asterisk/bin/fwconsole ]; then
    chmod +x /var/lib/asterisk/bin/* 2>/dev/null || true
    ln -sf /var/lib/asterisk/bin/fwconsole /usr/bin/fwconsole 2>/dev/null || true
    ln -sf /var/lib/asterisk/bin/fwconsole /usr/sbin/fwconsole 2>/dev/null || true
    ln -sf /var/lib/asterisk/bin/fwconsole /usr/local/bin/fwconsole 2>/dev/null || true
fi

# ==============================================================================
# 4. Patch Dynamic Ports, Local ODBC & Apache Hardening
# ==============================================================================
# MariaDB Server Config
cat > "/etc/mysql/mariadb.conf.d/50-server.cnf" << EOF
[server]
[mysqld]
user                    = mysql
port                    = ${DB_PORT}
socket                  = /run/mysqld/mysqld.sock
pid-file                = /run/mysqld/mysqld.pid
basedir                 = /usr
datadir                 = /var/lib/mysql
tmpdir                  = /tmp
lc-messages-dir         = /usr/share/mysql
lc-messages             = en_US
skip-external-locking
bind-address            = ${DB_BIND_ADDRESS}
expire_logs_days        = 10
character-set-server    = utf8mb4
collation-server        = utf8mb4_general_ci
max_allowed_packet      = 128M

[client-server]
socket                  = /run/mysqld/mysqld.sock
port                    = ${DB_PORT}

[embedded]
[mariadb]
EOF
chown mysql:mysql /etc/mysql/mariadb.conf.d/50-server.cnf
chmod 644 /etc/mysql/mariadb.conf.d/50-server.cnf

# FreePBX Bootstrap DB Port (use localhost unix socket so it works with any DB_BIND_ADDRESS)
if [ -f /etc/freepbx.conf ]; then
    sed -i -E "s/([\$]amp_conf\[['\"]AMPDBPORT['\"]\][[:space:]]*=[[:space:]]*).*/\1'${DB_PORT}';/g" /etc/freepbx.conf
    sed -i -E "s/([\$]amp_conf\[['\"]AMPDBHOST['\"]\][[:space:]]*=[[:space:]]*).*/\1'localhost';/g" /etc/freepbx.conf
fi

# MariaDB Connector/ODBC Configuration (Pure Local asteriskcdrdb only)
ODBC_LIB="/usr/lib/x86_64-linux-gnu/odbc/libmaodbc.so"
if [ ! -f "${ODBC_LIB}" ]; then
    ODBC_LIB="/usr/lib/x86_64-linux-gnu/libmaodbc.so"
fi
ln -sf "${ODBC_LIB}" /usr/lib/x86_64-linux-gnu/libmaodbc.so 2>/dev/null || true

cat > "/etc/odbcinst.ini" <<EOF
[MariaDB Unicode]
Driver=${ODBC_LIB}
Description=MariaDB Connector/ODBC(Unicode)
Threading=0
UsageCount=1

[MariaDB ODBC Driver]
Driver=${ODBC_LIB}
Description=MariaDB Connector/ODBC
Threading=0
UsageCount=1

[MySQL ODBC 5.3 Driver]
Driver=${ODBC_LIB}
Description=MariaDB Connector/ODBC (Compatibility Alias)
Threading=0
UsageCount=1

[MySQL ODBC 5.3 Unicode Driver]
Driver=${ODBC_LIB}
Description=MariaDB Connector/ODBC (Compatibility Alias)
Threading=0
UsageCount=1

[MySQL ODBC 8.0 Driver]
Driver=${ODBC_LIB}
Description=MariaDB Connector/ODBC (Compatibility Alias)
Threading=0
UsageCount=1
EOF

cat > "/etc/odbc.ini" <<EOF
[MySQL-asteriskcdrdb]
Description=Local MariaDB ODBC connection to 'asteriskcdrdb'
driver=MariaDB Unicode
server=localhost
database=asteriskcdrdb
Port=${DB_PORT}
Socket=/run/mysqld/mysqld.sock
option=3
Charset=utf8mb4
EOF

# AMI Port & Bind Address in Asterisk configs (AMI-3)
if [ -f /etc/asterisk/manager.conf ]; then
    sed -i "s/^[[:space:]]*port[[:space:]]*=.*/port = ${AMI_PORT}/g" /etc/asterisk/manager.conf
    if grep -qE '^[[:space:]]*bindaddr[[:space:]]*=' /etc/asterisk/manager.conf; then
        sed -i "s/^[[:space:]]*bindaddr[[:space:]]*=.*/bindaddr = ${AMI_BIND_ADDR}/g" /etc/asterisk/manager.conf
    else
        sed -i "/^\[general\]/a bindaddr = ${AMI_BIND_ADDR}" /etc/asterisk/manager.conf
    fi
fi
AMI_MGR_USER=$(awk '/^\[/{gsub(/[\[\]\r]/,""); if ($0 != "general") {print $0; exit}}' /etc/asterisk/manager.conf 2>/dev/null || true)
[ -z "${AMI_MGR_USER}" ] && AMI_MGR_USER="admin"
if [ "${AMI_LOCAL_HOST}" != "127.0.0.1" ]; then
    set_managed_block "${AST_ETC}/manager_custom.conf" ami-local-permit "$(printf '[%s](+)\npermit=%s/255.255.255.255' "${AMI_MGR_USER}" "${AMI_LOCAL_HOST}")"
else
    set_managed_block "${AST_ETC}/manager_custom.conf" ami-local-permit ""
fi
if [ -f /etc/amportal.conf ]; then
    sed -i "s/ASTMANAGERPORT=[0-9]*/ASTMANAGERPORT=${AMI_PORT}/g" /etc/amportal.conf
    sed -i "s/ASTMANAGERHOST=.*/ASTMANAGERHOST=${AMI_LOCAL_HOST}/g" /etc/amportal.conf
    if grep -q "^FORCED_ASTVERSION=" /etc/amportal.conf; then
        sed -i "s/FORCED_ASTVERSION=.*/FORCED_ASTVERSION=22.11.0/g" /etc/amportal.conf
    else
        echo "FORCED_ASTVERSION=22.11.0" >> /etc/amportal.conf
    fi
fi

# Asterisk RTP Range
if [ -f /etc/asterisk/rtp.conf ]; then
    sed -i "s/rtpstart=.*/rtpstart=${RTP_START}/g" /etc/asterisk/rtp.conf
    sed -i "s/rtpend=.*/rtpend=${RTP_END}/g" /etc/asterisk/rtp.conf
fi

# Disable default SSL & CGI modules to avoid port 443 conflict & PHP-CGI argument injection
rm -f /etc/apache2/sites-enabled/default-ssl.conf 2>/dev/null || true
a2dismod -f ssl cgi cgid proxy_fcgi >/dev/null 2>&1 || true
a2enmod rewrite headers php8.2 >/dev/null 2>&1 || true

# Apache Listen Ports (Web Admin + Static Recording Port)
{
    echo "Listen ${HTTP_PORT}"
    if [ -n "${RECORDING_PORT}" ] && [ "${RECORDING_PORT}" != "${HTTP_PORT}" ]; then
        echo "Listen ${RECORDING_PORT}"
    fi
} > /etc/apache2/ports.conf

# Suppress Apache FQDN resolution warning (AH00557 & AH00558)
echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf
a2enconf servername >/dev/null 2>&1 || ln -sf /etc/apache2/conf-available/servername.conf /etc/apache2/conf-enabled/servername.conf
if ! grep -q "^ServerName" /etc/apache2/apache2.conf 2>/dev/null; then
    echo "ServerName localhost" >> /etc/apache2/apache2.conf
fi

# Prevent OS & Apache version disclosure
if [ -f /etc/apache2/conf-available/security.conf ]; then
    sed -i 's/^ServerTokens .*/ServerTokens Prod/' /etc/apache2/conf-available/security.conf
    sed -i 's/^ServerSignature .*/ServerSignature Off/' /etc/apache2/conf-available/security.conf
    sed -i 's/^TraceEnable .*/TraceEnable Off/' /etc/apache2/conf-available/security.conf
fi

# Apache Security Hardening (Block hidden files, CGI injection & script execution in spool/assets)
cat > /etc/apache2/conf-available/security-hardening.conf <<'EOF'
# Block direct access to hidden files (.git, .env, .ssh, .htaccess)
<FilesMatch "^\.(?!well-known)">
    Require all denied
</FilesMatch>

# Mitigate CVE-2024-4577 / PHP-CGI Argument Injection
<LocationMatch "(?i)\.(php|phtml|phar|php[3-8]|inc|cgi|pl|py|sh)(/|$)">
    RewriteEngine On
    RewriteCond %{QUERY_STRING} ^(?:%ad|%2d|-)[a-zA-Z] [NC]
    RewriteRule .* - [F,L]
</LocationMatch>

# Strictly block script execution in spool/recording and static asset directories
<DirectoryMatch "^(/var/spool/asterisk|/var/www/html/admin/(assets|images)|/var/www/html/ucp/assets)">
    Options -Indexes -ExecCGI
    AllowOverride None
    <FilesMatch "(?i)\.(php|phtml|phar|php[3-8]|inc|cgi|pl|py|sh|bash)$">
        Require all denied
    </FilesMatch>
</DirectoryMatch>
EOF
a2enconf security-hardening >/dev/null 2>&1 || ln -sf /etc/apache2/conf-available/security-hardening.conf /etc/apache2/conf-enabled/security-hardening.conf

# Remove default Apache welcome page if present
if [ -f /var/www/html/index.html ]; then
    mv /var/www/html/index.html /var/www/html/index.html.bk 2>/dev/null || true
fi

# VirtualHost 1: FreePBX Admin Portal (HTTP_PORT)
cat > /etc/apache2/sites-available/000-default.conf <<EOF
<VirtualHost *:${HTTP_PORT}>
    ServerName localhost
    ServerAdmin webmaster@localhost
    DocumentRoot /var/www/html
    DirectoryIndex index.php index.html

    <Directory /var/www/html>
        Options -Indexes -ExecCGI +FollowSymLinks
        AllowOverride All
        Require ip ${ADMIN_ALLOWED_IPS}
    </Directory>

    <Location />
        AuthMerging And
        Require ip ${ADMIN_ALLOWED_IPS}
    </Location>

    RedirectMatch ^/$ /admin/

    ErrorLog \${APACHE_LOG_DIR}/error.log
    CustomLog \${APACHE_LOG_DIR}/access.log combined
</VirtualHost>
EOF
a2ensite 000-default >/dev/null 2>&1 || ln -sf /etc/apache2/sites-available/000-default.conf /etc/apache2/sites-enabled/000-default.conf

# VirtualHost 2: Static Call Recordings Server (RECORDING_PORT, e.g. 881)
# Serves static audio files ONLY; PHP and script execution are strictly disabled.
if [ -n "${RECORDING_PORT}" ] && [ "${RECORDING_PORT}" != "${HTTP_PORT}" ]; then
    cat > /etc/apache2/sites-available/001-recordings.conf <<EOF
<VirtualHost *:${RECORDING_PORT}>
    ServerName localhost
    DocumentRoot /var/spool/asterisk/monitor

    <Directory /var/spool/asterisk/monitor>
        Options -Indexes -ExecCGI -FollowSymLinks
        AllowOverride None
        php_flag engine off
        Require all denied
        <FilesMatch "(?i)\.(wav|mp3|ogg|gsm|ulaw|alaw)$">
            Require ip ${RECORDING_ALLOWED_IPS}
        </FilesMatch>
    </Directory>

    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "SAMEORIGIN"

    ErrorLog \${APACHE_LOG_DIR}/recordings-error.log
    CustomLog \${APACHE_LOG_DIR}/recordings-access.log combined
</VirtualHost>
EOF
    a2ensite 001-recordings >/dev/null 2>&1 || ln -sf /etc/apache2/sites-available/001-recordings.conf /etc/apache2/sites-enabled/001-recordings.conf
fi

# ==============================================================================
# 5. Start Core Services
# ==============================================================================
echo "Starting MariaDB..."
service mariadb start
ln -sf /run/mysqld/mysqld.sock /tmp/mysql.sock 2>/dev/null || true

# First-init MariaDB password rotation (AMI-1): unique random password persisted in volume
# Also re-syncs /etc/freepbx.conf (non-volume file) on container recreate so FreePBX stays connected.
DB_SECRET_FILE="/var/lib/mysql/.db_secret_initialized"
if [ ! -s "${DB_SECRET_FILE}" ]; then
    NEW_DB_PASS=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
    if mysql -u root -e "ALTER USER IF EXISTS 'asterisk'@'localhost' IDENTIFIED BY '${NEW_DB_PASS}'; ALTER USER IF EXISTS 'asterisk'@'127.0.0.1' IDENTIFIED BY '${NEW_DB_PASS}'; FLUSH PRIVILEGES;" 2>/dev/null; then
        printf '%s\n' "${NEW_DB_PASS}" > "${DB_SECRET_FILE}"
        chown root:root "${DB_SECRET_FILE}" 2>/dev/null || true
        chmod 600 "${DB_SECRET_FILE}" 2>/dev/null || true
        if [ -f /etc/asterisk/res_odbc_additional.conf ]; then
            sed -i "s/^[[:space:]]*password[[:space:]]*=>.*/password => ${NEW_DB_PASS}/g" /etc/asterisk/res_odbc_additional.conf
            chown asterisk:asterisk /etc/asterisk/res_odbc_additional.conf 2>/dev/null || true
            chmod 640 /etc/asterisk/res_odbc_additional.conf 2>/dev/null || true
        fi
        echo "[Security] Rotated initial MariaDB password for 'asterisk' inside persistent volume."
    fi
fi
if [ -s "${DB_SECRET_FILE}" ] && [ -f /etc/freepbx.conf ]; then
    ACTIVE_DB_PASS=$(tr -d '\r\n' < "${DB_SECRET_FILE}")
    sed -i -E "s/([\$]amp_conf\[['\"]AMPDBPASS['\"]\][[:space:]]*=[[:space:]]*).*/\1'${ACTIVE_DB_PASS}';/g" /etc/freepbx.conf
    chown asterisk:asterisk /etc/freepbx.conf 2>/dev/null || true
    chmod 640 /etc/freepbx.conf 2>/dev/null || true
fi

# Update SIP/PJSIP port settings in local MariaDB
mysql -u root asterisk -e "
INSERT INTO kvstore_Sipsettings (\`key\`, \`val\`, \`type\`, \`id\`) VALUES ('udpport-0.0.0.0', '${PJSIP_PORT}', NULL, 'noid') ON DUPLICATE KEY UPDATE val='${PJSIP_PORT}';
INSERT INTO kvstore_Sipsettings (\`key\`, \`val\`, \`type\`, \`id\`) VALUES ('tcpport-0.0.0.0', '${PJSIP_PORT}', NULL, 'noid') ON DUPLICATE KEY UPDATE val='${PJSIP_PORT}';
INSERT INTO kvstore_Sipsettings (\`key\`, \`val\`, \`type\`, \`id\`) VALUES ('rtpstart', '${RTP_START}', NULL, 'noid') ON DUPLICATE KEY UPDATE val='${RTP_START}';
INSERT INTO kvstore_Sipsettings (\`key\`, \`val\`, \`type\`, \`id\`) VALUES ('rtpend', '${RTP_END}', NULL, 'noid') ON DUPLICATE KEY UPDATE val='${RTP_END}';
INSERT INTO sipsettings (keyword, seq, type, data) VALUES ('bindport', 1, 0, '${SIP_PORT}') ON DUPLICATE KEY UPDATE data='${SIP_PORT}';
INSERT INTO sipsettings (keyword, seq, type, data) VALUES ('rtpstart', 1, 0, '${RTP_START}') ON DUPLICATE KEY UPDATE data='${RTP_START}';
INSERT INTO sipsettings (keyword, seq, type, data) VALUES ('rtpend', 1, 0, '${RTP_END}') ON DUPLICATE KEY UPDATE data='${RTP_END}';
UPDATE freepbx_settings SET value='${AMI_PORT}' WHERE keyword='ASTMANAGERPORT';
UPDATE freepbx_settings SET value='${AMI_LOCAL_HOST}' WHERE keyword='ASTMANAGERHOST';
UPDATE freepbx_settings SET value='22.11.0' WHERE keyword='FORCED_ASTVERSION';
" 2>/dev/null || true

# Clean up any legacy unsigned postrestorecommands inside signed backup module dir
rm -f /var/www/html/admin/modules/backup/hooks/postrestorecommands 2>/dev/null || true
cat > /usr/local/bin/postrestorecommands << "HOOKEOF"
#!/usr/bin/php -q
<?php
error_reporting(E_ALL);
date_default_timezone_set("UTC");
$commands = [
    "/usr/local/bin/voicecall-sync-env",
    "fwconsole util clearunuseddevices",
    "fwconsole epm rebuild all",
    "fwconsole chown",
    "fwconsole reload",
];
foreach ($commands as $command) {
    exec($command);
}
?>
HOOKEOF
chmod +x /usr/local/bin/postrestorecommands

# Sanitize pre_reload.sh & ensure SIGNATURECHECK is not disabled (AMI-5)
if [ -f /opt/pre_reload.sh ]; then
    sed -i "s/\r$//" /opt/pre_reload.sh 2>/dev/null || true
    sed -i "/SIGNATURECHECK/d" /opt/pre_reload.sh 2>/dev/null || true
    chmod +x /opt/pre_reload.sh 2>/dev/null || true
fi

# Ensure queue_log table exists in local asteriskcdrdb
mysql -u root -e "
CREATE DATABASE IF NOT EXISTS \`asteriskcdrdb\`;
CREATE TABLE IF NOT EXISTS \`asteriskcdrdb\`.\`queue_log\` (
  \`id\` int(11) NOT NULL AUTO_INCREMENT,
  \`time\` varchar(26) DEFAULT NULL,
  \`callid\` varchar(32) DEFAULT NULL,
  \`queuename\` varchar(32) DEFAULT NULL,
  \`agent\` varchar(32) DEFAULT NULL,
  \`event\` varchar(32) DEFAULT NULL,
  \`data1\` varchar(100) DEFAULT NULL,
  \`data2\` varchar(100) DEFAULT NULL,
  \`data3\` varchar(100) DEFAULT NULL,
  \`data4\` varchar(100) DEFAULT NULL,
  \`data5\` varchar(100) DEFAULT NULL,
  \`created\` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (\`id\`),
  KEY \`time\` (\`time\`),
  KEY \`callid\` (\`callid\`),
  KEY \`queuename\` (\`queuename\`),
  KEY \`agent\` (\`agent\`),
  KEY \`event\` (\`event\`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
" 2>/dev/null || true

# Danh sách file ghi âm: voicecall-recordings.php ghi file đã ghi xong, CTI đẩy lên S3 rồi đổi status thành 'stored'.
# CTI cần quyền UPDATE trên riêng bảng này (README mục 7)
mysql -u root -e "
CREATE TABLE IF NOT EXISTS \`asteriskcdrdb\`.\`recording_archive\` (
  \`id\` int unsigned NOT NULL AUTO_INCREMENT,
  \`path\` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  \`call_id\` varchar(100) NOT NULL,
  \`wav_bytes\` bigint unsigned NOT NULL,
  \`status\` varchar(16) NOT NULL DEFAULT 'pending',
  \`ogg_file\` varchar(255) DEFAULT NULL,
  \`attempts\` int unsigned NOT NULL DEFAULT 0,
  \`retry_at\` datetime DEFAULT NULL,
  \`updated_at\` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (\`id\`),
  UNIQUE KEY \`path\` (\`path\`),
  KEY \`call_id\` (\`call_id\`),
  KEY \`status\` (\`status\`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
" || echo "[WARNING] Could not create asteriskcdrdb.recording_archive: recordings will not be pushed to S3 and no WAV file will be deleted."

# Tài khoản CSDL riêng của voicecall-recordings.php, chỉ dùng được bảng trên (AMI-10).
# Mật khẩu tạo mới mỗi lần khởi động, nằm trong file chỉ root đọc được
RECORDINGS_DB_PASS=$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')
(umask 077 && printf '%s\n' "${RECORDINGS_DB_PASS}" > /run/voicecall-recordings.key)
mysql -u root <<SQL || echo "[WARNING] Could not create the database account of voicecall-recordings.php: recordings will not be pushed to S3 and no WAV file will be deleted."
CREATE OR REPLACE USER 'voicecall_recordings'@'localhost' IDENTIFIED BY '${RECORDINGS_DB_PASS}';
GRANT SELECT, INSERT, UPDATE, DELETE ON asteriskcdrdb.recording_archive TO 'voicecall_recordings'@'localhost';
SQL

# Lịch chạy của danh sách ghi âm; RECORDING_WAV_KEEP_DAYS=0 thì không có dòng clean nên không file nào bị xóa
RECORDINGS_SCRIPT=/usr/local/bin/voicecall-recordings.php
RECORDINGS_CRON=/etc/cron.d/voicecall-recordings
rm -f "${RECORDINGS_CRON}"
if [ -f "${RECORDINGS_SCRIPT}" ]; then
    {
        echo "# Generated by start.sh on every start"
        echo "* * * * * root php ${RECORDINGS_SCRIPT} scan > /proc/1/fd/1 2>&1"
        if [ "${RECORDING_WAV_KEEP_DAYS}" -gt 0 ]; then
            echo "7 * * * * root php ${RECORDINGS_SCRIPT} clean --days=${RECORDING_WAV_KEEP_DAYS} > /proc/1/fd/1 2>&1"
        fi
    } > "${RECORDINGS_CRON}"
    chmod 644 "${RECORDINGS_CRON}"
    echo "[Init] Recording list enabled; original WAV files: $([ "${RECORDING_WAV_KEEP_DAYS}" -gt 0 ] && echo "deleted after ${RECORDING_WAV_KEEP_DAYS} days once S3 has them" || echo "never deleted")"
else
    echo "[WARNING] ${RECORDINGS_SCRIPT} is missing (old image): recordings will not be pushed to S3 and no WAV file will be deleted."
fi

echo "Starting Apache2..."
service apache2 start

echo "Starting Cron Daemon..."
service cron start

echo "Starting Asterisk..."
pkill -9 asterisk 2>/dev/null || true
sleep 1
asterisk -U asterisk -G asterisk

echo "Waiting for Asterisk & AMI to be fully ready..."
for i in $(seq 1 30); do
    boot_status=$(asterisk -rx "core waitfullybooted" 2>&1 || true)
    if [[ "$boot_status" == *"Asterisk has fully booted"* ]]; then
        if (echo > /dev/tcp/${AMI_LOCAL_HOST}/${AMI_PORT}) >/dev/null 2>&1; then
            echo "Asterisk is fully booted and AMI port ${AMI_LOCAL_HOST}:${AMI_PORT} is open."
            break
        fi
    fi
    sleep 1
done

# Reload FreePBX
if command -v fwconsole >/dev/null 2>&1; then
    fwconsole reload || true
elif [ -f /var/lib/asterisk/bin/fwconsole ]; then
    /var/lib/asterisk/bin/fwconsole reload || true
fi

# Ensure CDR Custom & CSV modules are loaded and active
if ! asterisk -rx "module show like cdr_custom.so" 2>/dev/null | grep -q "Running"; then
    asterisk -rx "module load cdr_custom.so" 2>/dev/null || true
fi
if ! asterisk -rx "module show like cdr_csv.so" 2>/dev/null | grep -q "Running"; then
    asterisk -rx "module load cdr_csv.so" 2>/dev/null || true
fi

# Ensure Asterisk built-in mini-HTTP server (ARI) is bound on 8088
if ! asterisk -rx "http show status" 2>/dev/null | grep -q "Server Enabled and Bound to"; then
    touch /var/www/html/admin/modules/core/etc/http.conf 2>/dev/null || touch /etc/asterisk/http.conf
    asterisk -rx "module reload http" 2>/dev/null || true
fi

# ==============================================================================
# 6. Service Health Monitoring & Keep-Alive Loop
# ==============================================================================
echo "=================================================="
echo "VoiceCall PBX System is UP and running."
echo "=================================================="

check_service() {
    service "$1" status >/dev/null 2>&1
    return $?
}

while true; do
    if ! check_service apache2; then
        echo "[Monitor] Apache is down, restarting..."
        service apache2 start
    fi
    if ! check_service cron; then
        echo "[Monitor] Cron is down, restarting..."
        service cron start
    fi
    if ! pgrep -x asterisk > /dev/null && ! asterisk -rx "core show version" >/dev/null 2>&1; then
        echo "[Monitor] Asterisk is down, restarting..."
        asterisk -U asterisk -G asterisk
    fi
    if ! check_service mariadb; then
        echo "[Monitor] MariaDB is down, restarting..."
        service mariadb start
    fi
    sleep 10
done
