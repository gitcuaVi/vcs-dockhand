<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Mibe\MictiClient;
use App\Services\PbxAdmin\TenantConnectorPolicy;
use App\Services\RecordingLinkSecret;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(MictiClient::class, static fn (): MictiClient => MictiClient::fromConfig());
    }

    public function boot(): void
    {
        $this->warnIfRecordingLinkSecretMissing();
        $this->warnIfTenantConnectorsMalformed();
    }

    /** CTI_TENANT_CONNECTORS sai cú pháp thì ghi log ngay lúc khởi động (mục sai bị bỏ qua, tenant đó chỉ có connector đang dùng) */
    private function warnIfTenantConnectorsMalformed(): void
    {
        if ($this->app->runningUnitTests()) {
            return;
        }
        foreach (TenantConnectorPolicy::configurationErrors() as $entry) {
            Log::error("[TenantConnectorPolicy] CTI_TENANT_CONNECTORS sai cú pháp ở mục '{$entry}' (đúng: <mã tenant>=<connector>[|<connector>]), mục này bị bỏ qua");
        }
    }

    /** Thiếu khoá link ghi âm thì ghi nhận ngay lúc khởi động (docker logs), không đợi tới cuộc gọi đầu tiên */
    private function warnIfRecordingLinkSecretMissing(): void
    {
        if ($this->app->runningUnitTests() || RecordingLinkSecret::isConfigured()) {
            return;
        }
        Log::error(RecordingLinkSecret::isRequired()
            ? '[RecordingLinkSecret] CHƯA ĐẶT RECORDING_LINK_SECRET (tối thiểu '.RecordingLinkSecret::MIN_LENGTH.' ký tự): chuyển đổi, nghe lại và tải ghi âm sẽ báo lỗi'
            : '[RecordingLinkSecret] RECORDING_LINK_SECRET chưa đặt, đang dùng APP_KEY (RECORDING_LINK_SECRET_REQUIRED=false)');
    }
}
