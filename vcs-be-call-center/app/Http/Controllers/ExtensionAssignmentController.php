<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\CtiAuth;
use App\Models\FreshdeskConfig;
use App\Models\Group;
use App\Models\UserCtiLog;
use App\Services\AsteriskAmiService;
use App\Services\Mibe\MictiClient;
use App\Services\MitekNative\SharedTables;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Hai API đổi máy nhánh, viết lại từ mibe để mibe giữ nguyên mã nguồn gốc của Mitek
 * (tài liệu 35 mục 5). Đường dẫn, tham số và phản hồi giữ như bản trong mibe.
 *
 * - updateUserCTI: Softphone đổi máy Hotdesk.
 * - updateUserFreshdesk: Full Page lưu cấu hình máy nhánh của nhân viên.
 */
final class ExtensionAssignmentController extends Controller
{
    /** Mã lỗi máy nhánh đã gán cho người khác: app nhận biết bằng mã này, không so khớp câu chữ. */
    public const EXTENSION_IN_USE = 'extension_in_use';

    private const AGENT_NOT_FOUND = 'Không tìm thấy nhân viên này trong tenant.';

    private const OWN_ACCOUNT_ONLY = 'Chỉ đổi được máy nhánh của chính tài khoản đang đăng nhập.';

    public function __construct(private readonly MictiClient $micti) {}

    /**
     * POST /api/v1/updateUserCTI [fd_email, fd_userid, extension, device]
     */
    public function updateUserCti(Request $request): Response
    {
        foreach (['fd_email' => self::AGENT_NOT_FOUND, 'fd_userid' => self::AGENT_NOT_FOUND, 'extension' => 'Chưa chọn máy nhánh.', 'device' => 'Chưa chọn loại thiết bị (WebRTC / Softphone).'] as $field => $message) {
            if (empty($request->input($field))) {
                return $this->reply(406, $message);
            }
        }

        $extension = (string) $request->input('extension');
        // Chỉ tìm trong tenant của token (middleware cti đã ghi đè groupId)
        $check = FreshdeskConfig::where('groupId', $request->input('groupId'))
            ->where('fd_email', $request->input('fd_email'))
            ->where('fd_userId', $request->input('fd_userid'))
            ->first();
        if (! $check) {
            return $this->reply(406, self::AGENT_NOT_FOUND);
        }

        // Hotdesk chỉ đổi máy của chính tài khoản đang đăng nhập (finding T3): danh tính trong body phải khớp token
        $claims = (array) $request->attributes->get(CtiAuth::CLAIMS_ATTRIBUTE, []);
        if (isset($claims['sub']) && (int) $claims['sub'] !== (int) $check->id) {
            \Log::warning("[updateUserCTI] Từ chối: tài khoản {$claims['sub']} đổi máy nhánh của tài khoản {$check->id}");

            return $this->reply(403, self::OWN_ACCOUNT_ONLY);
        }
        if (! $this->tenantHasExtension((int) $check->groupId, $extension)) {
            return $this->reply(406, "Máy nhánh {$extension} không thuộc tổng đài của bạn. Vui lòng chọn máy nhánh khác.");
        }

        // Kiểm tra trùng và ghi trong cùng giao dịch, khóa các dòng của tenant: hai người chọn cùng máy nhánh cùng lúc không thể cùng lọt
        $holder = DB::transaction(function () use ($check, $extension, $request) {
            $holder = $this->extensionHolder((int) $check->groupId, (int) $check->id, $extension);
            if ($holder !== null) {
                return $holder;
            }
            FreshdeskConfig::where('id', $check->id)->update([
                'extension' => $extension,
                'device' => $request->input('device'),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return null;
        });
        if ($holder !== null) {
            // Trả về Agent đang giữ máy nhánh để Softphone hiển thị tên trong cảnh báo; app nhận biết bằng error_code
            $holderName = (string) ($holder->fd_name ?: $holder->fd_email);

            return response([
                'code' => 406,
                'error_code' => self::EXTENSION_IN_USE,
                'message' => "Máy nhánh {$extension} đang được gán cho {$holderName}.",
                'agent_name' => $holderName,
            ], 406);
        }

        $this->releaseOldExtension($check, $extension, 'updateUserCTI');
        $this->micti->reloadConfig('updateUserCTI');

        return $this->reply(200, 'Success');
    }

    /**
     * POST /api/v1/integration/freshdesk/updateUserFreshdesk [fd_userId, extension, status, type, device]
     */
    public function updateUserFreshdesk(Request $request): Response
    {
        $check = FreshdeskConfig::where('groupId', $request->input('groupId'))
            ->where('fd_userId', $request->input('fd_userId'))
            ->first();
        if (! $check) {
            return $this->reply(406, self::AGENT_NOT_FOUND);
        }

        $oldExtension = $check->extension;
        $newExtension = trim((string) $request->input('extension'));
        $hasExtension = $newExtension !== '' && $newExtension !== 'null';

        // Mỗi máy nhánh chỉ gán cho 1 nhân viên trong tenant (cùng quy tắc với Hotdesk updateUserCTI)
        $holder = DB::transaction(function () use ($check, $request, $newExtension, $hasExtension) {
            if ($hasExtension) {
                $holder = $this->extensionHolder((int) $check->groupId, (int) $check->id, $newExtension);
                if ($holder !== null) {
                    return $holder;
                }
            }
            FreshdeskConfig::where('id', $check->id)->update([
                'extension' => $request->input('extension'),
                'status' => $request->input('status'),
                'type' => $this->nullableText($request->input('type')),
                'device' => $this->nullableText($request->input('device')),
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            return null;
        });
        if ($holder !== null) {
            $holderName = $holder->fd_name ?: $holder->fd_email;

            return $this->reply(406, "Máy nhánh {$newExtension} đang được gán cho {$holderName}");
        }

        $this->releaseOldExtension($check, $hasExtension ? $newExtension : '', 'updateUserFreshdesk');
        $this->micti->reloadConfig('updateUserFreshdesk');

        // Log CTI logout khi máy nhánh bị gỡ về rỗng
        if (empty($request->input('extension')) && ! empty($oldExtension)) {
            UserCtiLog::create([
                'extension' => $oldExtension,
                'fd_email' => $check->fd_email,
                'type' => 'logout',
                // mibe ghi id tài khoản Mitek; backend này không có, ghi 0 như khi mibe không đọc được token Mitek
                'created_by' => 0,
            ]);
        }

        return $this->reply(200, 'Update success');
    }

    /**
     * Máy nhánh có nằm trong danh sách máy nhánh (group_hotline.extensions) của tenant không.
     */
    private function tenantHasExtension(int $tenantId, string $extension): bool
    {
        foreach (SharedTables::table('group_hotline')->where('groupId', $tenantId)->pluck('extensions') as $list) {
            if (in_array($extension, array_map('trim', explode(',', (string) $list)), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dòng khác trong tenant đang giữ máy nhánh (khóa dòng, gọi trong transaction).
     */
    private function extensionHolder(int $tenantId, int $selfId, string $extension): ?FreshdeskConfig
    {
        $rows = FreshdeskConfig::where('groupId', $tenantId)->lockForUpdate()->get(['id', 'extension', 'fd_name', 'fd_email']);
        foreach ($rows as $row) {
            if ((int) $row->id !== $selfId && (string) $row->extension === $extension) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Máy nhánh cũ không còn thuộc Agent: rút khỏi hàng đợi (Agent tự tham gia lại bằng máy mới).
     */
    private function releaseOldExtension(FreshdeskConfig $check, string $newExtension, string $context): void
    {
        $tenantGroup = Group::query()->find((int) $check->groupId);
        AsteriskAmiService::releaseOldExtensionQueues(
            $check->extension,
            $newExtension,
            $tenantGroup ? $tenantGroup->connector_server : null,
            'ExtensionAssignmentController@'.$context,
        );
    }

    private function nullableText(mixed $value): mixed
    {
        return $value === 'null' ? null : $value;
    }

    private function reply(int $code, string $message): Response
    {
        return response(['code' => $code, 'message' => $message], $code);
    }
}
