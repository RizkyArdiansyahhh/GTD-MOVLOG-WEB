import type { ReactNode } from 'react';
import type { VerificationDocument } from '../types';

export interface NormalizedParty {
    name: string;
    address: string;
    taxId: string;
}

/**
 * Safely extract raw document_data JSON from a VerificationDocument.
 */
export function getDocumentData(doc: VerificationDocument): Record<string, any> {
    if (doc.documentData && typeof doc.documentData === 'object' && !Array.isArray(doc.documentData)) {
        return doc.documentData;
    }
    return {};
}

/**
 * Check whether a value has meaningful non-empty content.
 */
export function isPresent(value: unknown): boolean {
    if (value === null || value === undefined) return false;
    if (typeof value === 'string') return value.trim() !== '';
    if (typeof value === 'number') return !Number.isNaN(value);
    if (typeof value === 'boolean') return true;
    return false;
}

/**
 * Format numeric strings with thousands separators while preserving exact decimal digits.
 * Non-numeric strings (or strings already containing units/symbols) are returned verbatim.
 */
export function formatExactValue(value: unknown): string {
    if (!isPresent(value)) return '—';
    const raw = String(value).trim();
    if (/^-?\d+(\.\d+)?$/.test(raw)) {
        const isNeg = raw.startsWith('-');
        const unsigned = isNeg ? raw.slice(1) : raw;
        const [intPart, decPart] = unsigned.split('.');
        const withCommas = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return `${isNeg ? '-' : ''}${withCommas}${decPart !== undefined ? `.${decPart}` : ''}`;
    }
    return raw;
}

/**
 * Combine a value with its optional unit without duplicating the unit if already embedded.
 */
export function formatWithUnit(value: unknown, unit?: unknown): string {
    if (!isPresent(value)) return '—';
    const formatted = formatExactValue(value);
    if (!isPresent(unit)) return formatted;
    const unitStr = String(unit).trim();
    if (formatted.toLowerCase().endsWith(unitStr.toLowerCase())) {
        return formatted;
    }
    return `${formatted} ${unitStr}`;
}

/**
 * Combine a currency code before a numeric value if both are present.
 */
export function formatCurrencyValue(value: unknown, currency?: unknown): string {
    if (!isPresent(value)) return '—';
    const formatted = formatExactValue(value);
    if (!isPresent(currency)) return formatted;
    const currStr = String(currency).trim();
    if (formatted.toUpperCase().startsWith(currStr.toUpperCase())) {
        return formatted;
    }
    return `${currStr} ${formatted}`;
}

/**
 * Normalize party details (object or legacy string) without fabricating missing fields.
 */
export function normalizeParty(raw: unknown): NormalizedParty | null {
    if (!raw) return null;
    if (typeof raw === 'string') {
        const trimmed = raw.trim();
        return trimmed ? { name: trimmed, address: '', taxId: '' } : null;
    }
    if (typeof raw === 'object' && !Array.isArray(raw)) {
        const obj = raw as Record<string, unknown>;
        const name = isPresent(obj.name) ? String(obj.name).trim() : '';
        const address = isPresent(obj.address) ? String(obj.address).trim() : '';
        const taxId = isPresent(obj.taxId) ? String(obj.taxId).trim() : '';
        if (!name && !address && !taxId) return null;
        return { name, address, taxId };
    }
    return null;
}

/**
 * Resolve ship/vessel name across Submit Document (`shippName`) and legacy (`shipName`, `vessel_name`) keys.
 */
export function resolveShipName(transport: Record<string, any> | null | undefined, fallback?: string): string {
    if (transport) {
        if (isPresent(transport.shippName)) return String(transport.shippName).trim();
        if (isPresent(transport.shipName)) return String(transport.shipName).trim();
        if (isPresent(transport.vessel_name)) return String(transport.vessel_name).trim();
    }
    return fallback ? fallback.trim() : '';
}

/**
 * Determine whether document_data follows the structured Submit Document format
 * rather than a flat legacy key-value record.
 */
export function hasStructuredShape(data: Record<string, any>): boolean {
    return Boolean(
        (data.documentDetail && typeof data.documentDetail === 'object') ||
        Array.isArray(data.cargoDetail) ||
        (data.transportDetail && typeof data.transportDetail === 'object') ||
        (data.quantity && typeof data.quantity === 'object') ||
        (data.totalQuantity && typeof data.totalQuantity === 'object') ||
        (data.documentReference && typeof data.documentReference === 'object') ||
        (data.commercialInvoiceRef && typeof data.commercialInvoiceRef === 'object') ||
        (data.insurance && typeof data.insurance === 'object') ||
        (data.shipper && typeof data.shipper === 'object') ||
        (data.consignee && typeof data.consignee === 'object') ||
        (data.notifyParty && typeof data.notifyParty === 'object')
    );
}

/**
 * Convert camelCase or snake_case keys to readable Title Case labels.
 */
export function formatFieldLabel(key: string): string {
    return key
        .replace(/_/g, ' ')
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .replace(/\b\w/g, (c) => c.toUpperCase());
}

/**
 * Collect non-handled scalar/object fields for legacy backward compatibility.
 */
export function collectExtraEntries(
    data: Record<string, any>,
    handledKeys: Set<string>,
): Array<{ key: string; label: string; value: string }> {
    const entries: Array<{ key: string; label: string; value: string }> = [];
    for (const [key, val] of Object.entries(data)) {
        if (handledKeys.has(key)) continue;
        if (!isPresent(val)) continue;
        if (typeof val === 'object') {
            if (Array.isArray(val) && val.length === 0) continue;
            entries.push({
                key,
                label: formatFieldLabel(key),
                value: JSON.stringify(val),
            });
        } else {
            entries.push({
                key,
                label: formatFieldLabel(key),
                value: formatExactValue(val),
            });
        }
    }
    return entries;
}

/**
 * Sum numeric values grouped by unit so mixed units are never silently added together.
 */
export function sumMeasurementsByUnit(
    items: Array<{ value: unknown; unit?: unknown }>,
): Array<{ total: string; unit: string }> {
    const totals = new Map<string, { sum: number; unit: string }>();
    for (const entry of items) {
        if (!isPresent(entry.value)) continue;
        const num = parseFloat(String(entry.value).replace(/,/g, ''));
        if (Number.isNaN(num)) continue;
        const rawUnit = isPresent(entry.unit) ? String(entry.unit).trim() : '';
        const unitKey = rawUnit.toUpperCase();
        const existing = totals.get(unitKey);
        if (existing) {
            existing.sum += num;
        } else {
            totals.set(unitKey, { sum: num, unit: rawUnit });
        }
    }
    return Array.from(totals.values()).map(({ sum, unit }) => {
        const rounded = Math.round((sum + Number.EPSILON) * 1000) / 1000;
        return {
            total: formatExactValue(rounded === 0 ? '0' : String(rounded)),
            unit,
        };
    });
}

/* ════════════════════════════════════════════════════════
    READ-ONLY PRESENTATIONAL PRIMITIVES
   ════════════════════════════════════════════════════════ */

interface PreviewHeaderProps {
    icon: ReactNode;
    title: string;
    documentNumber?: string | null;
    date?: string | null;
}

export function PreviewHeader({ icon, title, documentNumber, date }: PreviewHeaderProps) {
    return (
        <div className="flex items-start justify-between gap-3 border-b border-slate-200 pb-3">
            <div className="flex items-center gap-2.5 min-w-0">
                <div className="flex items-center justify-center rounded-lg bg-[#06283A] text-[#F6C343] w-8 h-8 shrink-0">
                    {icon}
                </div>
                <div className="min-w-0">
                    <h4 className="text-sm font-semibold text-[#06283A] leading-tight truncate">
                        {title}
                    </h4>
                    <p className="text-[11px] text-slate-500 mt-0.5 truncate">
                        Structured data submitted via form
                    </p>
                </div>
            </div>
            <div className="text-right shrink-0">
                <span className="text-xs font-mono font-semibold text-[#06283A] block">
                    {isPresent(documentNumber) ? String(documentNumber) : '—'}
                </span>
                {isPresent(date) && (
                    <span className="text-[11px] text-slate-500 block mt-0.5">
                        {String(date)}
                    </span>
                )}
            </div>
        </div>
    );
}

interface PreviewSectionProps {
    title: string;
    badge?: ReactNode;
    children: ReactNode;
}

export function PreviewSection({ title, badge, children }: PreviewSectionProps) {
    return (
        <section className="rounded-lg border border-slate-200 bg-white overflow-hidden">
            <div className="flex items-center justify-between gap-2 px-3 py-2 bg-slate-50 border-b border-slate-200">
                <h5 className="text-[11px] font-semibold uppercase tracking-wider text-[#06283A]">
                    {title}
                </h5>
                {badge}
            </div>
            <div className="p-3">{children}</div>
        </section>
    );
}

interface FieldItemProps {
    label: string;
    value: unknown;
    mono?: boolean;
    className?: string;
}

export function FieldItem({ label, value, mono = false, className = '' }: FieldItemProps) {
    const empty = !isPresent(value);
    return (
        <div className={`min-w-0 ${className}`}>
            <dt className="text-[11px] text-slate-500 leading-tight mb-0.5">{label}</dt>
            <dd
                className={[
                    'text-xs leading-snug break-words',
                    empty ? 'text-slate-400 italic' : 'text-slate-900 font-medium',
                    mono && !empty ? 'font-mono' : '',
                ].join(' ')}
            >
                {empty ? '—' : String(value)}
            </dd>
        </div>
    );
}

export function PartyFields({ party }: { party: NormalizedParty | null }) {
    if (!party) {
        return <p className="text-xs text-slate-400 italic">Not provided</p>;
    }
    return (
        <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2.5">
            <FieldItem label="Name" value={party.name} />
            <FieldItem label="Tax ID" value={party.taxId} mono />
            <FieldItem label="Address" value={party.address} className="sm:col-span-2" />
        </dl>
    );
}

export function TransportSection({
    transport,
    fallbackShipName,
}: {
    transport: Record<string, any> | null | undefined;
    fallbackShipName?: string;
}) {
    const pol = transport?.portOfLoading;
    const pod = transport?.portOfDischarge;
    const shipName = resolveShipName(transport, fallbackShipName);
    const voyage = transport?.voyage;

    if (!isPresent(pol) && !isPresent(pod) && !isPresent(shipName) && !isPresent(voyage)) {
        return (
            <PreviewSection title="Transport Detail">
                <p className="text-xs text-slate-400 italic">Not provided</p>
            </PreviewSection>
        );
    }

    return (
        <PreviewSection title="Transport Detail">
            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2.5">
                <FieldItem label="Port of Loading" value={pol} />
                <FieldItem label="Port of Discharge" value={pod} />
                <FieldItem label="Shipp Name" value={shipName} />
                <FieldItem label="Voyage" value={voyage} mono />
            </dl>
        </PreviewSection>
    );
}

export function TotalSummaryGrid({
    items,
}: {
    items: Array<{ label: string; value: string; highlight?: boolean }>;
}) {
    return (
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
            {items.map((item) => (
                <div
                    key={item.label}
                    className={[
                        'rounded-md border px-3 py-2',
                        item.highlight
                            ? 'border-[#06283A] bg-[#06283A] text-white'
                            : 'border-slate-200 bg-slate-50/70',
                    ].join(' ')}
                >
                    <span
                        className={[
                            'block text-[11px] leading-tight mb-1',
                            item.highlight ? 'text-slate-300' : 'text-slate-500',
                        ].join(' ')}
                    >
                        {item.label}
                    </span>
                    <span
                        className={[
                            'block text-xs font-mono font-semibold break-words',
                            item.highlight
                                ? 'text-[#F6C343]'
                                : item.value === '—'
                                  ? 'text-slate-400 italic font-sans font-normal'
                                  : 'text-[#06283A]',
                        ].join(' ')}
                    >
                        {item.value}
                    </span>
                </div>
            ))}
        </div>
    );
}

export interface GoodsQuantityRow {
    id?: string;
    measurementType?: string;
    measurementDescription?: string;
    quantityOfGoods?: string | number;
    goodsUnitMeasurement?: string;
}

export function GoodsQuantitiesReadOnlyTable({ entries }: { entries: GoodsQuantityRow[] }) {
    if (!entries || entries.length === 0) return null;

    return (
        <div className="mt-2 rounded-md border border-slate-200 overflow-hidden bg-white">
            <div className="px-2.5 py-1.5 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
                <span className="text-[11px] font-semibold text-slate-700">
                    Quantity of Goods &amp; Unit Measurements
                </span>
                <span className="text-[10px] text-slate-500 font-mono">{entries.length}</span>
            </div>
            <div className="overflow-x-auto">
                <table className="w-full text-left border-collapse text-[11px]">
                    <thead>
                        <tr className="border-b border-slate-200 text-slate-500 bg-slate-50/50">
                            <th className="py-1.5 px-2.5 font-medium">Measurement Description</th>
                            <th className="py-1.5 px-2.5 font-medium text-right">Quantity of Goods</th>
                            <th className="py-1.5 px-2.5 font-medium">Goods Unit Measurement</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100">
                        {entries.map((entry, idx) => (
                            <tr key={entry.id || idx}>
                                <td className="py-1.5 px-2.5 text-slate-800">
                                    {isPresent(entry.measurementDescription)
                                        ? String(entry.measurementDescription)
                                        : isPresent(entry.measurementType)
                                          ? formatFieldLabel(String(entry.measurementType))
                                          : '—'}
                                </td>
                                <td className="py-1.5 px-2.5 text-right font-mono text-slate-900">
                                    {formatExactValue(entry.quantityOfGoods)}
                                </td>
                                <td className="py-1.5 px-2.5 text-slate-700 font-medium">
                                    {isPresent(entry.goodsUnitMeasurement)
                                        ? String(entry.goodsUnitMeasurement)
                                        : '—'}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

export function LegacyFieldsSection({
    title = 'Recorded Document Data',
    note,
    entries,
}: {
    title?: string;
    note?: string;
    entries: Array<{ key: string; label: string; value: string }>;
}) {
    if (entries.length === 0) return null;

    return (
        <PreviewSection title={title}>
            {note && (
                <p className="text-[11px] text-slate-500 mb-3 pb-2 border-b border-slate-100">
                    {note}
                </p>
            )}
            <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2.5">
                {entries.map((entry) => (
                    <FieldItem key={entry.key} label={entry.label} value={entry.value} />
                ))}
            </dl>
        </PreviewSection>
    );
}
