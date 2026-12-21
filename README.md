# VCS Call Center - dịch vụ chạy trên Dockhand

Repo này chứa các dịch vụ backend, sắp theo đúng cấu trúc của các repo VCS (mỗi thư mục cấp một ứng dụng tương ứng một repo). App giao diện (Softphone, Full Page, Ticket nav) chạy trên Freshdesk Cloud và không nằm ở đây.

| Thư mục | Repo VCS tương ứng | Vai trò | Cổng |
|---|---|---|---|
| `vcs-ami-call-center/` | vcs-ami-call-center | Tổng đài Asterisk 22 + FreePBX 17 | 5060 (UDP/TCP), WSS 8089 (TCP), RTP 10000-20000 (UDP) |
| `vcs-be-call-center/` | vcs-be-call-center | REST API CTI (Laravel) | 8182 |
| `vcs-be-call-center/docker-compose.yml` | vcs-be-call-center | Compose stack CTI (cạnh Dockerfile) | |
| `vcs-be-call-center/deploy/` | vcs-be-call-center | Phần phụ của stack CTI: nginx, micti, `.env.example` | |
| `vcs-be-call-center/deploy/node-connector/` | vcs-be-call-center | micti: sự kiện cuộc gọi và giám sát hàng đợi (WebSocket) | 3001, 3002 |

Mỗi nơi có `.env.example`. Giá trị thật khai trong Dockhand (hoặc `.env` cạnh compose khi chạy tay). Không commit `.env`.

Chưa gồm bộ WebRTC phía proxy (miwebrtc, db_miwebrtc, rtpengine). WebRTC dùng WSS gốc của Asterisk, cấu hình bằng biến `WEBRTC_*` trong `vcs-ami-call-center/.env.example`.

## Triển khai trên Dockhand

Hai stack riêng:

1. **Tổng đài**: compose ở `vcs-ami-call-center/docker-compose.yml` (network host, `cap_add: NET_RAW/NET_ADMIN`, không dùng `privileged`). Triển khai trước. Biến theo `vcs-ami-call-center/.env.example`.
2. **Dịch vụ CTI**: compose ở `vcs-be-call-center/docker-compose.yml` (MariaDB, cti-backend, cti-scheduler, nginx-cti, micti). Biến theo `vcs-be-call-center/deploy/.env.example`. `cti-backend` build từ gốc `vcs-be-call-center/`.

Lưu ý: Dockhand chỉ chép thư mục chứa file compose vào thư mục stack, nên compose phải nằm ở thư mục chứa đủ Dockerfile và các thư mục phụ nó dùng (không đặt compose trong `deploy/` rồi dùng `context: ..`).

Nginx công bố cổng 8182 (domain API trỏ vào đây). micti công bố 3001 (sự kiện cuộc gọi) và 3002 (giám sát), cả hai dùng WebSocket.

Sau lần chạy đầu (đã thử: tạo đủ 30 bảng trong `cti_tplus`):

```
docker exec -u www-data vcs-cti-backend php artisan migrate --force
```

micti đọc bảng `groups`, `group_hotline` từ chính DB của cti-backend (`cti_tplus`), do lệnh migrate tạo. Không cần DB riêng cho micti.
