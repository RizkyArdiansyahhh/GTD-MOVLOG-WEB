<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Requests\Api\RegisterDeviceRequest;
use App\Models\UserDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceApiController extends ApiController
{
    /**
     * POST /api/v1/devices
     * Upsert device by push_id (reassigning user_id if another user logs in on the same device).
     */
    public function store(RegisterDeviceRequest $request): JsonResponse
    {
        $device = UserDevice::upsertForUser(
            userId: (string) $request->user()->id,
            platform: (string) $request->validated('platform'),
            pushId: (string) $request->validated('push_id'),
            pushIdType: (string) $request->validated('push_id_type', 'fcm_token'),
            deviceName: $request->validated('device_name'),
        );

        return $this->success([
            'device_id'    => (string) $device->id,
            'platform'     => (string) $device->platform,
            'push_id_type' => (string) $device->push_id_type,
            'is_active'    => (bool) $device->is_active,
        ], 'Device registered.');
    }

    /**
     * DELETE /api/v1/devices
     * Revoke device push_id owned by the authenticated user.
     */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'push_id' => ['required', 'string', 'max:512'],
        ]);

        $revoked = UserDevice::where('push_id', (string) $validated['push_id'])
            ->where('user_id', (string) $request->user()->id)
            ->update(['is_active' => false]);

        return $this->success([
            'revoked' => $revoked > 0,
        ], 'Device revoked.');
    }
}
