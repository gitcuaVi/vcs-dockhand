<?php

declare(strict_types=1);

namespace App\Services\MitekNative;

use App\Services\Mibe\MictiClient;
use App\Services\PhoneMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Blacklist, viết lại từ mibe v1.0.4 (CallController@getBlacklist / addBlacklist / removeBlacklist).
 * Thêm / xóa gọi webhook micti (`database put/del blacklist` qua AMI) để tổng đài chặn thật,
 * chỉ ghi DB khi micti trả code 200, giống bản gốc.
 */
final class BlacklistService
{
    private const CALLTYPE = 'in';

    private const MICTI_TIMEOUT_SECONDS = 30;

    private const REASON_MAX_LENGTH = 255;

    /**
     * @return array<string, mixed>
     */
    public function list(int $tenantId): array
    {
        $group = $this->group($tenantId);
        if (is_array($group)) {
            return $group;
        }

        $data = DB::table('customer_blacklist')->select('phone', 'reason', 'created_at')->where('groupId', $group->id)->get();

        return ['code' => 200, 'data' => $data];
    }

    /**
     * @return array<string, mixed>
     */
    public function add(int $tenantId, string $rawPhone, string $rawReason): array
    {
        $checked = $this->validate($tenantId, $rawPhone);
        if (isset($checked['code'])) {
            return $checked;
        }
        [$group, $phone] = $checked;
        $reason = $this->cleanReason($rawReason);
        if ($reason === '') {
            return ['code' => 406, 'message' => 'reason not null'];
        }
        if ($this->find($group->id, $phone) !== null) {
            return ['code' => 406, 'message' => 'phone was existed'];
        }
        if (! $this->callMicti('addBlacklist', [['reason' => $reason, 'caller' => $phone]])) {
            return ['code' => 406, 'message' => 'add blacklist failed'];
        }

        try {
            DB::table('customer_blacklist')->insert([
                'phone' => $phone, 'did' => null, 'groupId' => $group->id, 'calltype' => self::CALLTYPE,
                'created_at' => now()->format('Y-m-d H:i:s'), 'reason' => $reason, 'voice_server' => null, 'created_by' => null,
            ]);
        } catch (Throwable $e) {
            Log::error('[Blacklist] Ghi customer_blacklist lỗi: '.PhoneMask::scrub($e->getMessage()));

            return ['code' => 400, 'message' => 'add blacklist failed'];
        }

        return ['code' => 200, 'message' => 'add blacklist success'];
    }

    /**
     * @return array<string, mixed>
     */
    public function remove(int $tenantId, string $rawPhone, string $rawReason): array
    {
        $checked = $this->validate($tenantId, $rawPhone);
        if (isset($checked['code'])) {
            return $checked;
        }
        [$group, $phone] = $checked;
        if (trim($rawReason) === '') {
            return ['code' => 406, 'message' => 'reason not null'];
        }
        $row = $this->find($group->id, $phone);
        if ($row === null) {
            return ['code' => 406, 'message' => 'phone not existed'];
        }
        if (! $this->callMicti('removeBlacklist', [['caller' => $phone]])) {
            return ['code' => 406, 'message' => 'remove blacklist failed'];
        }
        DB::table('customer_blacklist')->where('id', $row->id)->where('groupId', $group->id)->delete();

        return ['code' => 200, 'message' => 'remove blacklist success'];
    }

    /**
     * Chuẩn hóa số giống \Helper::detectPhoneNumber của mibe.
     */
    public static function normalizePhone(string $mobile): string
    {
        $mobile = (string) preg_replace('/[^0-9]/', '', $mobile);
        if ($mobile === '') {
            return '';
        }
        if (str_starts_with($mobile, '1900') || str_starts_with($mobile, '1800')) {
            return $mobile;
        }
        if (str_starts_with($mobile, '84')) {
            $mobile = '0'.substr($mobile, 2);
        }
        if (! str_starts_with($mobile, '0') && strlen($mobile) > 5) {
            $mobile = '0'.$mobile;
        }
        if (str_starts_with($mobile, '0084')) {
            $mobile = str_replace('0084', '0', $mobile);
        }

        return $mobile;
    }

    /**
     * @return array<string, mixed>|array{0: object, 1: string}
     */
    private function validate(int $tenantId, string $rawPhone): array
    {
        if (trim($rawPhone) === '') {
            return ['code' => 406, 'message' => 'phone not null'];
        }
        $phone = self::normalizePhone($rawPhone);
        if ($phone === '') {
            return ['code' => 406, 'message' => 'phone invalid'];
        }
        $group = $this->group($tenantId);

        return is_array($group) ? $group : [$group, $phone];
    }

    /**
     * @param  int  $tenantId  tenant trong token CTI (0 = không có token). Câu lỗi giữ như mibe vì app hiển thị theo câu này
     * @return object|array<string, mixed>
     */
    private function group(int $tenantId): object|array
    {
        $group = \App\Services\MitekNative\SharedTables::table('groups')->select('id', 'connector_server')->where('id', $tenantId)->first();
        if ($group === null) {
            return ['code' => 406, 'message' => 'api key invalid'];
        }
        if (empty($group->connector_server)) {
            return ['code' => 406, 'message' => 'empty config blacklist'];
        }

        return $group;
    }

    private function find(int $groupId, string $phone): ?object
    {
        return DB::table('customer_blacklist')->where('phone', $phone)->where('calltype', self::CALLTYPE)
            ->where('groupId', $groupId)->first();
    }

    /**
     * micti ghép lý do vào lệnh tổng đài trong dấu "...": bỏ ký tự làm hỏng lệnh.
     */
    private function cleanReason(string $reason): string
    {
        $clean = trim((string) preg_replace('/[\s"\\\\]+/u', ' ', $reason));

        return mb_substr($clean, 0, self::REASON_MAX_LENGTH);
    }

    /**
     * @param  array<int, array<string, string>>  $items
     */
    private function callMicti(string $action, array $items): bool
    {
        $url = sprintf('%s://%s:%d/%s', config('mibe.micti_scheme', 'http'), config('mibe.micti_host'), (int) config('mibe.micti_cti_port'), $action);
        try {
            $response = MictiClient::request(self::MICTI_TIMEOUT_SECONDS)->acceptJson()->post($url, ['data' => $items]);
            if ((int) ($response->json('code') ?? 0) === 200) {
                return true;
            }
            Log::warning("[Blacklist] micti {$action} trả HTTP {$response->status()}");

            return false;
        } catch (Throwable $e) {
            Log::error("[Blacklist] Không gọi được micti {$action}: ".$e->getMessage());

            return false;
        }
    }
}
