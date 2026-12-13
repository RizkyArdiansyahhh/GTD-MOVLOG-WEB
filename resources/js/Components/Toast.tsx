import { useCallback, useEffect, useRef, useState } from 'react';
import { usePage } from '@inertiajs/react';

export type ToastType = 'success' | 'warning' | 'info' | 'error';

interface ToastItem {
    id: number;
    type: ToastType;
    title: string;
    message?: string;
}

interface FlashProps {
    success?: string;
    warning?: string;
    info?: string;
    error?: string;
}

let nextId = 0;

type ToastListener = (item: Omit<ToastItem, 'id'>) => void;
let activeListener: ToastListener | null = null;

// ── Styles ────────────────────────────────────────────────────────────────
const BG: Record<ToastType, string> = {
    success: '#16a34a',
    warning: '#d97706',
    info: '#2563eb',
    error: '#dc2626',
};
const SHADOW: Record<ToastType, string> = {
    success: '0 8px 24px rgba(22, 163, 74, 0.28)',
    warning: '0 8px 24px rgba(217, 119, 6, 0.28)',
    info: '0 8px 24px rgba(37, 99, 235, 0.28)',
    error: '0 8px 24px rgba(220, 38, 38, 0.28)',
};
const TITLE: Record<ToastType, string> = {
    success: 'Success',
    warning: 'Warning',
    info: 'Info',
    error: 'Error',
};

/**
 * Single imperative toast helper matching the global front-toast style.
 * Dispatches to the single mounted <Toast /> container.
 */
export const showToast = {
    success: (message: string, title = TITLE.success) =>
        activeListener?.({ type: 'success', title, message }),
    warning: (message: string, title = TITLE.warning) =>
        activeListener?.({ type: 'warning', title, message }),
    info: (message: string, title = TITLE.info) =>
        activeListener?.({ type: 'info', title, message }),
    error: (message: string, title = TITLE.error) =>
        activeListener?.({ type: 'error', title, message }),
};

// ── Single toast card ─────────────────────────────────────────────────────
function ToastCard({ item, onDone }: { item: ToastItem; onDone: (id: number) => void }) {
    const [visible, setVisible] = useState(false);
    const timerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    useEffect(() => {
        // Slide in
        const show = requestAnimationFrame(() => setVisible(true));

        // After 4 s, slide out then remove
        timerRef.current = setTimeout(() => {
            setVisible(false);
            setTimeout(() => onDone(item.id), 280); // wait for exit anim
        }, 4000);

        return () => {
            cancelAnimationFrame(show);
            if (timerRef.current) clearTimeout(timerRef.current);
        };
    }, [item.id, onDone]);

    return (
        <div
            role="alert"
            aria-live="polite"
            style={{
                background: BG[item.type],
                borderRadius: '10px',
                padding: '13px 16px',
                boxShadow: SHADOW[item.type],
                maxWidth: '340px',
                width: 'calc(100vw - 32px)',
                transform: visible ? 'translateX(0)' : 'translateX(120%)',
                opacity: visible ? 1 : 0,
                transition: 'transform 250ms ease-out, opacity 250ms ease-out',
                cursor: 'pointer',
            }}
            onClick={() => {
                setVisible(false);
                setTimeout(() => onDone(item.id), 280);
            }}
        >
            <p style={{ fontSize: '12px', fontWeight: 600, color: 'white', margin: 0 }}>
                {item.title}
            </p>
            {item.message && (
                <p
                    style={{
                        fontSize: '11px',
                        color: 'rgba(255,255,255,0.82)',
                        margin: '3px 0 0',
                        lineHeight: 1.45,
                    }}
                >
                    {item.message}
                </p>
            )}
        </div>
    );
}

// ── Toast container (reads from Inertia flash props & showToast helper) ───
export default function Toast() {
    const { flash } = usePage<{ flash?: FlashProps }>().props;
    const [toasts, setToasts] = useState<ToastItem[]>([]);
    const prevRef = useRef<FlashProps>({});

    useEffect(() => {
        const handler: ToastListener = (item) => {
            setToasts((prev) => [{ ...item, id: ++nextId }, ...prev]);
        };

        activeListener = handler;

        return () => {
            if (activeListener === handler) {
                activeListener = null;
            }
        };
    }, []);

    useEffect(() => {
        const prev = prevRef.current;
        const added: ToastItem[] = [];

        if (flash?.warning && flash.warning !== prev.warning) {
            added.push({
                id: ++nextId,
                type: 'warning',
                title: TITLE.warning,
                message: flash.warning,
            });
        } else if (flash?.success && flash.success !== prev.success) {
            added.push({
                id: ++nextId,
                type: 'success',
                title: /verif/i.test(flash.success) ? 'Verified' : TITLE.success,
                message: flash.success,
            });
        }
        if (flash?.info && flash.info !== prev.info) {
            added.push({
                id: ++nextId,
                type: 'info',
                title: TITLE.info,
                message: flash.info,
            });
        }
        if (flash?.error && flash.error !== prev.error) {
            added.push({
                id: ++nextId,
                type: 'error',
                title: /reject|ditolak/i.test(flash.error) ? 'Rejected' : TITLE.error,
                message: flash.error,
            });
        }

        if (added.length > 0) {
            setToasts((prev) => [...added, ...prev]);
        }

        prevRef.current = {
            success: flash?.success,
            warning: flash?.warning,
            info: flash?.info,
            error: flash?.error,
        };
    }, [flash?.success, flash?.warning, flash?.info, flash?.error]);

    const remove = useCallback(
        (id: number) => setToasts((prev) => prev.filter((t) => t.id !== id)),
        []
    );

    if (toasts.length === 0) return null;

    return (
        <div
            style={{
                position: 'fixed',
                top: '80px',
                right: '16px',
                zIndex: 200,
                display: 'flex',
                flexDirection: 'column',
                gap: '8px',
                alignItems: 'flex-end',
            }}
        >
            {toasts.map((item) => (
                <ToastCard key={item.id} item={item} onDone={remove} />
            ))}
        </div>
    );
}
