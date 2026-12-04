<?php

namespace App\Http\Controllers\Managers;

use App\Http\Controllers\Controller;
use App\Models\CtiRole;
use App\Models\CtiUserRole;
use App\Models\FreshdeskConfig;
use App\Models\Group;
use App\Services\ReportShifts;
use Illuminate\Http\Request;

/**
 * Ca trực của tenant (cti_report_shifts): báo cáo #5 chia khung giờ theo ca; quản trị trên tab "Máy nhánh & Phân quyền" > "Ca trực"
 * Endpoint: POST /api/v1/report-shifts/list, POST /api/v1/report-shifts/save
 */
class ReportShiftController extends Controller
{
    private function resolveTenant(Request $request)
    {
        $secret = trim((string) ($request->header('X-Secret') ?: $request->input('secret')));

        return $secret === '' ? null : Group::where('secret', $secret)->first();
    }

    private function error($code, $message)
    {
        return response()->json(['code' => $code, 'message' => $message], $code);
    }

    /**
     * Agent thuộc tenant và có quyền quản trị CTI (vai trò cti_admin hoặc được cấp admin.manage_users / tab.settings)
     */
    private function isTenantAdmin($tenantId, $fdUserId)
    {
        if (! FreshdeskConfig::where('groupId', $tenantId)->where('fd_userId', $fdUserId)->exists()) {
            return false;
        }
        $roleCode = CtiUserRole::roleOf((int) $tenantId, (string) $fdUserId);
        if ((string) $roleCode === 'cti_admin') {
            return true;
        }
        $role = CtiRole::findForTenant((int) $tenantId, (string) $roleCode);
        $permissions = ($role && is_array($role->permissions)) ? $role->permissions : [];

        return in_array('admin.manage_users', $permissions, true) || in_array('tab.settings', $permissions, true);
    }

    /**
     * Danh sách ca trực của tenant
     * Endpoint: POST /api/v1/report-shifts/list [secret]
     */
    public function list(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error(403, 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.');
        }
        try {
            return response()->json(['code' => 200, 'message' => 'Success', 'data' => ReportShifts::present(ReportShifts::load($tenant->id))], 200);
        } catch (\Throwable $e) {
            \Log::error('[ReportShiftController@list] Lỗi đọc ca trực: '.$e->getMessage());

            return $this->error(500, 'Lỗi máy chủ khi đọc ca trực');
        }
    }

    /**
     * Lưu toàn bộ ca trực của tenant (các ca phủ kín 24 giờ, không chồng nhau); chỉ quản trị CTI
     * Endpoint: POST /api/v1/report-shifts/save [secret, fd_user_id, shifts[{shift_name, start_time, end_time}]]
     */
    public function save(Request $request)
    {
        $tenant = $this->resolveTenant($request);
        if (! $tenant) {
            return $this->error(403, 'Phiên làm việc không hợp lệ. Vui lòng tải lại trang.');
        }
        $fdUserId = trim((string) $request->input('fd_user_id'));
        if ($fdUserId === '' || ! $this->isTenantAdmin($tenant->id, $fdUserId)) {
            return $this->error(403, 'Không có quyền quản trị ca trực');
        }

        [$shifts, $validationError] = ReportShifts::validate($request->input('shifts'));
        if ($shifts === null) {
            return $this->error(400, $validationError);
        }

        try {
            ReportShifts::replace($tenant->id, $shifts, $fdUserId);

            return response()->json(['code' => 200, 'message' => 'Đã lưu ca trực', 'data' => ReportShifts::present($shifts)], 200);
        } catch (\Throwable $e) {
            \Log::error('[ReportShiftController@save] Lỗi lưu ca trực: '.$e->getMessage());

            return $this->error(500, 'Lỗi máy chủ khi lưu ca trực');
        }
    }
}
