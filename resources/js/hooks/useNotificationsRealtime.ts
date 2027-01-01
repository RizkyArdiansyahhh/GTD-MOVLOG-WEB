import { useEffect, useRef } from 'react';
import axios from 'axios';
import type { ConnectionStatus } from 'laravel-echo';
import type { CustomerNotificationItem } from '@/types';
import { acquirePrivateChannel, releasePrivateChannel } from '@/lib/echo';

export interface NotificationCreatedEvent {
    notification: Omit<CustomerNotificationItem, 'created_at' | 'created_at_human'> & {
        created_at: string | null;
        created_at_human: string | null;
    };
    unread_count: number;
}

export interface NotificationsReadEvent {
    all: boolean;
    ids: string[];
    read_at: string;
    unread_count: number;
}

export interface NotificationsResyncPayload {
    notifications: CustomerNotificationItem[];
    unread_count: number;
}

export interface UseNotificationsRealtimeOptions {
    userId?: string | number | null;
    enabled?: boolean;
    endpointBase?: string;
    onCreated: (event: NotificationCreatedEvent) => void;
    onRead: (event: NotificationsReadEvent) => void;
    onResync?: (payload: NotificationsResyncPayload) => void;
}

const RESYNC_TIMEOUT_MS = 5000;

/**
 * Combines a manual AbortController with a timeout AbortSignal.
 * Uses native AbortSignal.any / AbortSignal.timeout when available, and falls
 * back to a bridged AbortController + setTimeout for older browser engines.
 */
function createResyncAbortSignal(
    controller: AbortController,
    timeoutMs: number
): { signal: AbortSignal; cleanup: () => void } {
    const hasAbortSignalAny =
        typeof AbortSignal !== 'undefined' && typeof AbortSignal.any === 'function';
    const hasAbortSignalTimeout =
        typeof AbortSignal !== 'undefined' && typeof AbortSignal.timeout === 'function';

    if (hasAbortSignalAny && hasAbortSignalTimeout) {
        return {
            signal: AbortSignal.any([controller.signal, AbortSignal.timeout(timeoutMs)]),
            cleanup: () => {},
        };
    }

    const compositeController = new AbortController();
    const forwardAbort = (reason?: unknown) => {
        if (!compositeController.signal.aborted) {
            compositeController.abort(reason);
        }
    };

    if (controller.signal.aborted) {
        forwardAbort(controller.signal.reason);
        return { signal: compositeController.signal, cleanup: () => {} };
    }

    const onManualAbort = () => forwardAbort(controller.signal.reason);
    controller.signal.addEventListener('abort', onManualAbort, { once: true });

    let timer: ReturnType<typeof setTimeout> | null = null;
    let timeoutSignal: AbortSignal | null = null;
    const onTimeoutAbort = () => forwardAbort(timeoutSignal?.reason);

    if (hasAbortSignalTimeout) {
        timeoutSignal = AbortSignal.timeout(timeoutMs);
        timeoutSignal.addEventListener('abort', onTimeoutAbort, { once: true });
    } else {
        timer = setTimeout(() => {
            let reason: unknown;
            try {
                reason = new DOMException('Resync request timed out', 'TimeoutError');
            } catch {
                reason = new Error('Resync request timed out');
            }
            forwardAbort(reason);
        }, timeoutMs);
    }

    return {
        signal: compositeController.signal,
        cleanup: () => {
            if (timer !== null) {
                clearTimeout(timer);
            }
            controller.signal.removeEventListener('abort', onManualAbort);
            if (timeoutSignal !== null) {
                timeoutSignal.removeEventListener('abort', onTimeoutAbort);
            }
        },
    };
}

export function useNotificationsRealtime({
    userId,
    enabled = true,
    endpointBase = '/notifications',
    onCreated,
    onRead,
    onResync,
}: UseNotificationsRealtimeOptions): void {
    const onCreatedRef = useRef(onCreated);
    const onReadRef = useRef(onRead);
    const onResyncRef = useRef(onResync);

    useEffect(() => {
        onCreatedRef.current = onCreated;
        onReadRef.current = onRead;
        onResyncRef.current = onResync;
    }, [onCreated, onRead, onResync]);

    useEffect(() => {
        if (!enabled || userId === null || userId === undefined || String(userId).trim() === '') {
            return;
        }

        const channelName = `users.${String(userId)}`;
        const subscription = acquirePrivateChannel(channelName);
        if (!subscription) {
            return;
        }

        const { echo, channel } = subscription;
        let isActive = true;
        let resyncController: AbortController | null = null;
        let hasConnectedOnce = echo.connectionStatus() === 'connected';
        let needsResync = echo.connectionStatus() === 'failed';

        const handleCreated = (event: NotificationCreatedEvent) => {
            if (!isActive || !event?.notification?.id) {
                return;
            }
            onCreatedRef.current(event);
        };

        const handleRead = (event: NotificationsReadEvent) => {
            if (!isActive || typeof event?.unread_count !== 'number') {
                return;
            }
            onReadRef.current(event);
        };

        const resyncNotifications = async () => {
            if (!isActive || !onResyncRef.current) {
                return;
            }

            resyncController?.abort();
            const controller = new AbortController();
            resyncController = controller;
            const { signal, cleanup } = createResyncAbortSignal(controller, RESYNC_TIMEOUT_MS);

            try {
                const response = await axios.get<{
                    success: boolean;
                    unread_count: number;
                    notifications: CustomerNotificationItem[];
                }>(endpointBase, {
                    signal,
                    timeout: RESYNC_TIMEOUT_MS,
                });

                if (isActive && response.data?.success) {
                    onResyncRef.current?.({
                        notifications: response.data.notifications ?? [],
                        unread_count:
                            typeof response.data.unread_count === 'number'
                                ? response.data.unread_count
                                : 0,
                    });
                }
            } catch (error) {
                if (axios.isCancel(error)) {
                    return;
                }
                console.warn('[GTD Realtime] Failed to resync notifications after reconnect:', error);
            } finally {
                cleanup();
                if (resyncController === controller) {
                    resyncController = null;
                }
            }
        };

        let unsubscribeConnection: (() => void) | null = null;

        try {
            channel.listen('.notification.created', handleCreated);
            channel.listen('.notifications.read', handleRead);

            unsubscribeConnection = echo.connector.onConnectionChange((status: ConnectionStatus) => {
                if (!isActive) {
                    return;
                }

                if (status === 'failed') {
                    needsResync = true;
                    return;
                }

                if (status === 'disconnected' || status === 'reconnecting') {
                    if (hasConnectedOnce) {
                        needsResync = true;
                    }
                    return;
                }

                if (status === 'connected') {
                    hasConnectedOnce = true;
                    if (needsResync) {
                        needsResync = false;
                        void resyncNotifications();
                    }
                }
            });
        } catch (error) {
            console.warn('[GTD Realtime] Failed to subscribe to user notifications:', error);
        }

        return () => {
            isActive = false;
            resyncController?.abort();
            resyncController = null;

            try {
                unsubscribeConnection?.();
                channel.stopListening('.notification.created', handleCreated);
                channel.stopListening('.notifications.read', handleRead);
            } catch (error) {
                console.warn('[GTD Realtime] Failed to clean up notification listeners:', error);
            }

            releasePrivateChannel(channelName);
        };
    }, [userId, enabled, endpointBase]);
}
