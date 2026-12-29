import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { FileText, Users, Ship, AlertCircle } from 'lucide-react';
import { FormSection, FieldGroup, Field } from '../FormSection';
import { ChangedDataModal } from '../ChangedDataModal';
import { PdfUploadCard } from '../PdfUploadCard';
import { CargoDetailList } from '../CargoDetailList';
import { GoodsQuantitiesTable } from '../GoodsQuantitiesTable';
import { CargoCsvImportModal, type CargoCsvConfirmPayload } from '../CargoCsvImportModal';
import { StepNavigation } from '../StepNavigation';
import { useWizard } from '../../hooks/useWizard';
import { MOCK_PL_DATA, MOCK_PL_BULK_DATA, MOCK_PL_PDF } from '../../constants/mockData';
import {
    getPlMeasurementValue,
    hydratePlCargoItem,
    mapRowsToPlItems,
    sumNumericStrings,
    syncPlLegacyMirrors,
} from '../../utils/cargoCsvMapping';
import type { GoodsQuantityItem, PackingListData, PlCargoItem, PdfFile, TermOfShipment } from '../../types/SubmitBerkas';

const CURRENCIES = ['USD', 'IDR', 'EUR', 'CNY', 'SGD'];
const PACKAGE_UNITS = ['Unit', 'Pcs', 'Box', 'Pallet', 'MT', 'Ton', 'KG', 'CBM', 'M3', 'Liter', 'Bulk'];
const BULK_PACKAGE_UNIT_SET = new Set(['BULK', 'MT', 'TON', 'TONS', 'KG', 'KGS', 'CBM', 'M3', 'LITER', 'L']);

function isBulkCargoItem(item: PlCargoItem): boolean {
    const pkgUnit = (item.packageUnitMeasurement || '').trim().toUpperCase();
    if (pkgUnit !== '') {
        return BULK_PACKAGE_UNIT_SET.has(pkgUnit);
    }
    const goodsUnit = (item.goodsUnitMeasurement || '').trim().toUpperCase();
    if (goodsUnit !== '' && BULK_PACKAGE_UNIT_SET.has(goodsUnit) && !(item.quantityOfPackage || '').trim()) {
        return true;
    }
    return false;
}

function sumMeasurementsByUnitLabel(
    items: PlCargoItem[],
    measurementType: string,
    preferredUnits: string[],
): string {
    const totals = new Map<string, number>();
    for (const item of items) {
        const list = Array.isArray(item.goodsQuantities) ? item.goodsQuantities : [];
        const matches = list.filter((g) => g.measurementType === measurementType && g.quantityOfGoods);
        let pickedValue = '';
        let pickedUnit = '';
        if (matches.length > 0) {
            for (const u of preferredUnits) {
                const hit = matches.find((m) => m.goodsUnitMeasurement.toUpperCase() === u.toUpperCase());
                if (hit) {
                    pickedValue = hit.quantityOfGoods;
                    pickedUnit = hit.goodsUnitMeasurement.toUpperCase();
                    break;
                }
            }
            if (!pickedValue) {
                pickedValue = matches[0].quantityOfGoods;
                pickedUnit = (matches[0].goodsUnitMeasurement || preferredUnits[0] || '').toUpperCase();
            }
        } else {
            pickedValue = getPlMeasurementValue(item, measurementType, preferredUnits);
            pickedUnit = (preferredUnits[0] || '').toUpperCase();
        }
        const n = Number(String(pickedValue).replace(/,/g, ''));
        if (!Number.isFinite(n) || n <= 0) continue;
        const unitKey = pickedUnit || (preferredUnits[0] || '');
        totals.set(unitKey, (totals.get(unitKey) ?? 0) + n);
    }
    if (totals.size === 0) return '';
    return Array.from(totals.entries())
        .map(([unit, sum]) => {
            const rounded = Math.round(sum * 1000) / 1000;
            return unit ? `${rounded} ${unit}` : String(rounded);
        })
        .join(' · ');
}

function makeEntryId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return `gq-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

function hydratePlData(source: PackingListData): PackingListData {
    return {
        ...source,
        cargoDetail: Array.isArray(source.cargoDetail)
            ? source.cargoDetail.map(hydratePlCargoItem)
            : [],
    };
}

/** ID tipe dokumen untuk Packing List (PL) di database */
const DOCUMENT_TYPE_ID_PL = "3";

const currencySelectStyle: React.CSSProperties = {
    width: '100%',
    height: 40,
    border: '1px solid #E2E8F0',
    borderRadius: 8,
    padding: '0 12px',
    fontSize: 13,
    color: '#06283A',
    background: '#fff',
    cursor: 'pointer',
};

const fieldLabelStyle: React.CSSProperties = {
    display: 'block',
    fontSize: 12,
    color: '#6B7280',
    marginBottom: 6,
    fontWeight: 500,
};

function ChangeWarningAlert({ message }: { message: string }) {
    return (
        <div
            style={{
                display: 'flex',
                alignItems: 'flex-start',
                gap: 10,
                padding: '10px 14px',
                background: '#FEF2F2',
                border: '1px solid #FECACA',
                borderRadius: 8,
                marginTop: 2,
            }}
        >
            <AlertCircle size={15} color="#DC2626" style={{ marginTop: 1, flexShrink: 0 }} />
            <span style={{ fontSize: 13, color: '#DC2626', lineHeight: 1.5 }}>{message}</span>
        </div>
    );
}

function createEmptyCargoItem(): PlCargoItem {
    return {
        id: makeEntryId(),
        descriptionOfGoods: '',
        type: '',
        brand: '',
        marksNumber: '',
        quantityOfPackage: '',
        packageUnitMeasurement: '',
        packageType: '',
        remark: '',
        goodsQuantities: [
            {
                id: makeEntryId(),
                measurementType: 'gross_weight',
                measurementDescription: 'Gross Weight',
                quantityOfGoods: '',
                goodsUnitMeasurement: 'KGS',
            },
        ],
        quantityOfGoods: '',
        goodsUnitMeasurement: '',
        netWeight: '',
        grossWeight: '',
        volumeDimension: '',
    };
}

function createEmptyData(): PackingListData {
    return {
        documentDetail: {
            number: '',
            date: '',
            shipmentContractNumber: '',
            termOfShipment: 'FOB',
            oceanFreightCurrency: '',
            oceanFreight: '',
            insuranceCurrency: '',
            insurance: '',
        },
        shipper: { name: '', address: '', taxId: '' },
        consignee: { name: '', address: '', taxId: '' },
        transportDetail: { portOfLoading: '', portOfDischarge: '', shippName: '', voyage: '' },
        cargoDetail: [createEmptyCargoItem()],
    };
}

export function PackingListStep() {
    const { wizardData, saveStepData, goNext, goBack, assignmentNoRef, selectedCustomer, isReadOnly } = useWizard();

    const ciData = wizardData.commercialInvoice?.data ?? null;
    const bolData = wizardData.billOfLading?.data ?? null;
    const savedData = wizardData.packingList?.data;
    const refData = ciData || bolData;
    const recommendationSource = ciData ? 'Commercial Invoice' : 'Bill of Lading';

    const [data, setData] = useState<PackingListData>(() => {
        if (savedData) return hydratePlData(savedData);
        return createEmptyData();
    });

    const [pdf, setPdf] = useState<PdfFile | null>(wizardData.packingList?.pdf ?? null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [changeWarnings, setChangeWarnings] = useState<Record<string, string>>({});
    const [isSaving, setIsSaving] = useState(false);
    const [showChangedModal, setShowChangedModal] = useState(false);
    const [changedSections, setChangedSections] = useState<string[]>([]);
    const [showCsvModal, setShowCsvModal] = useState(false);

    const handleCsvConfirm = ({ rows, mode, defaultPackageUnit }: CargoCsvConfirmPayload) => {
        const imported = mapRowsToPlItems(rows, defaultPackageUnit);
        if (imported.length === 0) return;
        setData((prev) => ({
            ...prev,
            cargoDetail: mode === 'append' ? [...prev.cargoDetail, ...imported] : imported,
        }));
    };

    const plTotalPackages = sumNumericStrings(data.cargoDetail, (i) => i.quantityOfPackage);
    const plTotalNetWeight = sumMeasurementsByUnitLabel(data.cargoDetail, 'net_weight', ['KGS', 'KG', 'TON', 'MT']);
    const plTotalGrossWeight = sumMeasurementsByUnitLabel(data.cargoDetail, 'gross_weight', ['KGS', 'KG', 'TON', 'MT']);
    const plTotalVolume = sumMeasurementsByUnitLabel(data.cargoDetail, 'volume', ['CBM', 'M3']);
    const plTotalFreightTon = sumMeasurementsByUnitLabel(data.cargoDetail, 'freight_ton', ['FT']);
    const hasPlSummary = Boolean(
        plTotalPackages || plTotalNetWeight || plTotalGrossWeight || plTotalVolume || plTotalFreightTon,
    );

    const update = <K extends keyof PackingListData>(key: K, value: PackingListData[K]) => {
        if (isReadOnly) return;
        setData((prev) => ({ ...prev, [key]: value }));
    };

    const updateDocDetail = (patch: Partial<PackingListData['documentDetail']>) => {
        if (isReadOnly) return;
        update('documentDetail', { ...data.documentDetail, ...patch });
    };

    const isFob = data.documentDetail.termOfShipment === 'FOB';

    const validate = (): boolean => {
        const next: Record<string, string> = {};

        if (!data.documentDetail.number.trim()) next.documentNumber = 'Document number is required.';
        if (!data.shipper.name.trim()) next.shipperName = 'Shipper name is required.';
        if (!data.consignee.name.trim()) next.consigneeName = 'Consignee name is required.';
        if (!pdf) next.pdf = 'PDF document is required.';
        if (!selectedCustomer?.id) next.general = 'Customer must be selected first.';
        if (!assignmentNoRef) next.general = 'Assignment Reference tidak ditemukan.';

        data.cargoDetail.forEach((item, index) => {
            const hasContent =
                Boolean(item.descriptionOfGoods.trim()) ||
                Boolean((item.quantityOfPackage || '').trim()) ||
                Boolean((item.quantityOfGoods || '').trim());
            if (!hasContent) return;
            if (!isBulkCargoItem(item) && !(item.marksNumber || '').trim()) {
                next[`marksNumber_${index}`] =
                    'Nomor Marking wajib diisi untuk barang non-bulk.';
            }
        });

        if (Object.keys(next).some((k) => k.startsWith('marksNumber_')) && !next.general) {
            next.general = 'Lengkapi Nomor Marking pada semua item non-bulk sebelum menyimpan.';
        }

        setErrors(next);
        return Object.keys(next).length === 0;
    };

    const detectChanges = (): string[] => {
        const changed: string[] = [];
        const warnings: Record<string, string> = {};

        if (refData) {
            if (
                (data.shipper.name && data.shipper.name !== refData.shipper?.name) ||
                (data.shipper.address && data.shipper.address !== refData.shipper?.address) ||
                (data.shipper.taxId && data.shipper.taxId !== refData.shipper?.taxId)
            ) {
                warnings.shipperChanged = `Data Shipper berbeda dari ${recommendationSource}.`;
                changed.push('Shipper');
            }

            if (
                (data.consignee.name && data.consignee.name !== refData.consignee?.name) ||
                (data.consignee.address && data.consignee.address !== refData.consignee?.address) ||
                (data.consignee.taxId && data.consignee.taxId !== refData.consignee?.taxId)
            ) {
                warnings.consigneeChanged = `Data Consignee berbeda dari ${recommendationSource}.`;
                changed.push('Consignee');
            }

            if (
                (data.transportDetail.portOfLoading && data.transportDetail.portOfLoading !== refData.transportDetail?.portOfLoading) ||
                (data.transportDetail.portOfDischarge && data.transportDetail.portOfDischarge !== refData.transportDetail?.portOfDischarge) ||
                (data.transportDetail.shippName && data.transportDetail.shippName !== refData.transportDetail?.shippName) ||
                (data.transportDetail.voyage && data.transportDetail.voyage !== refData.transportDetail?.voyage)
            ) {
                warnings.transportChanged = `Data Transport Detail berbeda dari ${recommendationSource}.`;
                changed.push('Transport Detail');
            }

            if (ciData) {
                if (
                    (data.documentDetail.shipmentContractNumber && data.documentDetail.shipmentContractNumber !== ciData.documentDetail?.shipmentContractNumber) ||
                    (data.documentDetail.termOfShipment && data.documentDetail.termOfShipment !== ciData.documentDetail?.termOfShipment) ||
                    (data.documentDetail.oceanFreight && data.documentDetail.oceanFreight !== ciData.documentDetail?.oceanFreight) ||
                    (data.documentDetail.insurance && data.documentDetail.insurance !== ciData.documentDetail?.insurance)
                ) {
                    warnings.documentDetailChanged = 'Document details differ from Commercial Invoice.';
                    changed.push('Document Detail');
                }

                ciData.cargoDetail?.forEach((ciItem, index) => {
                    const plItem = data.cargoDetail[index];
                    if (!plItem) return;
                    if (
                        (plItem.descriptionOfGoods && plItem.descriptionOfGoods !== ciItem.descriptionOfGoods) ||
                        (plItem.quantityOfGoods && plItem.quantityOfGoods !== ciItem.quantityOfGoods) ||
                        (plItem.quantityOfPackage && plItem.quantityOfPackage !== ciItem.quantityOfPackage) ||
                        (plItem.type && plItem.type !== ciItem.type) ||
                        (plItem.brand && plItem.brand !== ciItem.brand)
                    ) {
                        warnings[`cargoChanged_${index}`] =
                            `Item #${index + 1}: Cargo details differ from Commercial Invoice.`;
                        changed.push(`Cargo Detail — Item ke-${index + 1}`);
                    }
                });
            }
        }

        setChangeWarnings(warnings);
        return changed;
    };

    const executeSave = async () => {
        setShowChangedModal(false);
        setIsSaving(true);
        try {
            const formData = new FormData();
      if (assignmentNoRef) formData.append('assignment_no_ref', assignmentNoRef);
      formData.append('customer_id', String(selectedCustomer?.id));
      formData.append('document_type_id', '3');
      formData.append('document_data', JSON.stringify(data));
      const fName = pdf?.name ?? null;
      if (fName) formData.append('file_name', fName);
      const fPath = pdf?.url ?? null;
      if (fPath) formData.append('file_path', fPath);
      if (pdf?.file) formData.append('pdf', pdf.file);
      await axios.post('/submit-berkas/step', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });

            saveStepData('packingList', data, pdf);
            goNext();
        } catch (error: any) {
            console.error('Gagal menyimpan step Packing List:', error);
            setErrors((prev) => ({
                ...prev,
                general: error.response?.data?.message || 'Failed to save data to server. Please try again.',
            }));
        } finally {
            setIsSaving(false);
        }
    };

    const handleSaveContinue = async () => {
        if (isReadOnly) {
            goNext();
            return;
        }
        if (!validate()) return;

        const changed = detectChanges();
        if (changed.length > 0) {
            setChangedSections(changed);
            setShowChangedModal(true);
            return;
        }

        await executeSave();
    };

    const marksIssueIndices = new Set<number>();
    for (const key of Object.keys(errors)) {
        if (key.startsWith('marksNumber_')) {
            const idx = Number(key.slice('marksNumber_'.length));
            if (!Number.isNaN(idx)) marksIssueIndices.add(idx);
        }
    }

    return (
        <>
            {showChangedModal && (
                <ChangedDataModal
                    sections={changedSections}
                    sourceLabel={recommendationSource}
                    onClose={() => setShowChangedModal(false)}
                    onConfirm={executeSave}
                />
            )}

            <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                {errors.general && (
                    <div style={{ padding: '10px 14px', borderRadius: 8, background: '#FEE2E2', color: '#DC2626', fontSize: 13 }}>
                        {errors.general}
                    </div>
                )}

                {!isReadOnly && (
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8 }}>
                <button
                    type="button"
                    onClick={() => {
                        setData(hydratePlData(MOCK_PL_DATA));
                        setPdf(MOCK_PL_PDF);
                    }}
                    style={{
                        alignSelf: 'flex-start',
                        display: 'inline-flex',
                        alignItems: 'center',
                        gap: 6,
                        padding: '8px 14px',
                        borderRadius: 8,
                        border: '1px dashed #B7791F',
                        background: '#FFF8EC',
                        color: '#B7791F',
                        fontSize: 12,
                        fontWeight: 600,
                        cursor: 'pointer',
                    }}
                >
                    Isi Data Contoh (Kargo Box)
                </button>
                <button
                    type="button"
                    onClick={() => {
                        setData(hydratePlData(MOCK_PL_BULK_DATA));
                        setPdf(MOCK_PL_PDF);
                    }}
                    style={{
                        alignSelf: 'flex-start',
                        display: 'inline-flex',
                        alignItems: 'center',
                        gap: 6,
                        padding: '8px 14px',
                        borderRadius: 8,
                        border: '1px dashed #047857',
                        background: '#ECFDF5',
                        color: '#047857',
                        fontSize: 12,
                        fontWeight: 600,
                        cursor: 'pointer',
                    }}
                >
                    Isi Data Contoh (Bulk / Batu Bara)
                </button>
                </div>
                )}

                {/* Document Detail */}
                <FormSection title="Document Detail" icon={<FileText size={17} />}>
                    <FieldGroup>
                        <Field
                            label="Number"
                            value={data.documentDetail.number}
                            onChange={(v) => updateDocDetail({ number: v })}
                            error={errors.documentNumber}
                        />
                        <Field
                            label="Date"
                            type="date"
                            value={data.documentDetail.date}
                            onChange={(v) => updateDocDetail({ date: v })}
                        />
                        <Field
                            label="Shipment Contract Number"
                            value={data.documentDetail.shipmentContractNumber}
                            placeholder={ciData?.documentDetail?.shipmentContractNumber || 'Shipment Contract Number'}
                            onChange={(v) => updateDocDetail({ shipmentContractNumber: v })}
                        />
                    </FieldGroup>

                    <FieldGroup>
                        <div style={{ flex: 1, minWidth: 200 }}>
                            <label style={fieldLabelStyle}>Term of Shipment</label>
                            <select
                                value={data.documentDetail.termOfShipment}
                                onChange={(e) => updateDocDetail({ termOfShipment: e.target.value as TermOfShipment })}
                                style={currencySelectStyle}
                            >
                                <option value="FOB">FOB</option>
                                <option value="CNF">CNF</option>
                                <option value="CIF">CIF</option>
                            </select>
                        </div>
                    </FieldGroup>

                    {isFob && (
                        <FieldGroup>
                            <div style={{ flex: 1, minWidth: 200 }}>
                                <label style={fieldLabelStyle}>Ocean Freight Currency</label>
                                <select
                                    value={data.documentDetail.oceanFreightCurrency ?? ''}
                                    onChange={(e) => updateDocDetail({ oceanFreightCurrency: e.target.value })}
                                    style={currencySelectStyle}
                                >
                                    <option value="">Select Currency</option>
                                    {CURRENCIES.map((c) => (
                                        <option key={c} value={c}>{c}</option>
                                    ))}
                                </select>
                            </div>
                            <div
                                style={{
                                    flex: 1,
                                    minWidth: 200,
                                    opacity: data.documentDetail.oceanFreightCurrency ? 1 : 0.5,
                                }}
                            >
                                <Field
                                    label="Ocean Freight"
                                    value={data.documentDetail.oceanFreight ?? ''}
                                    onChange={(v) => updateDocDetail({ oceanFreight: v })}
                                    placeholder={ciData?.documentDetail?.oceanFreight || (data.documentDetail.oceanFreightCurrency ? '0.00' : 'Select currency first')}
                                    numeric
                                />
                            </div>

                            <div style={{ flex: 1, minWidth: 200 }}>
                                <label style={fieldLabelStyle}>Insurance Currency</label>
                                <select
                                    value={data.documentDetail.insuranceCurrency ?? ''}
                                    onChange={(e) => updateDocDetail({ insuranceCurrency: e.target.value })}
                                    style={currencySelectStyle}
                                >
                                    <option value="">Select Currency</option>
                                    {CURRENCIES.map((c) => (
                                        <option key={c} value={c}>{c}</option>
                                    ))}
                                </select>
                            </div>
                            <div
                                style={{
                                    flex: 1,
                                    minWidth: 200,
                                    opacity: data.documentDetail.insuranceCurrency ? 1 : 0.5,
                                }}
                            >
                                <Field
                                    label="Insurance"
                                    value={data.documentDetail.insurance ?? ''}
                                    onChange={(v) => updateDocDetail({ insurance: v })}
                                    placeholder={ciData?.documentDetail?.insurance || (data.documentDetail.insuranceCurrency ? '0.00' : 'Select currency first')}
                                    numeric
                                />
                            </div>
                        </FieldGroup>
                    )}

                    {changeWarnings.documentDetailChanged && (
                        <ChangeWarningAlert message={changeWarnings.documentDetailChanged} />
                    )}
                </FormSection>

                {/* Shipper */}
                <FormSection title="Shipper" icon={<Users size={17} />}>
                    <FieldGroup>
                        <Field
                            label="Name"
                            value={data.shipper.name}
                            placeholder={refData?.shipper?.name || 'Nama Shipper'}
                            onChange={(v) => update('shipper', { ...data.shipper, name: v })}
                            error={errors.shipperName}
                        />
                        <Field
                            label="Tax ID"
                            value={data.shipper.taxId}
                            placeholder={refData?.shipper?.taxId || 'Tax ID'}
                            onChange={(v) => update('shipper', { ...data.shipper, taxId: v })}
                        />
                    </FieldGroup>
                    <FieldGroup>
                        <Field
                            label="Address"
                            value={data.shipper.address}
                            placeholder={refData?.shipper?.address || 'Alamat Shipper'}
                            onChange={(v) => update('shipper', { ...data.shipper, address: v })}
                        />
                    </FieldGroup>
                    {changeWarnings.shipperChanged && <ChangeWarningAlert message={changeWarnings.shipperChanged} />}
                </FormSection>

                {/* Consignee */}
                <FormSection title="Consignee" icon={<Users size={17} />}>
                    <FieldGroup>
                        <Field
                            label="Name"
                            value={data.consignee.name}
                            placeholder={refData?.consignee?.name || 'Nama Consignee'}
                            onChange={(v) => update('consignee', { ...data.consignee, name: v })}
                            error={errors.consigneeName}
                        />
                        <Field
                            label="Tax ID"
                            value={data.consignee.taxId}
                            placeholder={refData?.consignee?.taxId || 'Tax ID'}
                            onChange={(v) => update('consignee', { ...data.consignee, taxId: v })}
                        />
                    </FieldGroup>
                    <FieldGroup>
                        <Field
                            label="Address"
                            value={data.consignee.address}
                            placeholder={refData?.consignee?.address || 'Alamat Consignee'}
                            onChange={(v) => update('consignee', { ...data.consignee, address: v })}
                        />
                    </FieldGroup>
                    {changeWarnings.consigneeChanged && <ChangeWarningAlert message={changeWarnings.consigneeChanged} />}
                </FormSection>

                {/* Transport Detail */}
                <FormSection title="Transport Detail" icon={<Ship size={17} />}>
                    <FieldGroup>
                        <Field
                            label="Port of Loading"
                            value={data.transportDetail.portOfLoading}
                            placeholder={refData?.transportDetail?.portOfLoading || 'Port of Loading'}
                            onChange={(v) => update('transportDetail', { ...data.transportDetail, portOfLoading: v })}
                        />
                        <Field
                            label="Port of Discharge"
                            value={data.transportDetail.portOfDischarge}
                            placeholder={refData?.transportDetail?.portOfDischarge || 'Port of Discharge'}
                            onChange={(v) => update('transportDetail', { ...data.transportDetail, portOfDischarge: v })}
                        />
                    </FieldGroup>
                    <FieldGroup>
                        <Field
                            label="Shipp Name"
                            value={data.transportDetail.shippName}
                            placeholder={refData?.transportDetail?.shippName || 'Shipp Name'}
                            onChange={(v) => update('transportDetail', { ...data.transportDetail, shippName: v })}
                        />
                        <Field
                            label="Voyage"
                            value={data.transportDetail.voyage}
                            placeholder={refData?.transportDetail?.voyage || 'Voyage'}
                            onChange={(v) => update('transportDetail', { ...data.transportDetail, voyage: v })}
                        />
                    </FieldGroup>
                    {changeWarnings.transportChanged && <ChangeWarningAlert message={changeWarnings.transportChanged} />}
                </FormSection>

                {/* Cargo Detail */}
                <CargoDetailList<PlCargoItem>
                    title="Cargo Detail"
                    readOnly={isReadOnly}
                    items={data.cargoDetail}
                    onChange={(items) => update('cargoDetail', items)}
                    createEmptyItem={createEmptyCargoItem}
                    onImportCsv={() => setShowCsvModal(true)}
                    issueIndices={marksIssueIndices}
                    summarySlot={
                        hasPlSummary ? (
                            <div
                                style={{
                                    display: 'flex',
                                    flexWrap: 'wrap',
                                    gap: 16,
                                    padding: '10px 14px',
                                    borderRadius: 8,
                                    background: '#F0F9FF',
                                    border: '1px solid #BAE6FD',
                                    fontSize: 12,
                                    color: '#0C4A6E',
                                }}
                            >
                                <span><strong>Total Packages:</strong> {plTotalPackages || '—'}</span>
                                <span><strong>Total Net Weight:</strong> {plTotalNetWeight || '—'}</span>
                                <span><strong>Total Gross Weight:</strong> {plTotalGrossWeight || '—'}</span>
                                <span><strong>Total Volume:</strong> {plTotalVolume || '—'}</span>
                                {plTotalFreightTon && <span><strong>Total Freight Ton:</strong> {plTotalFreightTon}</span>}
                            </div>
                        ) : undefined
                    }
                    renderItem={(item, index, updateItem) => {
                        const ciCargo = ciData?.cargoDetail?.[index];
                        const bolCargo = bolData?.cargoDetail?.[index];
                        const measurements = item.goodsQuantities ?? [];

                        const setMeasurements = (nextList: GoodsQuantityItem[]) => {
                            const synced = syncPlLegacyMirrors({
                                ...item,
                                goodsQuantities: nextList,
                            });
                            updateItem({
                                goodsQuantities: synced.goodsQuantities,
                                quantityOfGoods: synced.quantityOfGoods,
                                goodsUnitMeasurement: synced.goodsUnitMeasurement,
                                netWeight: synced.netWeight,
                                grossWeight: synced.grossWeight,
                                volumeDimension: synced.volumeDimension,
                            });
                        };

                        return (
                            <>
                                <FieldGroup>
                                    <Field
                                        label="Description of Goods"
                                        value={item.descriptionOfGoods}
                                        readOnly={isReadOnly}
                                        placeholder={ciCargo?.descriptionOfGoods || bolCargo?.descriptionOfGoods || 'Description of Goods'}
                                        onChange={(v) => updateItem({ descriptionOfGoods: v })}
                                    />
                                    <Field
                                        label="Type"
                                        value={item.type}
                                        readOnly={isReadOnly}
                                        placeholder={ciCargo?.type || 'Type'}
                                        onChange={(v) => updateItem({ type: v })}
                                    />
                                    <Field
                                        label="Brand"
                                        value={item.brand}
                                        readOnly={isReadOnly}
                                        placeholder={ciCargo?.brand || 'Brand'}
                                        onChange={(v) => updateItem({ brand: v })}
                                    />
                                </FieldGroup>

                                <FieldGroup>
                                    <Field
                                        label="Quantity of Package"
                                        value={item.quantityOfPackage}
                                        readOnly={isReadOnly}
                                        placeholder={ciCargo?.quantityOfPackage || bolCargo?.packages || '0'}
                                        onChange={(v) => updateItem({ quantityOfPackage: v })}
                                        numeric
                                    />
                                    <div style={{ flex: 1, minWidth: 200 }}>
                                        <label style={fieldLabelStyle}>Package Unit Measurement</label>
                                        <select
                                            value={item.packageUnitMeasurement}
                                            disabled={isReadOnly}
                                            onChange={(e) => updateItem({ packageUnitMeasurement: e.target.value })}
                                            style={{
                                                ...currencySelectStyle,
                                                background: isReadOnly ? '#F8FAFB' : '#fff',
                                                color: isReadOnly ? '#4B5563' : '#06283A',
                                                cursor: isReadOnly ? 'default' : 'pointer',
                                            }}
                                        >
                                            <option value="">Select Unit</option>
                                            {PACKAGE_UNITS.map((u) => (
                                                <option key={u} value={u}>{u}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <Field
                                        label="Package Type (Optional)"
                                        value={item.packageType ?? ''}
                                        readOnly={isReadOnly}
                                        placeholder="e.g. Wooden box, Framework"
                                        onChange={(v) => updateItem({ packageType: v })}
                                    />
                                </FieldGroup>

                                <FieldGroup>
                                    <Field
                                        label={isBulkCargoItem(item) ? 'Marks Number (Opsional untuk Bulk)' : 'Marks Number *'}
                                        value={item.marksNumber ?? ''}
                                        readOnly={isReadOnly}
                                        placeholder={isBulkCargoItem(item) ? 'Opsional untuk kargo curah' : 'Contoh: MK-001 / CASE-01'}
                                        error={errors[`marksNumber_${index}`]}
                                        onChange={(v) => updateItem({ marksNumber: v })}
                                    />
                                    <Field
                                        label="Remark (Optional)"
                                        value={item.remark ?? ''}
                                        readOnly={isReadOnly}
                                        onChange={(v) => updateItem({ remark: v })}
                                    />
                                </FieldGroup>

                                <GoodsQuantitiesTable
                                    entries={measurements}
                                    readOnly={isReadOnly}
                                    onChange={setMeasurements}
                                />

                                {changeWarnings[`cargoChanged_${index}`] && (
                                    <ChangeWarningAlert message={changeWarnings[`cargoChanged_${index}`]} />
                                )}
                            </>
                        );
                    }}
                />

                <PdfUploadCard file={pdf} readOnly={isReadOnly} onFileSelect={setPdf} onRemove={() => setPdf(null)} error={errors.pdf} />

                <StepNavigation onBack={goBack} onSaveContinue={handleSaveContinue} isSaving={isSaving} readOnly={isReadOnly} />
            </div>

            <CargoCsvImportModal
                open={showCsvModal}
                docType="packingList"
                existingItemCount={data.cargoDetail.length}
                siblingRefs={[
                    ...(bolData?.cargoDetail?.length
                        ? [{ label: 'Bill of Lading', count: bolData.cargoDetail.length }]
                        : []),
                    ...(ciData?.cargoDetail?.length
                        ? [{ label: 'Commercial Invoice', count: ciData.cargoDetail.length }]
                        : []),
                ]}
                onClose={() => setShowCsvModal(false)}
                onConfirm={handleCsvConfirm}
            />
        </>
    );
}