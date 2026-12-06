<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Barge;
use App\Models\Berth;
use App\Models\Driver;
use App\Models\StorageLocation;
use App\Models\Truck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MasterDataApiController extends ApiController
{
    /**
     * GET /api/v1/master/barges
     */
    public function barges(Request $request): JsonResponse
    {
        $query = Barge::query()->where('status', 'active');
        if ($search = $request->input('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        $barges = $query->orderBy('name')->get(['id', 'name', 'capacity_ton', 'call_sign']);

        return $this->success(
            $barges,
            'Master data tongkang berhasil dimuat.'
        );
    }

    /**
     * GET /api/v1/master/berths
     */
    public function berths(Request $request): JsonResponse
    {
        $query = Berth::query()->where('status', 'active');
        if ($search = $request->input('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        $berths = $query->orderBy('name')->get(['id', 'name', 'port_name']);

        return $this->success(
            $berths,
            'Master data dermaga berhasil dimuat.'
        );
    }

    /**
     * GET /api/v1/master/storage-locations
     */
    public function storageLocations(Request $request): JsonResponse
    {
        $query = StorageLocation::query()->where('status', 'active');
        if ($search = $request->input('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        $storages = $query->orderBy('name')->get(['id', 'name', 'area_code']);

        return $this->success(
            $storages,
            'Master data lokasi storage berhasil dimuat.'
        );
    }

    /**
     * GET /api/v1/master/trucks
     */
    public function trucks(Request $request): JsonResponse
    {
        $query = Truck::query()->where('status', 'active');
        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('license_plate', 'like', "%{$search}%")
                  ->orWhere('vendor_name', 'like', "%{$search}%");
            });
        }

        $trucks = $query->orderBy('license_plate')->get(['id', 'license_plate', 'brand_model', 'vendor_name', 'capacity_ton']);

        return $this->success(
            $trucks,
            'Master data armada truk berhasil dimuat.'
        );
    }

    /**
     * GET /api/v1/master/drivers
     */
    public function drivers(Request $request): JsonResponse
    {
        $query = Driver::query()->where('status', 'active');
        if ($search = $request->input('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        $drivers = $query->orderBy('name')->get(['id', 'name', 'phone', 'license_number']);

        return $this->success(
            $drivers,
            'Master data supir berhasil dimuat.'
        );
    }
}
