import axios from 'axios';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

declare global {
    interface Window {
        Pusher?: typeof Pusher;
    }
}

let echoInstance: Echo<'reverb'> | null = null;
const channelRefCounts = new Map<string, number>();
const pendingLeaveTimers = new Map<string, ReturnType<typeof setTimeout>>();

const DEFERRED_LEAVE_MS = 250;

function resolvePort(
    rawPort: string | undefined,
    forceTLS: boolean,
    usePageOrigin: boolean
): number {
    const parsed = rawPort ? Number(rawPort) : Number.NaN;
    if (Number.isFinite(parsed) && parsed > 0) {
        return parsed;
    }

    if (usePageOrigin && typeof window !== 'undefined' && window.location.port) {
        const locationPort = Number(window.location.port);
        if (Number.isFinite(locationPort) && locationPort > 0) {
            return locationPort;
        }
    }

    return forceTLS ? 443 : 80;
}

/**
 * Returns a lazy singleton Laravel Echo client configured for Laravel Reverb.
 * Returns `null` when running outside a browser or when `VITE_REVERB_APP_KEY`
 * is not configured so callers degrade gracefully without breaking the UI.
 */
export function getEcho(): Echo<'reverb'> | null {
    if (typeof window === 'undefined') {
        return null;
    }

    if (echoInstance) {
        return echoInstance;
    }

    const key = (import.meta.env.VITE_REVERB_APP_KEY as string | undefined)?.trim();
    if (!key) {
        return null;
    }

    const envHost = (import.meta.env.VITE_REVERB_HOST as string | undefined)?.trim();
    const envPort = (import.meta.env.VITE_REVERB_PORT as string | undefined)?.trim();
    const envScheme = (import.meta.env.VITE_REVERB_SCHEME as string | undefined)
        ?.trim()
        .toLowerCase();

    const pageScheme = window.location.protocol === 'https:' ? 'https' : 'http';
    const usePageOrigin = !envHost;
    const scheme = usePageOrigin
        ? pageScheme
        : envScheme === 'https' || envScheme === 'http'
          ? envScheme
          : pageScheme;
    const forceTLS = scheme === 'https';
    const wsHost = envHost || window.location.hostname;
    const port = resolvePort(envPort, forceTLS, usePageOrigin);

    try {
        window.Pusher = Pusher;

        echoInstance = new Echo<'reverb'>({
            broadcaster: 'reverb',
            key,
            wsHost,
            wsPort: port,
            wssPort: port,
            forceTLS,
            enabledTransports: ['ws', 'wss'],
            withoutInterceptors: true,
            channelAuthorization: {
                customHandler: ({ socketId, channelName }, callback) => {
                    axios
                        .post('/broadcasting/auth', {
                            socket_id: socketId,
                            channel_name: channelName,
                        })
                        .then((response) => {
                            callback(null, response.data);
                        })
                        .catch((error: unknown) => {
                            callback(
                                error instanceof Error
                                    ? error
                                    : new Error('Broadcast channel authorization failed'),
                                null
                            );
                        });
                },
            },
        });

        return echoInstance;
    } catch (error) {
        console.warn('[GTD Realtime] Failed to initialize Echo client:', error);
        echoInstance = null;
        return null;
    }
}

/**
 * Acquires a reference-counted subscription handle to a private channel.
 * Cancels any pending deferred leave so Inertia page transitions reuse the
 * open WebSocket and existing private channel subscription seamlessly.
 */
export function acquirePrivateChannel(channelName: string) {
    const echo = getEcho();
    if (!echo) {
        return null;
    }

    const pendingTimer = pendingLeaveTimers.get(channelName);
    if (pendingTimer !== undefined) {
        clearTimeout(pendingTimer);
        pendingLeaveTimers.delete(channelName);
    }

    try {
        const channel = echo.private(channelName);
        const nextCount = (channelRefCounts.get(channelName) ?? 0) + 1;
        channelRefCounts.set(channelName, nextCount);

        return {
            echo,
            channel,
        };
    } catch (error) {
        console.warn('[GTD Realtime] Failed to subscribe to private channel:', channelName, error);
        return null;
    }
}

/**
 * Releases a previously acquired private channel reference.
 * When the last subscriber unmounts, leaves the channel after a short grace
 * window so immediate Inertia remounts do not churn channel auth.
 */
export function releasePrivateChannel(channelName: string): void {
    const currentCount = channelRefCounts.get(channelName) ?? 0;
    const nextCount = Math.max(0, currentCount - 1);

    if (nextCount > 0) {
        channelRefCounts.set(channelName, nextCount);
        return;
    }

    channelRefCounts.delete(channelName);

    const existingTimer = pendingLeaveTimers.get(channelName);
    if (existingTimer !== undefined) {
        clearTimeout(existingTimer);
    }

    const timer = setTimeout(() => {
        pendingLeaveTimers.delete(channelName);
        if ((channelRefCounts.get(channelName) ?? 0) === 0 && echoInstance) {
            try {
                echoInstance.leave(channelName);
            } catch (error) {
                console.warn('[GTD Realtime] Failed to leave channel:', channelName, error);
            }
        }
    }, DEFERRED_LEAVE_MS);

    pendingLeaveTimers.set(channelName, timer);
}

/**
 * Immediately leaves all channels, disconnects the Reverb WebSocket, and resets
 * the singleton. Call on explicit user sign-out.
 */
export function disconnectEcho(): void {
    pendingLeaveTimers.forEach((timer) => clearTimeout(timer));
    pendingLeaveTimers.clear();
    channelRefCounts.clear();

    if (!echoInstance) {
        return;
    }

    const instance = echoInstance;
    echoInstance = null;

    try {
        instance.leaveAllChannels();
        instance.disconnect();
    } catch (error) {
        console.warn('[GTD Realtime] Failed to disconnect Echo cleanly:', error);
    }
}
