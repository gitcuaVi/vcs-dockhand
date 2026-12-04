# VCS Call Center - dịch vụ chạy trên Dockhand

Repo này chứa các dịch vụ backend. App giao diện (Softphone, Full Page, Ticket nav) chạy trên Freshdesk Cloud và không nằm ở đây.

| Thư mục | Vai trò | Cổng |
|---|---|---|
| `cti-backend/` | REST API CTI (Laravel) | 8182 |
| `node-connector/` | micti: sự kiện cuộc gọi và giám sát hàng đợi (WebSocket) | 3001, 3002 |
| `voicecall_vcs/` | Tổng đài Asterisk 22 + FreePBX 17 | 5060 (UDP/TCP), RTP 10000-20000 (UDP) |

Mỗi thư mục có `.env.example`. Sao chép thành `.env` và điền giá trị thật trên máy chủ. Không commit `.env`.

Chưa gồm bộ WebRTC (miwebrtc, db_miwebrtc, rtpengine); cần bổ sung để gọi/nghe bằng softphone trên trình duyệt.
