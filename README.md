# VCS Call Center - dịch vụ chạy trên Dockhand

Repo này chứa các dịch vụ backend. App giao diện (Softphone, Full Page, Ticket nav) chạy trên Freshdesk Cloud và không nằm ở đây.

| Thư mục | Vai trò | Cổng |
|---|---|---|
| `cti-backend/` | REST API CTI (Laravel) | 8182 |
| `node-connector/` | micti: sự kiện cuộc gọi và giám sát hàng đợi (WebSocket) | 3001, 3002 |
| `voicecall_vcs/` | Tổng đài Asterisk 22 + FreePBX 17 | 5060 (UDP/TCP), RTP 10000-20000 (UDP) |

Mỗi thư mục có `.env.example`. Sao chép thành `.env` và điền giá trị thật trên máy chủ. Không commit `.env`.

Chưa gồm bộ WebRTC (miwebrtc, db_miwebrtc, rtpengine); cần bổ sung để gọi/nghe bằng softphone trên trình duyệt.

## Triển khai trên Dockhand

Hai stack riêng:

1. **Tổng đài**: `voicecall_vcs/docker-compose.yml` (network host, privileged). Triển khai trước. Cần `.env` theo `voicecall_vcs/.env.example`.
2. **Dịch vụ CTI**: `docker-compose.yml` ở thư mục gốc (MariaDB, cti-backend, nginx-cti, micti). Điền biến theo `.env.example`.

Nginx công bố cổng 8182 (domain API trỏ vào đây). micti công bố 3001 (sự kiện cuộc gọi) và 3002 (giám sát), cả hai dùng WebSocket.

Sau lần chạy đầu (đã thử: tạo đủ 30 bảng trong `cti_tplus`):

```
docker exec -u www-data vcs-cti-backend php artisan migrate --force
```

Rồi nạp bảng `groups`, `group_hotline` (lấy từ Mitek) vào DB `contact_popup_prod` của micti. DB này đã được tạo sẵn nhưng trống.

