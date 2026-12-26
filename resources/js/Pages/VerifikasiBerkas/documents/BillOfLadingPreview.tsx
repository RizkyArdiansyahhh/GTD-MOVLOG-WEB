import { Anchor } from 'lucide-react';
import type { VerificationDocument } from '../types';
import {
    PreviewHeader,
    PreviewSection,
    FieldItem,
    PartyFields,
    TransportSection,
    TotalSummaryGrid,
    LegacyFieldsSection,
    getDocumentData,
    normalizeParty,
    hasStructuredShape,
    isPresent,
    formatWithUnit,
    collectExtraEntries,
} from './shared';

interface BillOfLadingPreviewProps {
    document: VerificationDocument;
}

const HANDLED_KEYS = new Set([
    'documentDetail',
    'shipper',
    'consignee',
    'notifyParty',
    'transportDetail',
    'cargoDetail',
    'quantity',
    'totalQuantity',
]);

export default function BillOfLadingPreview({ document }: BillOfLadingPreviewProps) {
    const data = getDocumentData(document);
    const structured = hasStructuredShape(data);

    const docDetail = data.documentDetail ?? {};
    const docNumber = docDetail.number ?? data.document_number ?? document.documentNumber;
    const docDate = docDetail.date ?? '';

    const shipper = normalizeParty(data.shipper);
    const consignee = normalizeParty(data.consignee);
    const notifyParty = normalizeParty(data.notifyParty);
    const transport = data.transportDetail ?? null;

    const cargoList = Array.isArray(data.cargoDetail) ? data.cargoDetail : [];
    const hasMarksNumber = cargoList.some((item: any) => isPresent(item?.marksNumber));
    const hasItemWeights = cargoList.some(
        (item: any) =>
            isPresent(item?.grossWeight) || isPresent(item?.packages) || isPresent(item?.volume),
    );

    const quantity = data.quantity ?? data.totalQuantity ?? null;
    const extraEntries = collectExtraEntries(data, structured ? HANDLED_KEYS : new Set());

    return (
        <div className="space-y-4 text-slate-800 font-sans">
            <PreviewHeader
                icon={<Anchor size={16} />}
                title="Bill of Lading"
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
                        </dl>
                    </PreviewSection>

                    <div className="grid grid-cols-1 gap-4">
                        <PreviewSection title="Shipper">
                            <PartyFields party={shipper} />
                        </PreviewSection>

                        <PreviewSection title="Consignee">
                            <PartyFields party={consignee} />
                        </PreviewSection>

                        <PreviewSection title="Notify Party">
                            <PartyFields party={notifyParty} />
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
                        {cargoList.length === 0 ? (
                            <p className="text-xs text-slate-400 italic">No cargo items recorded.</p>
                        ) : (
                            <div className="overflow-x-auto -mx-3 px-3">
                                <table className="w-full text-left border-collapse text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 bg-slate-50 text-slate-600">
                                            <th className="py-2 px-2 font-semibold w-8">#</th>
                                            <th className="py-2 px-2 font-semibold min-w-[160px]">
                                                Description of Goods
                                            </th>
                                            <th className="py-2 px-2 font-semibold whitespace-nowrap">
                                                HS Code POL
                                            </th>
                                            {hasMarksNumber && (
                                                <th className="py-2 px-2 font-semibold whitespace-nowrap">
                                                    Marks Number
                                                </th>
                                            )}
                                            {hasItemWeights && (
                                                <>
                                                    <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                        Gross Weight
                                                    </th>
                                                    <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                        Packages
                                                    </th>
                                                    <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                        Volume
                                                    </th>
                                                </>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {cargoList.map((item: any, idx: number) => (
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
                                                <td className="py-2 px-2 font-mono text-slate-700 whitespace-nowrap">
                                                    {isPresent(item?.hsCodePol ?? item?.hsCodePOL)
                                                        ? String(item.hsCodePol ?? item.hsCodePOL)
                                                        : '—'}
                                                </td>
                                                {hasMarksNumber && (
                                                    <td className="py-2 px-2 font-mono text-slate-700 break-words">
                                                        {isPresent(item?.marksNumber)
                                                            ? String(item.marksNumber)
                                                            : '—'}
                                                    </td>
                                                )}
                                                {hasItemWeights && (
                                                    <>
                                                        <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                            {formatWithUnit(
                                                                item?.grossWeight,
                                                                quantity?.totalGrossWeightUnit,
                                                            )}
                                                        </td>
                                                        <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                            {formatWithUnit(
                                                                item?.packages,
                                                                quantity?.totalPackagesUnit,
                                                            )}
                                                        </td>
                                                        <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                            {formatWithUnit(
                                                                item?.volume,
                                                                quantity?.totalVolumeUnit,
                                                            )}
                                                        </td>
                                                    </>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </PreviewSection>

                    <PreviewSection title="Quantity">
                        {quantity ? (
                            <TotalSummaryGrid
                                items={[
                                    {
                                        label: 'Total of Gross Weight',
                                        value: formatWithUnit(
                                            quantity.totalGrossWeight,
                                            quantity.totalGrossWeightUnit,
                                        ),
                                    },
                                    {
                                        label: 'Total of Packages',
                                        value: formatWithUnit(
                                            quantity.totalPackages,
                                            quantity.totalPackagesUnit,
                                        ),
                                    },
                                    {
                                        label: 'Total Volume',
                                        value: formatWithUnit(
                                            quantity.totalVolume,
                                            quantity.totalVolumeUnit,
                                        ),
                                    },
                                ]}
                            />
                        ) : (
                            <p className="text-xs text-slate-400 italic">No totals recorded.</p>
                        )}
                    </PreviewSection>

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
