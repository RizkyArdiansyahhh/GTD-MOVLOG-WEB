import { Fragment, useCallback, useEffect, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import {
    AlertCircle,
    Bell,
    CheckCheck,
    ClipboardList,
    FileCheck,
    FileX,
    Loader2,
    MapPin,
    RefreshCw,
    Truck,
    UserCheck,
    UserMinus,
} from 'lucide-react';
import type { CustomerNotificationItem, PageProps } from '@/types';
import { cn } from '@/lib/utils';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/Components/ui/popover';
import { ScrollArea } from '@/Components/ui/scroll-area';
import { Separator } from '@/Components/ui/separator';

export interface NotificationDropdownProps {
    /** Base path for notification endpoints (`/notifications` or `/customer/notifications`). */
    endpointBase?: string;
    /** Target route for the footer monitoring action. */
    monitoringHref?: string;
    /** Label for the footer monitoring action. */
    monitoringLabel?: string;
    /** Header title text. */
    headerTitle?: string;
    /** Mark-all-as-read button label. */
    markAllLabel?: string;
    /** Empty state heading. */
    emptyTitle?: string;
    /** Empty state description. */
    emptyDescription?: string;
    /** Trigger button title / aria-label. */
    triggerLabel?: string;
    /** Optional class overrides for the bell trigger button. */
    triggerClassName?: string;
    /** Optional callback fired when popover open state changes (e.g. close sibling dropdowns). */
    onOpenChange?: (open: boolean) => void;
    /** Controlled open state if parent needs to close this popover externally. */
    open?: boolean;
}

interface NotificationCategoryVisual {
    icon: React.ElementType;
    iconClassName: string;
    boxClassName: string;
}

const CATEGORY_VISUALS: Record<string, NotificationCategoryVisual> = {
    document_submitted: {
        icon: ClipboardList,
        iconClassName: 'text-blue-600',
        boxClassName: 'bg-blue-50/70 border-blue-100/80',
    },
    document_rejected: {
        icon: FileX,
        iconClassName: 'text-red-600',
        boxClassName: 'bg-red-50/70 border-red-100/80',
    },
    document_verified: {
        icon: FileCheck,
        iconClassName: 'text-emerald-600',
        boxClassName: 'bg-emerald-50/70 border-emerald-100/80',
    },
    session_ready: {
        icon: FileCheck,
        iconClassName: 'text-emerald-600',
        boxClassName: 'bg-emerald-50/70 border-emerald-100/80',
    },
    session_created: {
        icon: FileCheck,
        iconClassName: 'text-emerald-600',
        boxClassName: 'bg-emerald-50/70 border-emerald-100/80',
    },
    stage_assigned: {
        icon: UserCheck,
        iconClassName: 'text-indigo-600',
        boxClassName: 'bg-indigo-50/70 border-indigo-100/80',
    },
    session_assigned: {
        icon: UserCheck,
        iconClassName: 'text-indigo-600',
        boxClassName: 'bg-indigo-50/70 border-indigo-100/80',
    },
    stage_completed: {
        icon: MapPin,
        iconClassName: 'text-amber-600',
        boxClassName: 'bg-amber-50/70 border-amber-100/80',
    },
    session_updated: {
        icon: MapPin,
        iconClassName: 'text-amber-600',
        boxClassName: 'bg-amber-50/70 border-amber-100/80',
    },
    session_completed: {
        icon: Truck,
        iconClassName: 'text-emerald-600',
        boxClassName: 'bg-emerald-50/70 border-emerald-100/80',
    },
    session_unassigned: {
        icon: UserMinus,
        iconClassName: 'text-rose-600',
        boxClassName: 'bg-rose-50/70 border-rose-100/80',
    },
    shipment_stage_updated: {
        icon: MapPin,
        iconClassName: 'text-amber-600',
        boxClassName: 'bg-amber-50/70 border-amber-100/80',
    },
    shipment_completed: {
        icon: Truck,
        iconClassName: 'text-blue-600',
        boxClassName: 'bg-blue-50/70 border-blue-100/80',
    },
};

const DEFAULT_CATEGORY_VISUAL: NotificationCategoryVisual = {
    icon: Bell,
    iconClassName: 'text-blue-500',
    boxClassName: 'bg-slate-50 border-slate-200/70',
};

function getCategoryVisual(type: string): NotificationCategoryVisual {
    return CATEGORY_VISUALS[type] ?? DEFAULT_CATEGORY_VISUAL;
}

export default function NotificationDropdown({
    endpointBase = '/notifications',
    monitoringHref = '/monitoring-checkpoint',
    monitoringLabel = 'View All Monitoring →',
    headerTitle = 'Notifications',
    markAllLabel = 'Mark all as read',
    emptyTitle = 'No notifications yet',
    emptyDescription = 'Document and shipment updates for your team will appear here.',
    triggerLabel = 'Notifications',
    triggerClassName,
    onOpenChange,
    open: controlledOpen,
}: NotificationDropdownProps) {
    const { auth, notifications } = usePage<PageProps>().props;
    const isAuthenticated = Boolean(auth?.user);

    const [internalOpen, setInternalOpen] = useState(false);
    const isOpen = controlledOpen !== undefined ? controlledOpen : internalOpen;

    const [unreadCount, setUnreadCount] = useState<number>(notifications?.unread_count ?? 0);
    const [notificationList, setNotificationList] = useState<CustomerNotificationItem[]>(
        notifications?.latest ?? []
    );
    const [isLoading, setIsLoading] = useState(false);
    const [fetchError, setFetchError] = useState<string | null>(null);
    const [actionError, setActionError] = useState<string | null>(null);
    const [isMarkingAll, setIsMarkingAll] = useState(false);

    const abortControllerRef = useRef<AbortController | null>(null);
    const markingIdsRef = useRef<Set<string>>(new Set());

    // Keep state synced with Inertia shared props on navigation
    useEffect(() => {
        if (notifications) {
            setUnreadCount(notifications.unread_count);
            setNotificationList(notifications.latest);
        }
    }, [notifications]);

    // Cancel any pending request on unmount
    useEffect(() => {
        return () => {
            abortControllerRef.current?.abort();
        };
    }, []);

    const setOpenState = useCallback(
        (nextOpen: boolean) => {
            if (controlledOpen === undefined) {
                setInternalOpen(nextOpen);
            }
            onOpenChange?.(nextOpen);
        },
        [controlledOpen, onOpenChange]
    );

    const fetchNotifications = useCallback(async () => {
        if (!isAuthenticated) {
            return;
        }

        abortControllerRef.current?.abort();
        const controller = new AbortController();
        abortControllerRef.current = controller;

        setIsLoading(true);
        setFetchError(null);

        try {
            const response = await axios.get<{
                success: boolean;
                unread_count: number;
                notifications: CustomerNotificationItem[];
            }>(endpointBase, {
                signal: controller.signal,
            });

            if (response.data?.success) {
                setNotificationList(response.data.notifications ?? []);
                setUnreadCount(
                    typeof response.data.unread_count === 'number'
                        ? response.data.unread_count
                        : 0
                );
            }
        } catch (err) {
            if (axios.isCancel(err)) {
                return;
            }
            console.error('Failed to fetch notifications:', err);
            setFetchError('Unable to load notifications. Please try again.');
        } finally {
            if (abortControllerRef.current === controller) {
                setIsLoading(false);
            }
        }
    }, [endpointBase, isAuthenticated]);

    const handlePopoverOpenChange = (nextOpen: boolean) => {
        setOpenState(nextOpen);
        setActionError(null);

        if (nextOpen) {
            void fetchNotifications();
        } else {
            abortControllerRef.current?.abort();
        }
    };

    const handleNotificationClick = async (item: CustomerNotificationItem) => {
        setActionError(null);

        if (!item.read_at && !markingIdsRef.current.has(item.id)) {
            markingIdsRef.current.add(item.id);
            const previousList = notificationList;
            const previousUnread = unreadCount;
            const optimisticReadAt = new Date().toISOString();

            setNotificationList((prev) =>
                prev.map((n) => (n.id === item.id ? { ...n, read_at: optimisticReadAt } : n))
            );
            setUnreadCount((prev) => Math.max(0, prev - 1));

            try {
                const response = await axios.post<{ success: boolean; unread_count?: number }>(
                    `${endpointBase}/${item.id}/read`
                );
                if (typeof response.data?.unread_count === 'number') {
                    setUnreadCount(response.data.unread_count);
                }
            } catch (err) {
                console.error('Failed to mark notification as read:', err);
                setNotificationList(previousList);
                setUnreadCount(previousUnread);
                setActionError('Failed to update notification status.');
                markingIdsRef.current.delete(item.id);
                return;
            } finally {
                markingIdsRef.current.delete(item.id);
            }
        }

        setOpenState(false);
        if (typeof item.url === 'string' && item.url.trim().length > 0) {
            router.visit(item.url);
        }
    };

    const handleMarkAllAsRead = async () => {
        if (unreadCount === 0 || isMarkingAll) {
            return;
        }

        setIsMarkingAll(true);
        setActionError(null);

        const previousList = notificationList;
        const previousUnread = unreadCount;
        const nowIso = new Date().toISOString();

        setNotificationList((prev) =>
            prev.map((n) => ({ ...n, read_at: n.read_at || nowIso }))
        );
        setUnreadCount(0);

        try {
            const response = await axios.post<{ success: boolean; unread_count?: number }>(
                `${endpointBase}/read-all`
            );
            if (typeof response.data?.unread_count === 'number') {
                setUnreadCount(response.data.unread_count);
            }
        } catch (err) {
            console.error('Failed to mark all notifications as read:', err);
            setNotificationList(previousList);
            setUnreadCount(previousUnread);
            setActionError('Failed to mark all notifications as read.');
        } finally {
            setIsMarkingAll(false);
        }
    };

    if (!isAuthenticated) {
        return null;
    }

    const displayBadgeCount = unreadCount > 99 ? '99+' : String(unreadCount);

    return (
        <Popover open={isOpen} onOpenChange={handlePopoverOpenChange}>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    className={cn(
                        'relative flex items-center justify-center w-9 h-9 rounded-full bg-slate-100/90 hover:bg-slate-200/80 text-slate-700 hover:text-slate-900 transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400 cursor-pointer',
                        triggerClassName
                    )}
                    title={triggerLabel}
                    aria-label={
                        unreadCount > 0
                            ? `${triggerLabel} (${unreadCount} unread)`
                            : triggerLabel
                    }
                >
                    <Bell className="w-[18px] h-[18px]" strokeWidth={1.85} />
                    {unreadCount > 0 && (
                        <Badge
                            variant="destructive"
                            className="absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 text-[10px] font-bold leading-none ring-2 ring-white shadow-xs pointer-events-none"
                        >
                            {displayBadgeCount}
                        </Badge>
                    )}
                </button>
            </PopoverTrigger>

            <PopoverContent
                align="end"
                sideOffset={8}
                collisionPadding={12}
                className="w-[calc(100vw-1.5rem)] max-w-[380px] sm:w-[380px] p-0 rounded-2xl border border-slate-200/90 bg-white overflow-hidden"
            >
                {/* Header */}
                <div className="px-5 py-3.5 flex items-center justify-between gap-2 bg-white">
                    <div className="flex items-center gap-2 min-w-0">
                        <h2 className="text-sm font-semibold text-slate-900 tracking-tight">
                            {headerTitle}
                        </h2>
                        {isLoading && notificationList.length > 0 && (
                            <Loader2 className="w-3.5 h-3.5 text-slate-400 animate-spin shrink-0" />
                        )}
                    </div>

                    {unreadCount > 0 && (
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={handleMarkAllAsRead}
                            disabled={isMarkingAll}
                            className="h-7 px-2 text-[11px] font-medium text-slate-500 hover:text-slate-900 shrink-0"
                        >
                            <CheckCheck strokeWidth={2} />
                            <span>{markAllLabel}</span>
                        </Button>
                    )}
                </div>

                <Separator className="bg-slate-100" />

                {/* Inline Error Banner when cached items are visible */}
                {(actionError || (fetchError && notificationList.length > 0)) && (
                    <div className="px-4 py-2 bg-red-50/90 border-b border-red-100 flex items-center justify-between gap-2 text-[11px] text-red-700">
                        <span className="truncate">{actionError || fetchError}</span>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={() => void fetchNotifications()}
                            className="h-6 px-2 text-[11px] font-semibold text-red-700 hover:bg-red-100 hover:text-red-800 shrink-0"
                        >
                            <RefreshCw />
                            <span>Retry</span>
                        </Button>
                    </div>
                )}

                {/* Notification List inside ScrollArea */}
                <ScrollArea className="max-h-[340px] [&>[data-radix-scroll-area-viewport]]:max-h-[340px]">
                    {isLoading && notificationList.length === 0 ? (
                        <div className="divide-y divide-slate-100" aria-busy="true" aria-label="Loading notifications">
                            {[0, 1, 2].map((idx) => (
                                <div key={idx} className="px-5 py-4 flex items-start gap-3.5">
                                    <div className="w-10 h-10 rounded-xl bg-slate-100 animate-pulse shrink-0" />
                                    <div className="flex-1 space-y-2 py-0.5">
                                        <div className="h-3.5 w-3/4 rounded bg-slate-100 animate-pulse" />
                                        <div className="h-3 w-full rounded bg-slate-100 animate-pulse" />
                                        <div className="flex items-center justify-between pt-1">
                                            <div className="h-2.5 w-20 rounded bg-slate-100 animate-pulse" />
                                            <div className="h-2.5 w-16 rounded bg-slate-100 animate-pulse" />
                                        </div>
                                    </div>
                                </div>
                            ))}
                        </div>
                    ) : fetchError && notificationList.length === 0 ? (
                        <div className="px-6 py-10 text-center">
                            <div className="w-10 h-10 rounded-xl bg-red-50 border border-red-100 mx-auto mb-3 flex items-center justify-center">
                                <AlertCircle className="w-5 h-5 text-red-500" strokeWidth={1.75} />
                            </div>
                            <p className="text-xs font-medium text-slate-800">
                                Failed to load notifications
                            </p>
                            <p className="text-[11px] text-slate-500 mt-1">
                                {fetchError}
                            </p>
                            <Button
                                variant="secondary"
                                size="sm"
                                onClick={() => void fetchNotifications()}
                                className="mt-3"
                            >
                                <RefreshCw />
                                <span>Try again</span>
                            </Button>
                        </div>
                    ) : notificationList.length === 0 ? (
                        <div className="px-6 py-10 text-center">
                            <div className="w-10 h-10 rounded-xl bg-slate-50 border border-slate-200/70 mx-auto mb-3 flex items-center justify-center">
                                <Bell className="w-5 h-5 text-slate-400" strokeWidth={1.6} />
                            </div>
                            <p className="text-xs font-medium text-slate-700">{emptyTitle}</p>
                            <p className="text-[11px] text-slate-400 mt-1 leading-relaxed">
                                {emptyDescription}
                            </p>
                        </div>
                    ) : (
                        <div>
                            {notificationList.map((item, index) => {
                                const isUnread = !item.read_at;
                                const { icon: CategoryIcon, iconClassName, boxClassName } =
                                    getCategoryVisual(item.type);

                                return (
                                    <Fragment key={item.id}>
                                        <button
                                            type="button"
                                            onClick={() => void handleNotificationClick(item)}
                                            className={cn(
                                                'w-full px-5 py-4 flex items-start gap-3.5 text-left transition-colors cursor-pointer focus:outline-none focus-visible:bg-slate-50',
                                                isUnread
                                                    ? 'bg-blue-50/35 hover:bg-blue-50/60'
                                                    : 'bg-white hover:bg-slate-50/90'
                                            )}
                                        >
                                            {/* Category Icon */}
                                            <div
                                                className={cn(
                                                    'w-10 h-10 rounded-xl border flex items-center justify-center shrink-0 mt-0.5',
                                                    boxClassName
                                                )}
                                            >
                                                <CategoryIcon
                                                    className={cn('w-[18px] h-[18px]', iconClassName)}
                                                    strokeWidth={1.8}
                                                />
                                            </div>

                                            {/* Notification Body */}
                                            <div className="flex-1 min-w-0">
                                                <div className="flex items-start justify-between gap-2">
                                                    <p
                                                        className={cn(
                                                            'text-[13px] font-medium leading-snug break-words',
                                                            isUnread
                                                                ? 'text-slate-900'
                                                                : 'text-slate-600'
                                                        )}
                                                    >
                                                        {item.title}
                                                    </p>
                                                    {isUnread && (
                                                        <span
                                                            className="w-2 h-2 rounded-full bg-blue-600 mt-1.5 shrink-0"
                                                            title="Unread"
                                                            aria-label="Unread notification"
                                                        />
                                                    )}
                                                </div>

                                                <div className="mt-1.5 flex items-center justify-between gap-2">
                                                    <span className="text-[11px] text-slate-400 font-normal truncate">
                                                        {item.created_at_human}
                                                    </span>
                                                    {item.assignment_no && (
                                                        <span className="text-[11px] font-mono font-medium text-slate-500 bg-slate-100/90 px-1.5 py-0.5 rounded shrink-0">
                                                            {item.assignment_no}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </button>

                                        {index < notificationList.length - 1 && (
                                            <Separator className="bg-slate-100" />
                                        )}
                                    </Fragment>
                                );
                            })}
                        </div>
                    )}
                </ScrollArea>

                <Separator className="bg-slate-100" />

                {/* Footer */}
                <div className="px-4 py-2.5 bg-slate-50/40">
                    <Link
                        href={monitoringHref}
                        onClick={() => setOpenState(false)}
                        className="flex items-center justify-center w-full py-1.5 rounded-lg text-xs font-medium text-slate-600 hover:text-slate-900 hover:bg-slate-100/80 transition-colors"
                    >
                        {monitoringLabel}
                    </Link>
                </div>
            </PopoverContent>
        </Popover>
    );
}
