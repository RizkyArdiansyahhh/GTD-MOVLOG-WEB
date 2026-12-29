import { useEffect, useMemo, useState } from 'react';
import { ChevronLeft, ChevronRight, Package, Search, X } from 'lucide-react';
import type { VerificationDocument } from '../types';
import {
    PreviewHeader,
    PreviewSection,
    FieldItem,
    PartyFields,
    TransportSection,
    TotalSummaryGrid,
    GoodsQuantitiesReadOnlyTable,
    LegacyFieldsSection,
    getDocumentData,
    normalizeParty,
    hasStructuredShape,
    isPresent,
    formatExactValue,
    formatWithUnit,
    formatCurrencyValue,
    collectExtraEntries,
    sumMeasurementsByUnit,
    type GoodsQuantityRow,
} from './shared';

interface PackingListPreviewProps {
    document: VerificationDocument;
}

const HANDLED_KEYS = new Set([
    'documentDetail',
    'shipper',
    'consignee',
    'transportDetail',
    'cargoDetail',
]);

function extractMeasurement(
    item: any,
    measurementType: string,
    preferredUnits: string[],
    legacyField: string,
    fallbackUnit: string,
): { value: unknown; unit: string } {
    const list: GoodsQuantityRow[] = Array.isArray(item?.goodsQuantities) ? item.goodsQuantities : [];
    const matches = list.filter(
        (g) => g?.measurementType === measurementType && isPresent(g?.quantityOfGoods),
    );
    if (matches.length > 0) {
        for (const u of preferredUnits) {
            const hit = matches.find(
                (m) => String(m?.goodsUnitMeasurement ?? '').trim().toUpperCase() === u,
            );
            if (hit) {
                return {
                    value: hit.quantityOfGoods,
                    unit: String(hit.goodsUnitMeasurement),
                };
            }
        }
        const first = matches[0];
        return {
            value: first.quantityOfGoods,
            unit: isPresent(first.goodsUnitMeasurement) ? String(first.goodsUnitMeasurement) : fallbackUnit,
        };
    }
    return {
        value: item?.[legacyField],
        unit: fallbackUnit,
    };
}

export default function PackingListPreview({ document }: PackingListPreviewProps) {
    const [cargoQuery, setCargoQuery] = useState('');
    const [cargoPage, setCargoPage] = useState(1);
    const CARGO_PAGE_SIZE = 25;

    useEffect(() => {
        setCargoQuery('');
        setCargoPage(1);
    }, [document.id]);

    const data = getDocumentData(document);
    const structured = hasStructuredShape(data);

    const docDetail = data.documentDetail ?? {};
    const docNumber = docDetail.number ?? data.document_number ?? document.documentNumber;
    const docDate = docDetail.date ?? '';
    const termOfShipment = docDetail.termOfShipment ?? '';
    const isFob = String(termOfShipment).toUpperCase() === 'FOB';

    const shipper = normalizeParty(data.shipper);
    const consignee = normalizeParty(data.consignee);
    const transport = data.transportDetail ?? null;

    const cargoList = useMemo(
        () => (Array.isArray(data.cargoDetail) ? data.cargoDetail : []),
        [data.cargoDetail],
    );
    const filteredCargoEntries = useMemo(() => {
        const q = cargoQuery.trim().toLowerCase();
        const rows: Array<{ item: any; idx: number }> = [];
        for (let idx = 0; idx < cargoList.length; idx++) {
            const item = cargoList[idx];
            if (q) {
                const haystack = [
                    item?.marksNumber,
                    item?.descriptionOfGoods,
                    item?.description,
                    item?.type,
                    item?.brand,
                    item?.remark,
                ]
                    .filter((v) => isPresent(v))
                    .map((v) => String(v))
                    .join(' ')
                    .toLowerCase();
                if (!haystack.includes(q)) continue;
            }
            rows.push({ item, idx });
        }
        return rows;
    }, [cargoList, cargoQuery]);

    const shouldPaginateCargo = filteredCargoEntries.length > CARGO_PAGE_SIZE;
    const totalCargoPages = Math.max(
        1,
        shouldPaginateCargo ? Math.ceil(filteredCargoEntries.length / CARGO_PAGE_SIZE) : 1,
    );
    const safeCargoPage = Math.min(cargoPage, totalCargoPages);
    const cargoStart = shouldPaginateCargo ? (safeCargoPage - 1) * CARGO_PAGE_SIZE : 0;
    const visibleCargoEntries = shouldPaginateCargo
        ? filteredCargoEntries.slice(cargoStart, cargoStart + CARGO_PAGE_SIZE)
        : filteredCargoEntries;
    const hasGoodsQuantities = cargoList.some(
        (item: any) => Array.isArray(item?.goodsQuantities) && item.goodsQuantities.length > 0,
    );
    const hasMarksOrPackageType = cargoList.some(
        (item: any) => isPresent(item?.marksNumber) || isPresent(item?.packageType) || isPresent(item?.remark),
    );

    const extraEntries = collectExtraEntries(data, structured ? HANDLED_KEYS : new Set());

    // Compute accurate per-unit summary totals directly from submitted cargo rows (matching PackingListStep)
    const pkgTotals = sumMeasurementsByUnit(
        cargoList.map((i: any) => ({
            value: i?.quantityOfPackage ?? i?.quantityPackage,
            unit: i?.packageUnitMeasurement ?? i?.packageUnit ?? '',
        })),
    );
    const netWeightTotals = sumMeasurementsByUnit(
        cargoList.map((i: any) =>
            extractMeasurement(i, 'net_weight', ['KGS', 'KG', 'TON', 'MT'], 'netWeight', 'KGS'),
        ),
    );
    const grossWeightTotals = sumMeasurementsByUnit(
        cargoList.map((i: any) =>
            extractMeasurement(i, 'gross_weight', ['KGS', 'KG', 'TON', 'MT'], 'grossWeight', 'KGS'),
        ),
    );
    const volumeTotals = sumMeasurementsByUnit(
        cargoList.map((i: any) =>
            extractMeasurement(i, 'volume', ['CBM', 'M3'], 'volumeDimension', 'CBM'),
        ),
    );
    const freightTonTotals = sumMeasurementsByUnit(
        cargoList
            .map((i: any) => {
                const list: GoodsQuantityRow[] = Array.isArray(i?.goodsQuantities) ? i.goodsQuantities : [];
                const hit = list.find(
                    (g) => g?.measurementType === 'freight_ton' && isPresent(g?.quantityOfGoods),
                );
                return hit ? { value: hit.quantityOfGoods, unit: hit.goodsUnitMeasurement || 'FT' } : null;
            })
            .filter(Boolean) as Array<{ value: unknown; unit: string }>,
    );

    const formatTotalsList = (rows: Array<{ total: string; unit: string }>) =>
        rows.length === 0 ? '—' : rows.map((r) => (r.unit ? `${r.total} ${r.unit}` : r.total)).join(' / ');

    const summaryItems = [
        { label: 'Total Packages', value: formatTotalsList(pkgTotals) },
        { label: 'Total Net Weight', value: formatTotalsList(netWeightTotals) },
        { label: 'Total Gross Weight', value: formatTotalsList(grossWeightTotals) },
        { label: 'Total Volume', value: formatTotalsList(volumeTotals) },
        ...(freightTonTotals.length > 0
            ? [{ label: 'Total Freight Ton', value: formatTotalsList(freightTonTotals) }]
            : []),
    ];

    const hasSummaryValues = summaryItems.some((item) => item.value !== '—');

    return (
        <div className="space-y-4 text-slate-800 font-sans">
            <PreviewHeader
                icon={<Package size={16} />}
                title="Packing List"
                documentNumber={docNumber}
                date={docDate}
            />

            {!structured ? (
                <LegacyFieldsSection
                    note="Legacy document format. Showing all recorded fields from submitted data."
                    entries={extraEntries}
                />
            ) : (
                <>
                    <PreviewSection title="Document Detail">
                        <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2.5">
                            <FieldItem label="Number" value={docDetail.number ?? data.document_number} mono />
                            <FieldItem label="Date" value={docDetail.date} />
                            <FieldItem
                                label="Shipment Contract Number"
                                value={docDetail.shipmentContractNumber}
                                mono
                            />
                            <FieldItem label="Term of Shipment" value={termOfShipment} />
                            {(isFob || isPresent(docDetail.oceanFreight)) && (
                                <FieldItem
                                    label="Ocean Freight"
                                    value={
                                        isPresent(docDetail.oceanFreight)
                                            ? formatCurrencyValue(
                                                  docDetail.oceanFreight,
                                                  docDetail.oceanFreightCurrency,
                                              )
                                            : null
                                    }
                                    mono
                                />
                            )}
                            {(isFob || isPresent(docDetail.insurance)) && (
                                <FieldItem
                                    label="Insurance"
                                    value={
                                        isPresent(docDetail.insurance)
                                            ? formatCurrencyValue(
                                                  docDetail.insurance,
                                                  docDetail.insuranceCurrency,
                                              )
                                            : null
                                    }
                                    mono
                                />
                            )}
                        </dl>
                    </PreviewSection>

                    <div className="grid grid-cols-1 gap-4">
                        <PreviewSection title="Shipper">
                            <PartyFields party={shipper} />
                        </PreviewSection>

                        <PreviewSection title="Consignee">
                            <PartyFields party={consignee} />
                        </PreviewSection>
                    </div>

                    <TransportSection transport={transport} />

                    <PreviewSection
                        title="Cargo Detail"
                        badge={
                            <span className="text-[11px] font-mono text-slate-500">
                                {cargoList.length} item{cargoList.length === 1 ? '' : 's'}
                            </span>
                        }
                    >
                        {cargoList.length > 10 && (
                            <div className="mb-3 flex items-center gap-2">
                                <div className="relative flex-1">
                                    <Search
                                        size={14}
                                        className="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-400"
                                    />
                                    <input
                                        type="text"
                                        value={cargoQuery}
                                        onChange={(e) => {
                                            setCargoQuery(e.target.value);
                                            setCargoPage(1);
                                        }}
                                        placeholder="Cari nomor marking atau nama barang..."
                                        className="w-full rounded-md border border-slate-200 bg-slate-50 py-1.5 pl-8 pr-7 text-xs text-slate-800 placeholder:text-slate-400 focus:border-[#06283A] focus:bg-white focus:outline-none"
                                    />
                                    {cargoQuery && (
                                        <button
                                            type="button"
                                            aria-label="Hapus pencarian"
                                            onClick={() => {
                                                setCargoQuery('');
                                                setCargoPage(1);
                                            }}
                                            className="absolute right-2 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                                        >
                                            <X size={13} />
                                        </button>
                                    )}
                                </div>
                                {cargoQuery && (
                                    <span className="text-[11px] font-mono text-slate-500 shrink-0">
                                        {filteredCargoEntries.length} / {cargoList.length}
                                    </span>
                                )}
                            </div>
                        )}
                        {cargoList.length === 0 ? (
                            <p className="text-xs text-slate-400 italic">No cargo items recorded.</p>
                        ) : visibleCargoEntries.length === 0 ? (
                            <p className="text-xs text-slate-400 italic py-4 text-center">
                                Tidak ada barang yang cocok dengan &ldquo;{cargoQuery}&rdquo;.
                            </p>
                        ) : hasGoodsQuantities ? (
                            <div className="space-y-3">
                                {visibleCargoEntries.map(({ item, idx }) => {
                                    const goodsQuantities: GoodsQuantityRow[] = Array.isArray(item?.goodsQuantities)
                                        ? item.goodsQuantities
                                        : [];
                                    return (
                                        <div
                                            key={item?.id || idx}
                                            className="rounded-lg border border-slate-200 bg-slate-50/40 p-3"
                                        >
                                            <div className="flex items-start justify-between gap-2 mb-2 pb-2 border-b border-slate-200/80">
                                                <div className="min-w-0">
                                                    <span className="text-[10px] font-mono text-slate-400 mr-1.5">
                                                        #{idx + 1}
                                                    </span>
                                                    <span className="text-xs font-semibold text-[#06283A] break-words">
                                                        {isPresent(item?.descriptionOfGoods)
                                                            ? String(item.descriptionOfGoods)
                                                            : isPresent(item?.description)
                                                              ? String(item.description)
                                                              : '—'}
                                                    </span>
                                                </div>
                                                {isPresent(item?.quantityOfPackage) && (
                                                    <span className="text-[11px] font-mono font-medium text-slate-700 bg-white border border-slate-200 rounded px-2 py-0.5 shrink-0">
                                                        {formatWithUnit(
                                                            item.quantityOfPackage,
                                                            item.packageUnitMeasurement,
                                                        )}
                                                    </span>
                                                )}
                                            </div>

                                            <dl className="grid grid-cols-2 sm:grid-cols-3 gap-x-4 gap-y-2">
                                                <FieldItem label="Type" value={item?.type} />
                                                <FieldItem label="Brand" value={item?.brand} />
                                                <FieldItem
                                                    label="Quantity of Package"
                                                    value={
                                                        isPresent(item?.quantityOfPackage)
                                                            ? formatWithUnit(
                                                                  item.quantityOfPackage,
                                                                  item.packageUnitMeasurement,
                                                              )
                                                            : null
                                                    }
                                                    mono
                                                />
                                                {isPresent(item?.packageType) && (
                                                    <FieldItem label="Package Type" value={item.packageType} />
                                                )}
                                                {isPresent(item?.marksNumber) && (
                                                    <FieldItem
                                                        label="Marks Number"
                                                        value={item.marksNumber}
                                                        mono
                                                    />
                                                )}
                                                {isPresent(item?.remark) && (
                                                    <FieldItem label="Remark" value={item.remark} />
                                                )}
                                            </dl>

                                            {goodsQuantities.length > 0 ? (
                                                <GoodsQuantitiesReadOnlyTable entries={goodsQuantities} />
                                            ) : (
                                                <dl className="grid grid-cols-2 sm:grid-cols-4 gap-x-4 gap-y-2 mt-2 pt-2 border-t border-slate-200/70">
                                                    <FieldItem
                                                        label="Quantity of Goods"
                                                        value={
                                                            isPresent(item?.quantityOfGoods)
                                                                ? formatWithUnit(
                                                                      item.quantityOfGoods,
                                                                      item.goodsUnitMeasurement,
                                                                  )
                                                                : null
                                                        }
                                                        mono
                                                    />
                                                    <FieldItem
                                                        label="Net Weight"
                                                        value={formatExactValue(item?.netWeight)}
                                                        mono
                                                    />
                                                    <FieldItem
                                                        label="Gross Weight"
                                                        value={formatExactValue(item?.grossWeight)}
                                                        mono
                                                    />
                                                    <FieldItem
                                                        label="Volume / Dimension"
                                                        value={formatExactValue(item?.volumeDimension)}
                                                        mono
                                                    />
                                                </dl>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <div className="overflow-x-auto -mx-3 px-3">
                                <table className="w-full text-left border-collapse text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 bg-slate-50 text-slate-600">
                                            <th className="py-2 px-2 font-semibold w-8">#</th>
                                            <th className="py-2 px-2 font-semibold min-w-[140px]">
                                                Description of Goods
                                            </th>
                                            <th className="py-2 px-2 font-semibold whitespace-nowrap">
                                                Type / Brand
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Qty Goods
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Qty Package
                                            </th>
                                            {hasMarksOrPackageType && (
                                                <th className="py-2 px-2 font-semibold whitespace-nowrap">
                                                    Pkg Type / Marks
                                                </th>
                                            )}
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Net Weight
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Gross Weight
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Volume / Dim
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {visibleCargoEntries.map(({ item, idx }) => {
                                            const typeVal = isPresent(item?.type) ? String(item.type) : '';
                                            const brandVal = isPresent(item?.brand) ? String(item.brand) : '';
                                            const qtyGoods = item?.quantityOfGoods ?? item?.quantityGoods;
                                            const unitGoods = item?.goodsUnitMeasurement ?? item?.goodsUnit;
                                            const qtyPkg = item?.quantityOfPackage ?? item?.quantityPackage;
                                            const unitPkg = item?.packageUnitMeasurement ?? item?.packageUnit;

                                            return (
                                                <tr key={item?.id || idx} className="align-top">
                                                    <td className="py-2 px-2 font-mono text-slate-400">
                                                        {idx + 1}
                                                    </td>
                                                    <td className="py-2 px-2 font-medium text-slate-900 break-words">
                                                        {isPresent(item?.descriptionOfGoods)
                                                            ? String(item.descriptionOfGoods)
                                                            : isPresent(item?.description)
                                                              ? String(item.description)
                                                              : '—'}
                                                    </td>
                                                    <td className="py-2 px-2 text-slate-700 whitespace-nowrap">
                                                        {typeVal || brandVal ? (
                                                            <div>
                                                                <div>{typeVal || '—'}</div>
                                                                {brandVal && (
                                                                    <div className="text-[11px] text-slate-500">
                                                                        {brandVal}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        ) : (
                                                            <span className="text-slate-400">—</span>
                                                        )}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {isPresent(qtyGoods)
                                                            ? formatWithUnit(qtyGoods, unitGoods)
                                                            : '—'}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {isPresent(qtyPkg)
                                                            ? formatWithUnit(qtyPkg, unitPkg)
                                                            : '—'}
                                                    </td>
                                                    {hasMarksOrPackageType && (
                                                        <td className="py-2 px-2 text-[11px] text-slate-700">
                                                            {isPresent(item?.packageType) && (
                                                                <div>{String(item.packageType)}</div>
                                                            )}
                                                            {isPresent(item?.marksNumber) && (
                                                                <div className="font-mono text-slate-500">
                                                                    {String(item.marksNumber)}
                                                                </div>
                                                            )}
                                                            {isPresent(item?.remark) && (
                                                                <div className="text-slate-500 italic">
                                                                    {String(item.remark)}
                                                                </div>
                                                            )}
                                                            {!isPresent(item?.packageType) &&
                                                                !isPresent(item?.marksNumber) &&
                                                                !isPresent(item?.remark) &&
                                                                '—'}
                                                        </td>
                                                    )}
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {formatExactValue(item?.netWeight)}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono font-medium text-slate-900 whitespace-nowrap">
                                                        {formatExactValue(item?.grossWeight)}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {formatExactValue(
                                                            item?.volumeDimension ?? item?.volume,
                                                        )}
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        )}
                        {shouldPaginateCargo && (
                            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-2.5 text-[11px] text-slate-600">
                                <span>
                                    Menampilkan {cargoStart + 1}–{Math.min(cargoStart + CARGO_PAGE_SIZE, filteredCargoEntries.length)} dari {filteredCargoEntries.length} item
                                </span>
                                <div className="flex items-center gap-1.5">
                                    <button
                                        type="button"
                                        disabled={safeCargoPage <= 1}
                                        onClick={() => setCargoPage((p) => Math.max(1, p - 1))}
                                        className="inline-flex items-center gap-1 rounded border border-slate-200 bg-white px-2 py-1 font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                                    >
                                        <ChevronLeft size={13} /> Prev
                                    </button>
                                    <span className="font-mono px-1">
                                        {safeCargoPage} / {totalCargoPages}
                                    </span>
                                    <button
                                        type="button"
                                        disabled={safeCargoPage >= totalCargoPages}
                                        onClick={() => setCargoPage((p) => Math.min(totalCargoPages, p + 1))}
                                        className="inline-flex items-center gap-1 rounded border border-slate-200 bg-white px-2 py-1 font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                                    >
                                        Next <ChevronRight size={13} />
                                    </button>
                                </div>
                            </div>
                        )}
                    </PreviewSection>

                    {hasSummaryValues && (
                        <PreviewSection title="Summary Totals">
                            <TotalSummaryGrid items={summaryItems} />
                        </PreviewSection>
                    )}

                    {extraEntries.length > 0 && (
                        <LegacyFieldsSection
                            title="Additional Recorded Fields"
                            entries={extraEntries}
                        />
                    )}
                </>
            )}

            {!structured && extraEntries.length === 0 && (
                <div className="rounded-lg border border-dashed border-slate-200 p-6 text-center text-xs text-slate-400">
                    No structured data available for this document.
                </div>
            )}
        </div>
    );
}
