<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class CheckMinAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $appVersion = $request->header('X-App-Version');
        $minVersion = (string) config('app.min_mobile_version', '1.0.0');
        $enforce = (bool) config('app.min_mobile_version_enforce', false);

        if ($appVersion !== null && $appVersion !== '') {
            Log::info('mobile_app_version', [
                'app_version' => $appVersion,
                'path'        => $request->path(),
            ]);
        }

        if ($enforce && ($appVersion === null || trim($appVersion) === '' || version_compare(trim($appVersion), $minVersion, '<'))) {
            return response()->json([
                'success'     => false,
                'error_code'  => 'APP_UPDATE_REQUIRED',
                'message'     => 'Versi aplikasi sudah usang. Silakan perbarui aplikasi.',
                'min_version' => $minVersion,
            ], 426);
        }

        return $next($request);
    }
}
