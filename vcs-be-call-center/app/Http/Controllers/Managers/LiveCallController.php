<?php

namespace App\Http\Controllers\Managers;

use App\Http\Controllers\Controller;
use App\Services\LiveCallResolver;
use Illuminate\Http\Request;

/**
 * Tra mã cuộc gọi thật của cuộc gọi đang diễn ra (cuộc gọi ra từ Softphone WebRTC chỉ có mã tạm out-...)
 * Endpoint: POST /api/v1/calls/resolve-live-call
 */
class LiveCallController extends Controller
{
    const HTTP_STATUS_BY_RESULT = [
        LiveCallResolver::STATUS_RESOLVED => 200,
        LiveCallResolver::STATUS_NOT_FOUND => 404,
        LiveCallResolver::STATUS_AMBIGUOUS => 409,
        LiveCallResolver::STATUS_AMI_ERROR => 502,
    ];

    public function resolve(Request $request)
    {
        $extension = trim((string) $request->input('extension', ''));
        $phone = trim((string) $request->input('phone', ''));

        if (! preg_match('/^[0-9]{1,10}$/', $extension) || ! preg_match('/^\+?[0-9]{9,20}$/', $phone)) {
            return response()->json([
                'code' => 400,
                'message' => 'Thiếu hoặc sai định dạng máy nhánh (extension) / số khách hàng (phone)',
                'data' => null,
            ], 400);
        }

        $result = LiveCallResolver::resolve($extension, $phone, $request->input('connector_server'));
        $httpStatus = self::HTTP_STATUS_BY_RESULT[$result['status']];

        if ($httpStatus !== 200) {
            \Log::warning("[LiveCallController@resolve] ext={$extension} phone=".\App\Services\PhoneMask::mask($phone)." status={$result['status']}: ".\App\Services\PhoneMask::scrub((string) $result['message']));
        }

        return response()->json([
            'code' => $httpStatus,
            'message' => $result['message'],
            'data' => $httpStatus === 200 ? [
                'call_uniqueid' => $result['linkedid'],
                'channel_uniqueid' => $result['uniqueid'],
                'channel' => $result['channel'],
            ] : null,
        ], $httpStatus);
    }
}
