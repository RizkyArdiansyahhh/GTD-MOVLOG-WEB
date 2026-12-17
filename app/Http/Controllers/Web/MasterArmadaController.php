<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Barge;
use App\Models\Truck;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MasterArmadaController extends Controller
{
    /**
     * GET /master-armada
     * Render Master Armada management page (Tongkang & Truk).
     */
    public function index(): Response
    {
        $barges = Barge::query()
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 WHEN status = 'maintenance' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get(['id', 'name', 'call_sign', 'capacity_ton', 'status', 'created_at', 'updated_at']);

        $trucks = Truck::query()
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 WHEN status = 'maintenance' THEN 1 ELSE 2 END")
            ->orderBy('license_plate')
            ->get(['id', 'license_plate', 'brand_model', 'vendor_name', 'capacity_ton', 'status', 'created_at', 'updated_at']);

        return Inertia::render('MasterArmada/Index', [
            'barges' => $barges,
            'trucks' => $trucks,
        ]);
    }

    /**
     * POST /master-armada/barges
     */
    public function storeBarge(Request $request): RedirectResponse
    {
        $request->merge([
            'name'      => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'call_sign' => is_string($request->input('call_sign')) ? trim($request->input('call_sign')) : $request->input('call_sign'),
        ]);

        $validated = $request->validate([
            'name'         => ['required', 'string', 'max:255', Rule::unique('barges', 'name')],
            'call_sign'    => ['nullable', 'string', 'max:100'],
            'capacity_ton' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'status'       => ['nullable', Rule::in(['active', 'maintenance', 'inactive'])],
        ], [
            'name.required' => 'Nama tongkang wajib diisi.',
            'name.unique'   => 'Nama tongkang sudah terdaftar.',
            'capacity_ton.numeric' => 'Kapasitas harus berupa angka.',
            'capacity_ton.min'     => 'Kapasitas tidak boleh negatif.',
        ]);

        Barge::create([
            'name'         => $validated['name'],
            'call_sign'    => !empty($validated['call_sign']) ? $validated['call_sign'] : null,
            'capacity_ton' => $validated['capacity_ton'] ?? 0,
            'status'       => $validated['status'] ?? 'active',
        ]);

        return redirect()->route('master-armada.index')
            ->with('success', 'Master tongkang berhasil ditambahkan.');
    }

    /**
     * PUT /master-armada/barges/{barge}
     */
    public function updateBarge(Request $request, Barge $barge): RedirectResponse
    {
        $request->merge([
            'name'      => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'call_sign' => is_string($request->input('call_sign')) ? trim($request->input('call_sign')) : $request->input('call_sign'),
        ]);

        $validated = $request->validate([
            'name'         => ['required', 'string', 'max:255', Rule::unique('barges', 'name')->ignore($barge->id)],
            'call_sign'    => ['nullable', 'string', 'max:100'],
            'capacity_ton' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'status'       => ['required', Rule::in(['active', 'maintenance', 'inactive'])],
        ], [
            'name.required' => 'Nama tongkang wajib diisi.',
            'name.unique'   => 'Nama tongkang sudah terdaftar.',
            'capacity_ton.numeric' => 'Kapasitas harus berupa angka.',
            'capacity_ton.min'     => 'Kapasitas tidak boleh negatif.',
        ]);

        $barge->update([
            'name'         => $validated['name'],
            'call_sign'    => !empty($validated['call_sign']) ? $validated['call_sign'] : null,
            'capacity_ton' => $validated['capacity_ton'] ?? 0,
            'status'       => $validated['status'],
        ]);

        return redirect()->route('master-armada.index')
            ->with('success', 'Master tongkang berhasil diperbarui.');
    }

    /**
     * PATCH /master-armada/barges/{barge}/status
     */
    public function toggleBargeStatus(Barge $barge): RedirectResponse
    {
        $nextStatus = $barge->status === 'active' ? 'inactive' : 'active';
        $barge->update(['status' => $nextStatus]);

        return redirect()->route('master-armada.index')
            ->with('success', $nextStatus === 'active' ? 'Tongkang diaktifkan kembali.' : 'Tongkang dinonaktifkan.');
    }

    /**
     * POST /master-armada/trucks
     */
    public function storeTruck(Request $request): RedirectResponse
    {
        $request->merge([
            'license_plate' => is_string($request->input('license_plate'))
                ? strtoupper(trim($request->input('license_plate')))
                : $request->input('license_plate'),
            'brand_model' => is_string($request->input('brand_model')) ? trim($request->input('brand_model')) : $request->input('brand_model'),
            'vendor_name' => is_string($request->input('vendor_name')) ? trim($request->input('vendor_name')) : $request->input('vendor_name'),
        ]);

        $validated = $request->validate([
            'license_plate' => ['required', 'string', 'max:50', Rule::unique('trucks', 'license_plate')],
            'brand_model'   => ['nullable', 'string', 'max:150'],
            'vendor_name'   => ['nullable', 'string', 'max:150'],
            'capacity_ton'  => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'status'        => ['nullable', Rule::in(['active', 'maintenance', 'inactive'])],
        ], [
            'license_plate.required' => 'Plat nomor truk wajib diisi.',
            'license_plate.unique'   => 'Plat nomor truk sudah terdaftar.',
            'capacity_ton.numeric'   => 'Kapasitas harus berupa angka.',
            'capacity_ton.min'       => 'Kapasitas tidak boleh negatif.',
        ]);

        Truck::create([
            'license_plate' => $validated['license_plate'],
            'brand_model'   => !empty($validated['brand_model']) ? $validated['brand_model'] : null,
            'vendor_name'   => !empty($validated['vendor_name']) ? $validated['vendor_name'] : null,
            'capacity_ton'  => $validated['capacity_ton'] ?? null,
            'status'        => $validated['status'] ?? 'active',
        ]);

        return redirect()->route('master-armada.index')
            ->with('success', 'Master truk berhasil ditambahkan.');
    }

    /**
     * PUT /master-armada/trucks/{truck}
     */
    public function updateTruck(Request $request, Truck $truck): RedirectResponse
    {
        $request->merge([
            'license_plate' => is_string($request->input('license_plate'))
                ? strtoupper(trim($request->input('license_plate')))
                : $request->input('license_plate'),
            'brand_model' => is_string($request->input('brand_model')) ? trim($request->input('brand_model')) : $request->input('brand_model'),
            'vendor_name' => is_string($request->input('vendor_name')) ? trim($request->input('vendor_name')) : $request->input('vendor_name'),
        ]);

        $validated = $request->validate([
            'license_plate' => ['required', 'string', 'max:50', Rule::unique('trucks', 'license_plate')->ignore($truck->id)],
            'brand_model'   => ['nullable', 'string', 'max:150'],
            'vendor_name'   => ['nullable', 'string', 'max:150'],
            'capacity_ton'  => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'status'        => ['required', Rule::in(['active', 'maintenance', 'inactive'])],
        ], [
            'license_plate.required' => 'Plat nomor truk wajib diisi.',
            'license_plate.unique'   => 'Plat nomor truk sudah terdaftar.',
            'capacity_ton.numeric'   => 'Kapasitas harus berupa angka.',
            'capacity_ton.min'       => 'Kapasitas tidak boleh negatif.',
        ]);

        $truck->update([
            'license_plate' => $validated['license_plate'],
            'brand_model'   => !empty($validated['brand_model']) ? $validated['brand_model'] : null,
            'vendor_name'   => !empty($validated['vendor_name']) ? $validated['vendor_name'] : null,
            'capacity_ton'  => $validated['capacity_ton'] ?? null,
            'status'        => $validated['status'],
        ]);

        return redirect()->route('master-armada.index')
            ->with('success', 'Master truk berhasil diperbarui.');
    }

    /**
     * PATCH /master-armada/trucks/{truck}/status
     */
    public function toggleTruckStatus(Truck $truck): RedirectResponse
    {
        $nextStatus = $truck->status === 'active' ? 'inactive' : 'active';
        $truck->update(['status' => $nextStatus]);

        return redirect()->route('master-armada.index')
            ->with('success', $nextStatus === 'active' ? 'Truk diaktifkan kembali.' : 'Truk dinonaktifkan.');
    }
}
