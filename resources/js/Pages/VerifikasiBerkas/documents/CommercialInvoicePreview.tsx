import { Receipt } from 'lucide-react';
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
    type GoodsQuantityRow,
} from './shared';

interface CommercialInvoicePreviewProps {
    document: VerificationDocument;
}

const HANDLED_KEYS = new Set([
    'documentDetail',
    'shipper',
    'consignee',
    'transportDetail',
    'cargoDetail',
    'totalQuantity',
    'quantity',
]);

export default function CommercialInvoicePreview({ document }: CommercialInvoicePreviewProps) {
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

    const cargoList = Array.isArray(data.cargoDetail) ? data.cargoDetail : [];
    const totalQuantity = data.totalQuantity ?? data.quantity ?? null;
    const extraEntries = collectExtraEntries(data, structured ? HANDLED_KEYS : new Set());

    return (
        <div className="space-y-4 text-slate-800 font-sans">
            <PreviewHeader
                icon={<Receipt size={16} />}
                title="Commercial Invoice"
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
                        {cargoList.length === 0 ? (
                            <p className="text-xs text-slate-400 italic">No cargo items recorded.</p>
                        ) : (
                            <div className="space-y-3">
                                {cargoList.map((item: any, idx: number) => {
                                    const hsPol = item?.hsCodePol ?? item?.hsCodePOL;
                                    const hsPod = item?.hsCodePod ?? item?.hsCodePOD;
                                    const qtyGoods = item?.quantityOfGoods ?? item?.quantityGoods;
                                    const unitGoods = item?.goodsUnitMeasurement ?? item?.goodsUnit;
                                    const qtyPkg = item?.quantityOfPackage ?? item?.quantityPackage;
                                    const unitPkg = item?.packageUnitMeasurement ?? item?.packageUnit;
                                    const priceVal = item?.priceOfGoods ?? item?.price;
                                    const goodsQuantities = Array.isArray(item?.goodsQuantities)
                                        ? (item.goodsQuantities as GoodsQuantityRow[])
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
                                                {isPresent(qtyPkg) && (
                                                    <span className="text-[11px] font-mono font-medium text-slate-700 bg-white border border-slate-200 rounded px-2 py-0.5 shrink-0">
                                                        {formatWithUnit(qtyPkg, unitPkg)}
                                                    </span>
                                                )}
                                            </div>

                                            <dl className="grid grid-cols-2 sm:grid-cols-3 gap-x-4 gap-y-2">
                                                <FieldItem label="Type" value={item?.type} />
                                                <FieldItem label="Brand" value={item?.brand} />
                                                <FieldItem
                                                    label="Quantity of Package"
                                                    value={
                                                        isPresent(qtyPkg)
                                                            ? formatWithUnit(qtyPkg, unitPkg)
                                                            : null
                                                    }
                                                    mono
                                                />
                                                <FieldItem
                                                    label="Price of Goods"
                                                    value={
                                                        isPresent(priceVal)
                                                            ? formatCurrencyValue(
                                                                  priceVal,
                                                                  item?.currency,
                                                              )
                                                            : null
                                                    }
                                                    mono
                                                />
                                                <FieldItem
                                                    label="HS Code POL"
                                                    value={hsPol}
                                                    mono
                                                />
                                                <FieldItem
                                                    label="HS Code POD"
                                                    value={hsPod}
                                                    mono
                                                />
                                                {goodsQuantities.length === 0 && (
                                                    <FieldItem
                                                        label="Quantity of Goods"
                                                        value={
                                                            isPresent(qtyGoods)
                                                                ? formatWithUnit(qtyGoods, unitGoods)
                                                                : null
                                                        }
                                                        mono
                                                    />
                                                )}
                                            </dl>

                                            {goodsQuantities.length > 0 && (
                                                <GoodsQuantitiesReadOnlyTable
                                                    entries={goodsQuantities}
                                                />
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </PreviewSection>

                    <PreviewSection title="Total Quantity">
                        {totalQuantity ? (
                            <TotalSummaryGrid
                                items={[
                                    {
                                        label: 'Total of Packages',
                                        value: formatWithUnit(
                                            totalQuantity.totalPackages,
                                            totalQuantity.totalPackagesUnit,
                                        ),
                                    },
                                    {
                                        label: 'Total of Goods',
                                        value: formatWithUnit(
                                            totalQuantity.totalGoods,
                                            totalQuantity.totalGoodsUnit,
                                        ),
                                    },
                                    {
                                        label: 'Total Price',
                                        value: isPresent(totalQuantity.totalPrice)
                                            ? formatCurrencyValue(
                                                  totalQuantity.totalPrice,
                                                  totalQuantity.totalPriceCurrency,
                                              )
                                            : formatExactValue(null),
                                        highlight: isPresent(totalQuantity.totalPrice),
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
