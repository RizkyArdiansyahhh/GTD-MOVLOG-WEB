import { ShieldCheck } from 'lucide-react';
import type { VerificationDocument } from '../types';
import {
    PreviewHeader,
    PreviewSection,
    FieldItem,
    TransportSection,
    TotalSummaryGrid,
    LegacyFieldsSection,
    getDocumentData,
    hasStructuredShape,
    isPresent,
    formatExactValue,
    formatWithUnit,
    collectExtraEntries,
} from './shared';

interface InsurancePreviewProps {
    document: VerificationDocument;
}

const HANDLED_KEYS = new Set([
    'documentDetail',
    'documentReference',
    'transportDetail',
    'cargoDetail',
    'quantity',
    'totalQuantity',
    'insurance',
]);

export default function InsurancePreview({ document }: InsurancePreviewProps) {
    const data = getDocumentData(document);
    const structured = hasStructuredShape(data);

    const docDetail = data.documentDetail ?? {};
    const docNumber = docDetail.number ?? data.document_number ?? document.documentNumber;
    const docDate = docDetail.date ?? '';

    const docRef = data.documentReference ?? null;
    const transport = data.transportDetail ?? null;
    const cargoList = Array.isArray(data.cargoDetail) ? data.cargoDetail : [];
    const quantity = data.quantity ?? data.totalQuantity ?? null;
    const amountInsured = data.insurance?.amountInsured ?? data.sum_insured ?? null;
    const extraEntries = collectExtraEntries(data, structured ? HANDLED_KEYS : new Set());

    return (
        <div className="space-y-4 text-slate-800 font-sans">
            <PreviewHeader
                icon={<ShieldCheck size={16} />}
                title="Insurance"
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
                            <FieldItem
                                label="Insurance Number"
                                value={docDetail.number ?? data.document_number}
                                mono
                            />
                            <FieldItem label="Insurance Date" value={docDetail.date} />
                        </dl>
                    </PreviewSection>

                    <PreviewSection title="Document Reference">
                        <dl className="grid grid-cols-1 sm:grid-cols-3 gap-x-4 gap-y-2.5">
                            <FieldItem
                                label="Commercial Invoice Number"
                                value={docRef?.commercialInvoiceNumber}
                                mono
                            />
                            <FieldItem
                                label="Bill of Lading Number"
                                value={docRef?.billOfLadingNumber}
                                mono
                            />
                            <FieldItem
                                label="Shipment Contract Number"
                                value={docRef?.shipmentContractNumber}
                                mono
                            />
                        </dl>
                    </PreviewSection>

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
                                            <th className="py-2 px-2 font-semibold">
                                                Description of Goods
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                HS Code POL
                                            </th>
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
                                                <td className="py-2 px-2 text-right font-mono text-slate-700 whitespace-nowrap">
                                                    {isPresent(item?.hsCodePol ?? item?.hsCodePOL)
                                                        ? String(item.hsCodePol ?? item.hsCodePOL)
                                                        : '—'}
                                                </td>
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
                                        label: 'Total Gross Weight',
                                        value: formatWithUnit(
                                            quantity.totalGrossWeight,
                                            quantity.totalGrossWeightUnit,
                                        ),
                                    },
                                    {
                                        label: 'Total Packages',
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

                    <PreviewSection title="Insurance">
                        <div className="rounded-md border border-[#06283A] bg-[#06283A] px-3.5 py-2.5 flex items-center justify-between gap-3">
                            <span className="text-xs font-medium text-slate-200">
                                Amount Insured
                            </span>
                            <span className="text-sm font-mono font-semibold text-[#F6C343]">
                                {formatExactValue(amountInsured)}
                            </span>
                        </div>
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
