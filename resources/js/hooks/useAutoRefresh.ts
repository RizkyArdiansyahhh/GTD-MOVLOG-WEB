import { useEffect } from 'react';
import { usePoll } from '@inertiajs/react';
import type { ReloadOptions } from '@inertiajs/core';

export interface UseAutoRefreshOptions {
    /** Props to reload via Inertia partial reload (e.g. ['session'] or ['shipments']) */
    only: string[];
    /** Interval in milliseconds. Defaults to 20,000ms (20 seconds). */
    intervalMs?: number;
    /** Whether auto-refresh is active. Can be disabled when modals are open or sessions are complete. */
    enabled?: boolean;
    /** Callback triggered upon successful reload. */
    onSuccess?: () => void;
    /** Callback triggered upon reload error. */
    onError?: (error: any) => void;
}

/**
 * useAutoRefresh
 *
 * Lightweight, safe polling hook for Inertia.js pages.
 * - Powered by Inertia's native `usePoll` with mode: 'rest' to strictly prevent request stacking.
 * - Automatic background pause (keepAlive: false) when the browser tab is hidden/minimized.
 * - Preserves scroll position and existing form/component state across partial reloads.
 * - Pauses cleanly when disabled (e.g. when editing in modals or when session is delivered).
 * - Automatically tears down timers when the component unmounts.
 */
export function useAutoRefresh({
    only,
    intervalMs = 20000,
    enabled = true,
    onSuccess,
    onError,
}: UseAutoRefreshOptions): void {
    const requestOptions: ReloadOptions = {
        only,
        onSuccess: () => onSuccess?.(),
        onError: (err: any) => onError?.(err),
    };

    const { start, stop } = usePoll(intervalMs, requestOptions, {
        autoStart: enabled,
        keepAlive: false, // Pauses when tab is hidden
        mode: 'rest', // Waits for response before scheduling next poll (no stacking)
    });

    useEffect(() => {
        if (enabled) {
            start?.();
        } else {
            stop?.();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [enabled]);
}
