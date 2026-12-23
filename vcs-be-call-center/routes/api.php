<?php

declare(strict_types=1);

use App\Http\Controllers\CtiAuthController;
use App\Http\Controllers\ExtensionAssignmentController;
use App\Http\Controllers\MitekApiController;
use App\Http\Controllers\PbxAdminController;
use App\Http\Controllers\RetryNoteRearmController;
use App\Http\Controllers\RetryStatusController;
use App\Http\Controllers\TenantAdminController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API CTI (tiền tố /api do bootstrap/app.php gắn)
|--------------------------------------------------------------------------
| Đường dẫn giữ nguyên như khi còn nằm trong mibe để app Freshdesk không phải sửa.
*/

// 0. Xác thực CTI: login chỉ nhận request qua Freshdesk invokeTemplate (header X-CTI-App-Key),
//    refresh nhận refresh token qua header X-CTI-Refresh-Token
Route::prefix('v1/cti-auth')->group(function (): void {
    Route::post('/login', [CtiAuthController::class, 'login'])->middleware('cti.appkey')->name('cti-auth.login');
    Route::post('/refresh', [CtiAuthController::class, 'refresh'])->name('cti-auth.refresh');
});

// 10. API Mitek mà app dùng (tài liệu 35 mục 4 và 5, tài liệu 37): giữ đường dẫn của mibe, tự xử lý, không gọi mibe.
Route::prefix('v1')->middleware('cti')->group(function (): void {
    // 10.1. Tự xử lý: đổi máy nhánh (chống trùng trong transaction, rút máy cũ khỏi hàng đợi, nạp lại cấu hình micti)
    Route::post('/updateUserCTI', [ExtensionAssignmentController::class, 'updateUserCti'])->name('mitek.updateUserCTI');
    Route::post('/integration/freshdesk/updateUserFreshdesk', [ExtensionAssignmentController::class, 'updateUserFreshdesk'])
        ->middleware('cti.perm:admin.manage_users')->name('mitek.updateUserFreshdesk');

    // 10.2. API Mitek tự xử lý: [method, đường dẫn (giữ nguyên chữ hoa/thường như mibe), quyền bổ sung]
    $mitekApis = [
        // Blacklist (UC-CC-14, finding T2): quyền riêng blacklist.manage (mặc định Admin, Supervisor). Vai trò đã lưu quyền từ trước
        // chỉ có tab.history vẫn làm được như cũ; người chỉ có history.view_own (Agent xem cuộc của mình) không được chặn / gỡ chặn số.
        ['post', 'call/addBlacklist', 'blacklist.manage|tab.history'],
        ['post', 'call/removeBlacklist', 'blacklist.manage|tab.history'],
        ['post', 'call/getBlacklist', 'blacklist.manage|tab.history'],
        ['get', 'groupBySecret/{secret?}', 'tab.settings_view'],
        ['get', 'getQueueBySecret/{secret?}', null],
        ['get', 'getExtensionNameBySecret/{secret?}', null],
        ['get', 'call/getextensions', null],
        ['post', 'integration/freshdesk/getListUsers', 'tab.settings_view'],
    ];
    foreach ($mitekApis as [$method, $path, $permission]) {
        $route = Route::{$method}($path, [MitekApiController::class, 'handle'])
            ->defaults(MitekApiController::PATH_DEFAULT, $path)
            ->name('mitek.'.preg_replace('/[^A-Za-z0-9]+/', '.', trim(preg_replace('/\{\w+\??\}/', '', $path), '/')));
        if ($permission !== null) {
            $route->middleware('cti.perm:'.$permission);
        }
    }
});

// 11. Quản trị cấu hình tổng đài trong app, thay mife (tài liệu 38). Chỉ Admin (tab.settings).
Route::prefix('v1/cti-admin')->middleware(['cti', 'cti.perm:tab.settings'])->group(function (): void {
    Route::post('/agents/sync-freshdesk', [PbxAdminController::class, 'syncAgents'])->name('cti-admin.agents.sync');
    Route::get('/pbx-config', [PbxAdminController::class, 'show'])->name('cti-admin.pbx-config.show');
    Route::put('/pbx-config', [PbxAdminController::class, 'update'])->name('cti-admin.pbx-config.update');
});

// 12. Tab "Tenant & Kết nối" (tài liệu 39): cấu hình tenant thay mife. Chỉ Admin (admin.manage_users).
Route::prefix('v1/cti-admin')->middleware(['cti', 'cti.perm:admin.manage_users'])->group(function (): void {
    Route::get('/tenant', [TenantAdminController::class, 'show'])->name('cti-admin.tenant.show');
    Route::put('/tenant/{section}', [TenantAdminController::class, 'update'])
        ->where('section', 'general|sip|freshdesk|webhook')->name('cti-admin.tenant.update');
    // Trạng thái thử lại Ticket cuộc nhỡ / Private Note ghi âm + log cảnh báo của cron (chỉ đọc, chỉ tenant của token)
    // Giới hạn 60 lần/phút/tài khoản (chỉ route này), quá thì 429 kèm Retry-After
    Route::get('/retry-status', [RetryStatusController::class, 'show'])
        ->middleware('cti.ratelimit:'.RetryStatusController::RATE_LIMITER.','.RetryStatusController::MAX_PER_MINUTE)->name('cti-admin.retry-status');
    // Kích hoạt lại Private Note đã hết lượt của một Ticket (chỉ đặt lại trạng thái, cron mới gọi Freshdesk); 10 lần/phút/tài khoản
    Route::post('/retry-status/rearm-note', [RetryNoteRearmController::class, 'store'])
        ->middleware('cti.ratelimit:'.RetryNoteRearmController::RATE_LIMITER.','.RetryNoteRearmController::MAX_PER_MINUTE)->name('cti-admin.retry-status.rearm-note');
});

// 1-9. Route CTI (chép nguyên văn từ mibe routes/api.php, cùng đường dẫn, quyền và tên route)
Route::group(['prefix' => 'v1', 'namespace' => 'App\Http\Controllers\Managers', 'middleware' => 'cti'], function () {

    // 1. Quản lý Phòng Ban Freshdesk (Đồng bộ, Tra cứu)
    Route::group(['prefix' => 'freshdesk'], function () {
        Route::post('/sync-groups', 'CallTicketController@syncGroups')->name('freshdesk.sync-groups')->middleware('cti.perm:tab.settings');
        Route::get('/groups', 'CallTicketController@getGroups')->name('freshdesk.get-groups');
    });

    // 2. Quản lý Liên kết Cuộc gọi & Ticket Freshdesk (History, Reassign, Unlink, Missed Call)
    Route::group(['prefix' => 'calls'], function () {
        Route::post('/get-ticket-map', 'CallTicketController@getTicketMap')->name('calls.get-ticket-map');
        Route::post('/assign-ticket', 'CallTicketController@assignTicket')->name('calls.assign-ticket');
        Route::post('/unlink-ticket', 'CallTicketController@unlinkTicket')->name('calls.unlink-ticket');
        Route::post('/create-ticket-and-assign', 'CallTicketController@createTicketAndAssign')->name('calls.create-ticket-and-assign');
        Route::get('/by-ticket/{ticketId}', 'CallTicketController@getCallsByTicket')->name('calls.by-ticket');
        Route::post('/handle-missed-call', 'CallTicketController@handleMissedCall')->name('calls.handle-missed-call')->middleware('cti.perm:tab.history');
        // history.view_own: nghe / tải ghi âm của cuộc gọi của chính mình (controller kiểm từng cuộc, finding T11). tab.history gồm sẵn history.view_all
        Route::get('/{call_uniqueid}/recording', 'CallTicketController@getCallRecording')->name('calls.get-recording')->middleware('cti.perm:history.view_all|history.view_own|reports.view');
        Route::get('/{call_uniqueid}/recording/download', 'CallTicketController@downloadCallRecording')->name('calls.download-call-recording')->middleware('cti.perm:history.view_all|history.view_own|reports.view');
        Route::get('/download-recording', 'CallTicketController@downloadRecording')->name('calls.download-recording')->middleware('cti.perm:history.view_all|history.view_own|reports.view');
        Route::post('/supervisor-action', 'CallTicketController@supervisorAction')->name('calls.supervisor-action')->middleware('cti.perm:monitoring.view');
        Route::post('/conference-start', 'CallTicketController@startConferenceCall')->name('calls.conference-start');
        Route::post('/conference-end', 'CallTicketController@endConferenceCall')->name('calls.conference-end');
        Route::post('/conference-leave', 'CallTicketController@leaveConferenceCall')->name('calls.conference-leave');
        Route::post('/conference-merge', 'CallTicketController@mergeConferenceCall')->name('calls.conference-merge');
        Route::post('/conference-cancel', 'CallTicketController@cancelConferenceInvite')->name('calls.conference-cancel');
        Route::post('/conference-status', 'ConferenceStatusController@show')->name('calls.conference-status');
        // Contact + Ticket đang mở của khách theo số, lưu kết quả dùng chung để không vượt hạn mức API Freshdesk
        Route::post('/customer-tickets', 'CustomerTicketsController@show')->name('calls.customer-tickets');
        Route::post('/transfer-agents', 'CallTicketController@getTransferAgents')->name('calls.transfer-agents');
        Route::post('/flow-record', 'CallTicketController@recordFlowAction')->name('calls.flow-record');
        Route::post('/resolve-context', 'CallTicketController@resolveContextAction')->name('calls.resolve-context');
        Route::post('/resolve-live-call', 'LiveCallController@resolve')->name('calls.resolve-live-call');
        // Danh sách chọn Agent / Máy nhánh dùng chung cho Lịch sử cuộc gọi và Báo cáo hiệu suất
        Route::post('/filter-options', 'CallReportController@filterOptions')->name('calls.filter-options')->middleware('cti.perm:history.view_all|history.view_own|reports.view');
        Route::post('/check-wrapup', 'CallTicketController@checkWrapup')->name('calls.check-wrapup');
        Route::post('/workforce-timeline', 'CallTicketController@getWorkforceTimeline')->name('calls.workforce-timeline')->middleware('cti.perm:reports.view');
        Route::get('/workforce-timeline', 'CallTicketController@getWorkforceTimeline')->middleware('cti.perm:reports.view');
    });

    // 3. Giám sát trực tiếp & Wallboard thời gian thực (Live Monitoring Server-side Metadata)
    Route::group(['prefix' => 'monitoring', 'middleware' => 'cti.perm:monitoring.view'], function () {
        Route::post('/live-wallboard', 'CallTicketController@getLiveWallboardMetadata')->name('monitoring.live-wallboard');
        Route::post('/update-alert-ranges', 'CallTicketController@updateAlertRanges')->name('monitoring.update-alert-ranges');
    });

    // 4. Quản lý Vai trò CTI & Phân quyền RBAC Độc lập
    Route::group(['prefix' => 'cti'], function () {
        Route::get('/roles', 'CallTicketController@getCtiRoles')->name('cti.get-roles')->middleware('cti.perm:tab.settings_view');
        Route::post('/roles/update-permissions', 'CallTicketController@updateCtiRolePermissions')->name('cti.update-permissions')->middleware('cti.perm:admin.manage_users');
        Route::post('/my-permissions', 'CallTicketController@getMyCtiPermissions')->name('cti.my-permissions');
        Route::post('/users/update-role', 'CallTicketController@updateUserCtiRole')->name('cti.users-update-role')->middleware('cti.perm:admin.manage_users');
    });

    // 5. Lịch sử cuộc gọi toàn diện & QA (Call History Server-side Metadata Aggregation)
    // history.view_own: chỉ cuộc gọi của máy nhánh đang gán cho chính tài khoản (controller ép lọc theo token, finding T11)
    Route::group(['prefix' => 'history', 'middleware' => 'cti.perm:history.view_all|history.view_own'], function () {
        Route::post('/call-logs-metadata', 'CallTicketController@getCallLogsMetadata')->name('history.call-logs-metadata');
    });

    // 6. Danh mục Hàng đợi & Trạng thái tham gia thực tế (Runtime Queues & Membership CTI Popup)
    Route::post('call/runtimeQueues', 'CallTicketController@getRuntimeQueues')->name('call.runtime-queues');

    // 7. Lịch sử trạng thái Agent (agent_status_logs - CTI Softphone ghi khi trạng thái thay đổi)
    Route::group(['prefix' => 'agent-status'], function () {
        Route::post('/log', 'CallTicketController@logAgentStatus')->name('agent-status.log');
        Route::post('/session-check', 'CallTicketController@checkSoftphoneSession')->name('agent-status.session-check');
        Route::post('/other-notes', 'CallTicketController@getAgentOtherNotes')->name('agent-status.other-notes');
        Route::post('/queue-pause', 'CallTicketController@queuePauseAgent')->name('agent-status.queue-pause');
        Route::post('/reasons', 'CallTicketController@getAuxReasons')->name('agent-status.reasons');
        Route::post('/reasons/labels', 'CallTicketController@saveAuxReasonLabels')->name('agent-status.reasons-labels')->middleware('cti.perm:tab.settings');
        // Báo cáo #4: Trạng thái & thời gian làm việc của Agent (drill-down Agent -> Phiên -> Khoảng trạng thái)
        Route::post('/report-summary', 'CallTicketController@getAgentStatusReportSummary')->name('agent-status.report-summary')->middleware('cti.perm:reports.view');
        Route::post('/report-days', 'CallTicketController@getAgentStatusReportDays')->name('agent-status.report-days')->middleware('cti.perm:reports.view');
        Route::post('/report-sessions', 'CallTicketController@getAgentStatusReportSessions')->name('agent-status.report-sessions')->middleware('cti.perm:reports.view');
        Route::post('/report-intervals', 'CallTicketController@getAgentStatusReportIntervals')->name('agent-status.report-intervals')->middleware('cti.perm:reports.view');
    });

    // 8. Báo cáo cuộc gọi #1, #2, #3, #5, #6 (cdr + queue_log, gộp theo linkedid)
    Route::group(['prefix' => 'call-report', 'middleware' => 'cti.perm:reports.view'], function () {
        Route::post('/overview', 'CallReportController@overview')->name('call-report.overview');
        Route::post('/calls', 'CallReportController@calls')->name('call-report.calls');
        Route::post('/call-detail', 'CallReportController@callDetail')->name('call-report.call-detail');
        Route::post('/agents', 'CallReportController@agents')->name('call-report.agents');
        Route::post('/agent-daily', 'CallReportController@agentDaily')->name('call-report.agent-daily');
        Route::post('/queues', 'CallReportController@queues')->name('call-report.queues');
        Route::post('/queue-slots', 'CallReportController@queueSlots')->name('call-report.queue-slots');
        Route::post('/callbacks', 'CallReportController@callbacks')->name('call-report.callbacks');
    });

    // 9. Ca trực của tenant (báo cáo #5 chia khung giờ theo ca; quản trị tại tab Máy nhánh & Phân quyền > Ca trực)
    Route::group(['prefix' => 'report-shifts'], function () {
        Route::post('/list', 'ReportShiftController@list')->name('report-shifts.list')->middleware('cti.perm:reports.view|tab.settings_view');
        Route::post('/save', 'ReportShiftController@save')->name('report-shifts.save')->middleware('cti.perm:tab.settings');
    });

});
