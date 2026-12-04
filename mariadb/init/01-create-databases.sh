#!/bin/sh
# Chạy một lần khi MariaDB khởi tạo volume lần đầu.
# MYSQL_DATABASE (cti_tplus) đã được image tạo. Tạo thêm DB cho micti và cấp quyền cho user CTI.
set -e
mariadb -uroot -p"${MYSQL_ROOT_PASSWORD}" <<SQL
CREATE DATABASE IF NOT EXISTS contact_popup_prod CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON contact_popup_prod.* TO '${MYSQL_USER}'@'%';
FLUSH PRIVILEGES;
SQL
