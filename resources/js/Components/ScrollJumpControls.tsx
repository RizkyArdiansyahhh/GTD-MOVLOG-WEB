import React, { useEffect, useRef, useState } from 'react';
import { ArrowDown } from 'lucide-react';

function getScrollBehavior(): ScrollBehavior {
    if (typeof window === 'undefined') return 'auto';
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ? 'auto'
        : 'smooth';
}

interface PageScrollJumpWrapperProps {
    children: React.ReactNode;
    className?: string;
}

/**
 * Single circular floating scroll button for long Document pages.
 * Automatically hides when the page fits without scrolling, points DOWN near
 * the top half, and smoothly flips UP once scrolled past the midpoint or bottom.
 */
export function PageScrollJumpWrapper({
    children,
    className = '',
}: PageScrollJumpWrapperProps) {
    const topSentinelRef = useRef<HTMLSpanElement | null>(null);
    const midSentinelRef = useRef<HTMLSpanElement | null>(null);
    const bottomSentinelRef = useRef<HTMLSpanElement | null>(null);
    const regionRef = useRef<HTMLDivElement | null>(null);

    const [canScrollUp, setCanScrollUp] = useState(false);
    const [canScrollDown, setCanScrollDown] = useState(false);
    const [pastMidpoint, setPastMidpoint] = useState(false);

    useEffect(() => {
        if (typeof window === 'undefined' || !('IntersectionObserver' in window)) {
            return;
        }

        const topEl = topSentinelRef.current;
        const midEl = midSentinelRef.current;
        const bottomEl = bottomSentinelRef.current;
        if (!topEl || !midEl || !bottomEl) return;

        const observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.target === topEl) {
                        setCanScrollUp(!entry.isIntersecting);
                    } else if (entry.target === bottomEl) {
                        setCanScrollDown(!entry.isIntersecting);
                    } else if (entry.target === midEl) {
                        // Midpoint sentinel sits at 45% height; if above viewport, user is past midpoint
                        setPastMidpoint(
                            !entry.isIntersecting &&
                                entry.boundingClientRect.top < 0,
                        );
                    }
                }
            },
            { threshold: 0 },
        );

        observer.observe(topEl);
        observer.observe(midEl);
        observer.observe(bottomEl);

        return () => observer.disconnect();
    }, []);

    const isVisible = canScrollUp || canScrollDown;
    const direction: 'up' | 'down' = !canScrollDown
        ? 'up'
        : !canScrollUp
          ? 'down'
          : pastMidpoint
            ? 'up'
            : 'down';

    const handleClick = () => {
        if (direction === 'up') {
            window.scrollTo({ top: 0, behavior: getScrollBehavior() });
            return;
        }

        const bottomEl = bottomSentinelRef.current;
        if (bottomEl) {
            bottomEl.scrollIntoView({
                behavior: getScrollBehavior(),
                block: 'end',
            });
            return;
        }
        window.scrollTo({
            top: document.documentElement.scrollHeight,
            behavior: getScrollBehavior(),
        });
    };

    const handleBlur = (e: React.FocusEvent<HTMLButtonElement>) => {
        if (!e.relatedTarget && !isVisible) {
            regionRef.current?.focus({ preventScroll: true });
        }
    };

    const label = direction === 'up' ? 'Ke paling atas' : 'Ke paling bawah';

    return (
        <div
            ref={regionRef}
            tabIndex={-1}
            className={`relative pb-16 outline-none ${className}`}
        >
            <span
                ref={topSentinelRef}
                aria-hidden="true"
                className="scroll-jump-sentinel"
            />
            <span
                ref={midSentinelRef}
                aria-hidden="true"
                className="scroll-jump-sentinel absolute left-0 top-[45%]"
            />

            {children}

            <span
                ref={bottomSentinelRef}
                aria-hidden="true"
                className="scroll-jump-sentinel"
            />

            <button
                type="button"
                data-visible={isVisible ? 'true' : 'false'}
                onClick={handleClick}
                onBlur={handleBlur}
                aria-label={label}
                title={label}
                tabIndex={isVisible ? 0 : -1}
                className="scroll-jump-btn fixed bottom-6 right-6 z-40 inline-flex h-11 w-11 items-center justify-center rounded-full border border-slate-200/90 bg-white/95 text-[#06283A] shadow-lg shadow-slate-900/12 backdrop-blur-sm hover:bg-[#06283A] hover:text-white hover:border-[#06283A] active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#06283A]/35 cursor-pointer"
            >
                <span
                    data-direction={direction}
                    className="scroll-jump-arrow"
                    aria-hidden="true"
                >
                    <ArrowDown size={19} strokeWidth={2.2} />
                </span>
            </button>
        </div>
    );
}

interface ScrollablePanelJumpControlsProps {
    containerRef: React.RefObject<HTMLDivElement | null>;
    topSentinelRef: React.RefObject<HTMLSpanElement | null>;
    bottomSentinelRef: React.RefObject<HTMLSpanElement | null>;
    label?: string;
}

/**
 * Single circular sticky jump button inside an independently scrollable
 * document panel (e.g. Verifikasi Berkas -> Submitted Data).
 * Auto-flips between Down and Up based on scroll position.
 */
export function ScrollablePanelJumpControls({
    containerRef,
    topSentinelRef,
    bottomSentinelRef,
}: ScrollablePanelJumpControlsProps) {
    const [canScrollUp, setCanScrollUp] = useState(false);
    const [canScrollDown, setCanScrollDown] = useState(false);

    useEffect(() => {
        if (typeof window === 'undefined' || !('IntersectionObserver' in window)) {
            return;
        }

        const root = containerRef.current;
        const topEl = topSentinelRef.current;
        const bottomEl = bottomSentinelRef.current;
        if (!root || !topEl || !bottomEl) return;

        const observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    if (entry.target === topEl) {
                        setCanScrollUp(!entry.isIntersecting);
                    } else if (entry.target === bottomEl) {
                        setCanScrollDown(!entry.isIntersecting);
                    }
                }
            },
            { root, threshold: 0 },
        );

        observer.observe(topEl);
        observer.observe(bottomEl);

        return () => observer.disconnect();
    }, [containerRef, topSentinelRef, bottomSentinelRef]);

    const isVisible = canScrollUp || canScrollDown;
    const direction: 'up' | 'down' = !canScrollDown ? 'up' : 'down';

    const handleClick = () => {
        const el = containerRef.current;
        if (!el) return;
        el.scrollTo({
            top: direction === 'up' ? 0 : el.scrollHeight,
            behavior: getScrollBehavior(),
        });
    };

    const handleBlur = (e: React.FocusEvent<HTMLButtonElement>) => {
        if (!e.relatedTarget && !isVisible) {
            containerRef.current?.focus({ preventScroll: true });
        }
    };

    const title = direction === 'up' ? 'Panel ke atas' : 'Panel ke bawah';

    return (
        <div className="sticky bottom-3 z-20 mt-3 flex justify-end pointer-events-none">
            <button
                type="button"
                data-visible={isVisible ? 'true' : 'false'}
                onClick={handleClick}
                onBlur={handleBlur}
                aria-label={title}
                title={title}
                tabIndex={isVisible ? 0 : -1}
                className="scroll-jump-btn inline-flex h-8 w-8 items-center justify-center rounded-full border border-slate-200/90 bg-white/95 text-[#06283A] shadow-md shadow-slate-900/10 backdrop-blur-sm hover:bg-[#06283A] hover:text-white hover:border-[#06283A] active:scale-95 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#06283A]/35 cursor-pointer"
            >
                <span
                    data-direction={direction}
                    className="scroll-jump-arrow"
                    aria-hidden="true"
                >
                    <ArrowDown size={15} strokeWidth={2.2} />
                </span>
            </button>
        </div>
    );
}
