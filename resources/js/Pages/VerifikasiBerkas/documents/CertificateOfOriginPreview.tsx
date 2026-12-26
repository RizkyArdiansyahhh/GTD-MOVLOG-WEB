import { FileText } from 'lucide-react';
import type { VerificationDocument } from '../types';
import {
    PreviewHeader,
    PreviewSection,
    FieldItem,
    PartyFields,
    TransportSection,
    LegacyFieldsSection,
    getDocumentData,
    normalizeParty,
    hasStructuredShape,
    isPresent,
    formatExactValue,
    formatWithUnit,
    collectExtraEntries,
} from './shared';

interface CertificateOfOriginPreviewProps {
    document: VerificationDocument;
}

const HANDLED_KEYS = new Set([
    'documentDetail',
    'commercialInvoiceRef',
    'shipper',
    'consignee',
    'transportDetail',
    'cargoDetail',
]);

export default function CertificateOfOriginPreview({ document }: CertificateOfOriginPreviewProps) {
    const data = getDocumentData(document);
    const structured = hasStructuredShape(data);

    const docDetail = data.documentDetail ?? {};
    const docNumber = docDetail.number ?? data.document_number ?? document.documentNumber;
    const docDate = docDetail.date ?? '';

    const invoiceRef = data.commercialInvoiceRef ?? null;
    const shipper = normalizeParty(data.shipper);
    const consignee = normalizeParty(data.consignee);
    const transport = data.transportDetail ?? null;

    const cargoList = Array.isArray(data.cargoDetail) ? data.cargoDetail : [];
    const hasOptionalColumns = cargoList.some(
        (item: any) => isPresent(item?.marksNumber) || isPresent(item?.packageType),
    );
    const extraEntries = collectExtraEntries(data, structured ? HANDLED_KEYS : new Set());

    return (
        <div className="space-y-4 text-slate-800 font-sans">
            <PreviewHeader
                icon={<FileText size={16} />}
                title="Certificate of Origin (COO)"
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
                            <FieldItem label="COO / SKA Number" value={docDetail.number ?? data.document_number} mono />
                            <FieldItem label="Date" value={docDetail.date} />
                        </dl>
                    </PreviewSection>

                    <PreviewSection title="Commercial Invoice Reference">
                        <dl className="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-2.5">
                            <FieldItem
                                label="Invoice Number"
                                value={invoiceRef?.number ?? invoiceRef?.commercialInvoiceNumber}
                                mono
                            />
                            <FieldItem
                                label="Invoice Date"
                                value={invoiceRef?.date ?? invoiceRef?.commercialInvoiceDate}
                            />
                        </dl>
                    </PreviewSection>

                    <div className="grid grid-cols-1 gap-4">
                        <PreviewSection title="Shipper / Exporter">
                            <PartyFields party={shipper} />
                        </PreviewSection>

                        <PreviewSection title="Consignee / Importer">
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
                        {cargoList.length === 0 ? (
                            <p className="text-xs text-slate-400 italic">No cargo items recorded.</p>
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
                                                Type
                                            </th>
                                            <th className="py-2 px-2 font-semibold whitespace-nowrap">
                                                HS Code POL
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Qty Package
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Net Weight
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Gross Weight
                                            </th>
                                            <th className="py-2 px-2 font-semibold text-right whitespace-nowrap">
                                                Volume
                                            </th>
                                            {hasOptionalColumns && (
                                                <th className="py-2 px-2 font-semibold whitespace-nowrap">
                                                    Marks / Pkg Type
                                                </th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {cargoList.map((item: any, idx: number) => {
                                            const qtyPkg = item?.quantityOfPackage ?? item?.quantityPackage;
                                            const unitPkg = item?.packageUnitMeasurement ?? item?.packageUnit;
                                            const hsPol = item?.hsCodePol ?? item?.hsCodePOL;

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
                                                        {isPresent(item?.type) ? String(item.type) : '—'}
                                                    </td>
                                                    <td className="py-2 px-2 font-mono text-slate-700 whitespace-nowrap">
                                                        {isPresent(hsPol) ? String(hsPol) : '—'}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {isPresent(qtyPkg)
                                                            ? formatWithUnit(qtyPkg, unitPkg)
                                                            : '—'}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {formatExactValue(item?.netWeight)}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono font-medium text-slate-900 whitespace-nowrap">
                                                        {formatExactValue(item?.grossWeight)}
                                                    </td>
                                                    <td className="py-2 px-2 text-right font-mono text-slate-800 whitespace-nowrap">
                                                        {formatExactValue(item?.volume)}
                                                    </td>
                                                    {hasOptionalColumns && (
                                                        <td className="py-2 px-2 text-[11px] text-slate-700">
                                                            {isPresent(item?.marksNumber) && (
                                                                <div className="font-mono">
                                                                    {String(item.marksNumber)}
                                                                </div>
                                                            )}
                                                            {isPresent(item?.packageType) && (
                                                                <div className="text-slate-500">
                                                                    {String(item.packageType)}
                                                                </div>
                                                            )}
                                                            {!isPresent(item?.marksNumber) &&
                                                                !isPresent(item?.packageType) &&
                                                                '—'}
                                                        </td>
                                                    )}
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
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
