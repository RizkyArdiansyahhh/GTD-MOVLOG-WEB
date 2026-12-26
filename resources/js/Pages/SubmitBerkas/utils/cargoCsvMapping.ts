import type {
  BolCargoItem,
  CiCargoItem,
  CooCargoItem,
  GoodsQuantityItem,
  InsuranceCargoItem,
  PlCargoItem,
} from '../types/SubmitBerkas';
import {
  formatCleanNumber,
  parseLocalizedNumber,
  type CanonicalCsvField,
  type ParsedCsvResult,
} from './cargoCsvParser';

export type ImportDocumentType =
  | 'billOfLading'
  | 'commercialInvoice'
  | 'packingList'
  | 'certificateOfOrigin'
  | 'insurance';

export type ImportMode = 'replace' | 'append';

export type FieldClassification = 'direct' | 'transform' | 'optional' | 'info' | 'na';

/** Exact dropdown options used across the existing SubmitBerkas forms. */
export const WEBSITE_PACKAGE_UNITS = [
  'Unit',
  'Pcs',
  'Box',
  'Pallet',
  'MT',
  'Ton',
  'KG',
  'CBM',
  'M3',
  'Liter',
  'Bulk',
] as const;

export interface MeasurementTypeDefinition {
  key: string;
  description: string;
  defaultUnits: string[];
  csvFields: CanonicalCsvField[];
}

/**
 * Extensible measurement type registry.
 * Add new standard measurement descriptions here (e.g. Diameter, Area, Temperature)
 * without any database migration.
 */
export const MEASUREMENT_TYPE_REGISTRY: MeasurementTypeDefinition[] = [
  { key: 'length', description: 'Length', defaultUnits: ['CM', 'MM', 'M'], csvFields: ['lengthCm'] },
  { key: 'width', description: 'Width', defaultUnits: ['CM', 'MM', 'M'], csvFields: ['widthCm'] },
  { key: 'height', description: 'Height', defaultUnits: ['CM', 'MM', 'M'], csvFields: ['heightCm'] },
  { key: 'volume', description: 'Volume', defaultUnits: ['CBM', 'M3'], csvFields: ['volumeCbm'] },
  { key: 'net_weight', description: 'Net Weight', defaultUnits: ['KGS', 'KG', 'TON', 'MT'], csvFields: ['netWeightKg'] },
  { key: 'gross_weight', description: 'Gross Weight', defaultUnits: ['KGS', 'KG', 'TON', 'MT'], csvFields: ['grossWeightKg', 'grossWeightTon'] },
  { key: 'freight_ton', description: 'Freight Ton', defaultUnits: ['FT'], csvFields: ['freightTon'] },
];

export const WEBSITE_GOODS_UNITS = [
  'CM',
  'MM',
  'M',
  'CBM',
  'M3',
  'KGS',
  'KG',
  'TON',
  'MT',
  'FT',
  'Unit',
  'Pcs',
  'Box',
  'Pallet',
  'Liter',
] as const;

/** Units compatible with backend config/packing_list.php (bulk_units / unit_aliases / count units). */
const TRACKABLE_GOODS_UNIT_KEYS = new Set([
  'KGS',
  'KG',
  'TON',
  'TONS',
  'MT',
  'METRIC TON',
  'METRIC TONS',
  'CBM',
  'M3',
  'LITER',
  'L',
  'UNIT',
  'UNITS',
  'PCS',
  'PC',
]);

export function isTrackableGoodsUnit(unit: string): boolean {
  const normalized = unit.trim().toUpperCase();
  return normalized !== '' && TRACKABLE_GOODS_UNIT_KEYS.has(normalized);
}

export interface CustomColumnMapping {
  description: string;
  unit: string;
}

export interface CanonicalFieldMeta {
  key: CanonicalCsvField;
  label: string;
  numeric?: boolean;
  unit?: string;
}

export const CANONICAL_FIELD_META: Record<CanonicalCsvField, CanonicalFieldMeta> = {
  serialNo: { key: 'serialNo', label: 'Serial No. (序号)' },
  marksNumber: { key: 'marksNumber', label: 'Marks Number (箱件号)' },
  chineseDescription: { key: 'chineseDescription', label: 'Chinese Description (中文品名)' },
  englishDescription: { key: 'englishDescription', label: 'English Description (英文品名)' },
  packageQuantity: { key: 'packageQuantity', label: 'Package Quantity (包装数量)', numeric: true },
  packageType: { key: 'packageType', label: 'Package Type (包装种类)' },
  lengthCm: { key: 'lengthCm', label: 'Length (CM)', numeric: true, unit: 'CM' },
  widthCm: { key: 'widthCm', label: 'Width (CM)', numeric: true, unit: 'CM' },
  heightCm: { key: 'heightCm', label: 'Height (CM)', numeric: true, unit: 'CM' },
  volumeCbm: { key: 'volumeCbm', label: 'Volume (CBM)', numeric: true, unit: 'CBM' },
  netWeightKg: { key: 'netWeightKg', label: 'Net Weight (KG)', numeric: true, unit: 'KG' },
  grossWeightKg: { key: 'grossWeightKg', label: 'Gross Weight (KG)', numeric: true, unit: 'KG' },
  grossWeightTon: { key: 'grossWeightTon', label: 'Gross Weight (TON — verify only)', numeric: true, unit: 'TON' },
  freightTon: { key: 'freightTon', label: 'Freight Ton / FT (verify only)', numeric: true, unit: 'FT' },
  remark: { key: 'remark', label: 'Remark (备注)' },
};

export type GoodsQuantitySource =
  | ''
  | 'grossWeightKg'
  | 'netWeightKg'
  | 'grossWeightTon'
  | 'volumeCbm';

export interface GoodsQuantitySourceOption {
  value: GoodsQuantitySource;
  label: string;
  measurementType: string;
  unit: string;
}

/**
 * Operational BULK measurement columns from the CSV that can be flagged as
 * Primary (Tracking) for backend checkpoint tracking (config/packing_list.php).
 * Note: CM and FT remain stored inside goodsQuantities[], but are excluded
 * from Primary (Tracking) because config/packing_list.php does not treat them as BULK.
 */
export const PACKING_LIST_GOODS_QUANTITY_OPTIONS: GoodsQuantitySourceOption[] = [
  { value: '', label: 'None (fallback to Quantity of Package)', measurementType: '', unit: '' },
  { value: 'grossWeightKg', label: 'Gross Weight — KGS', measurementType: 'gross_weight', unit: 'KGS' },
  { value: 'netWeightKg', label: 'Net Weight — KGS', measurementType: 'net_weight', unit: 'KGS' },
  { value: 'grossWeightTon', label: 'Gross Weight — TON', measurementType: 'gross_weight', unit: 'TON' },
  { value: 'volumeCbm', label: 'Volume — CBM', measurementType: 'volume', unit: 'CBM' },
];

export function resolveGoodsQuantityAndUnit(
  row: PreviewCargoRow,
  source: GoodsQuantitySource,
): { quantityOfGoods: string; goodsUnitMeasurement: string } {
  switch (source) {
    case 'grossWeightKg':
      return { quantityOfGoods: row.grossWeightKg, goodsUnitMeasurement: row.grossWeightKg ? 'KGS' : '' };
    case 'netWeightKg':
      return { quantityOfGoods: row.netWeightKg, goodsUnitMeasurement: row.netWeightKg ? 'KGS' : '' };
    case 'grossWeightTon':
      return { quantityOfGoods: row.grossWeightTon, goodsUnitMeasurement: row.grossWeightTon ? 'TON' : '' };
    case 'volumeCbm':
      return { quantityOfGoods: row.volumeCbm, goodsUnitMeasurement: row.volumeCbm ? 'CBM' : '' };
    default:
      return { quantityOfGoods: '', goodsUnitMeasurement: '' };
  }
}

export interface DocumentImportConfig {
  docType: ImportDocumentType;
  label: string;
  /** Fields allowed to be mapped & imported into this document's data. */
  fieldClassification: Record<CanonicalCsvField, FieldClassification>;
  /** Human-readable mapping destination label for UI. */
  destinationLabel: Partial<Record<CanonicalCsvField, string>>;
  /** Fields the user must still fill manually after importing. */
  manualOnlyFields: string[];
  /** Whether the modal should offer an optional default Package Unit Measurement dropdown. */
  supportsDefaultPackageUnit: boolean;
  /** Whether the modal should offer a selector to populate Quantity of Goods & Goods Unit from a measurement column. */
  supportsGoodsQuantitySource: boolean;
  /** Whether the document aggregates imported rows into document-level totals. */
  populatesDocumentTotals: boolean;
}

export const DOCUMENT_IMPORT_CONFIGS: Record<ImportDocumentType, DocumentImportConfig> = {
  billOfLading: {
    docType: 'billOfLading',
    label: 'Bill of Lading',
    fieldClassification: {
      serialNo: 'na',
      marksNumber: 'optional',
      chineseDescription: 'transform',
      englishDescription: 'transform',
      packageQuantity: 'transform',
      packageType: 'na',
      lengthCm: 'na',
      widthCm: 'na',
      heightCm: 'na',
      volumeCbm: 'transform',
      netWeightKg: 'na',
      grossWeightKg: 'transform',
      grossWeightTon: 'info',
      freightTon: 'info',
      remark: 'na',
    },
    destinationLabel: {
      marksNumber: 'Marks Number',
      englishDescription: 'Description of Goods (EN priority)',
      chineseDescription: 'Description of Goods (ZH fallback)',
      packageQuantity: 'Packages (auto-sums Total Packages)',
      volumeCbm: 'Volume (auto-sums Total Volume)',
      grossWeightKg: 'Gross Weight (auto-sums Total GW)',
      grossWeightTon: 'Cross-check only (GW KG ÷ 1000)',
      freightTon: 'Preview reference only',
    },
    manualOnlyFields: ['HS Code POL'],
    supportsDefaultPackageUnit: false,
    supportsGoodsQuantitySource: false,
    populatesDocumentTotals: true,
  },
  commercialInvoice: {
    docType: 'commercialInvoice',
    label: 'Commercial Invoice',
    fieldClassification: {
      serialNo: 'na',
      marksNumber: 'na',
      chineseDescription: 'transform',
      englishDescription: 'transform',
      packageQuantity: 'transform',
      packageType: 'na',
      lengthCm: 'transform',
      widthCm: 'transform',
      heightCm: 'transform',
      volumeCbm: 'transform',
      netWeightKg: 'transform',
      grossWeightKg: 'transform',
      grossWeightTon: 'transform',
      freightTon: 'transform',
      remark: 'na',
    },
    destinationLabel: {
      englishDescription: 'Description of Goods (EN priority)',
      chineseDescription: 'Description of Goods (ZH fallback)',
      packageQuantity: 'Quantity of Package (auto-sums Total Packages)',
      lengthCm: 'goodsQuantities[] — Length (CM)',
      widthCm: 'goodsQuantities[] — Width (CM)',
      heightCm: 'goodsQuantities[] — Height (CM)',
      volumeCbm: 'goodsQuantities[] — Volume (CBM)',
      netWeightKg: 'goodsQuantities[] — Net Weight (KGS)',
      grossWeightKg: 'goodsQuantities[] — Gross Weight (KGS)',
      grossWeightTon: 'goodsQuantities[] — Gross Weight (TON)',
      freightTon: 'goodsQuantities[] — Freight Ton (FT)',
    },
    manualOnlyFields: [
      'Package Unit Measurement (optional default in modal)',
      'Currency',
      'Price of Goods',
      'Type',
      'Brand',
      'HS Code POL',
      'HS Code POD',
    ],
    supportsDefaultPackageUnit: true,
    supportsGoodsQuantitySource: true,
    populatesDocumentTotals: true,
  },
  packingList: {
    docType: 'packingList',
    label: 'Packing List',
    fieldClassification: {
      serialNo: 'na',
      marksNumber: 'optional',
      chineseDescription: 'transform',
      englishDescription: 'transform',
      packageQuantity: 'transform',
      packageType: 'optional',
      lengthCm: 'optional',
      widthCm: 'optional',
      heightCm: 'optional',
      volumeCbm: 'transform',
      netWeightKg: 'transform',
      grossWeightKg: 'transform',
      grossWeightTon: 'info',
      freightTon: 'info',
      remark: 'optional',
    },
    destinationLabel: {
      marksNumber: 'Marks Number',
      englishDescription: 'Description of Goods (EN priority)',
      chineseDescription: 'Description of Goods (ZH fallback)',
      packageQuantity: 'Quantity of Package',
      packageType: 'Package Type (separate from Package Unit)',
      lengthCm: 'goodsQuantities[] — Length (CM)',
      widthCm: 'goodsQuantities[] — Width (CM)',
      heightCm: 'goodsQuantities[] — Height (CM)',
      volumeCbm: 'goodsQuantities[] — Volume (CBM)',
      netWeightKg: 'goodsQuantities[] — Net Weight (KGS)',
      grossWeightKg: 'goodsQuantities[] — Gross Weight (KGS)',
      grossWeightTon: 'goodsQuantities[] — Gross Weight (TON)',
      freightTon: 'goodsQuantities[] — Freight Ton (FT)',
      remark: 'Remark',
    },
    manualOnlyFields: [
      'Package Unit Measurement (optional default in modal)',
      'Type',
      'Brand',
    ],
    supportsDefaultPackageUnit: true,
    supportsGoodsQuantitySource: true,
    populatesDocumentTotals: false,
  },
  certificateOfOrigin: {
    docType: 'certificateOfOrigin',
    label: 'Certificate of Origin (COO)',
    fieldClassification: {
      serialNo: 'na',
      marksNumber: 'optional',
      chineseDescription: 'transform',
      englishDescription: 'transform',
      packageQuantity: 'transform',
      packageType: 'optional',
      lengthCm: 'na',
      widthCm: 'na',
      heightCm: 'na',
      volumeCbm: 'transform',
      netWeightKg: 'transform',
      grossWeightKg: 'transform',
      grossWeightTon: 'info',
      freightTon: 'info',
      remark: 'na',
    },
    destinationLabel: {
      marksNumber: 'Marks Number',
      englishDescription: 'Description of Goods (EN priority)',
      chineseDescription: 'Description of Goods (ZH fallback)',
      packageQuantity: 'Quantity of Package',
      packageType: 'Package Type (separate from Package Unit)',
      volumeCbm: 'Volume (CBM)',
      netWeightKg: 'Net Weight (KG)',
      grossWeightKg: 'Gross Weight (KG)',
      grossWeightTon: 'Cross-check only (GW KG ÷ 1000)',
      freightTon: 'Preview reference only',
    },
    manualOnlyFields: ['Package Unit Measurement (optional default in modal)', 'Type', 'HS Code POL'],
    supportsDefaultPackageUnit: true,
    supportsGoodsQuantitySource: false,
    populatesDocumentTotals: false,
  },
  insurance: {
    docType: 'insurance',
    label: 'Insurance',
    fieldClassification: {
      serialNo: 'na',
      marksNumber: 'info',
      chineseDescription: 'transform',
      englishDescription: 'transform',
      packageQuantity: 'transform',
      packageType: 'na',
      lengthCm: 'na',
      widthCm: 'na',
      heightCm: 'na',
      volumeCbm: 'transform',
      netWeightKg: 'na',
      grossWeightKg: 'transform',
      grossWeightTon: 'info',
      freightTon: 'info',
      remark: 'na',
    },
    destinationLabel: {
      marksNumber: 'Duplicate check only',
      englishDescription: 'Description of Goods (EN priority)',
      chineseDescription: 'Description of Goods (ZH fallback)',
      packageQuantity: 'Sums into Total Packages',
      volumeCbm: 'Sums into Total Volume (m³)',
      grossWeightKg: 'Sums into Total Gross Weight (kg)',
      grossWeightTon: 'Cross-check only (GW KG ÷ 1000)',
      freightTon: 'Preview reference only',
    },
    manualOnlyFields: ['HS Code POL', 'Amount Insured'],
    supportsDefaultPackageUnit: true,
    supportsGoodsQuantitySource: false,
    populatesDocumentTotals: true,
  },
};

export interface ImportOptions {
  /** Mapping from CSV column index to CanonicalCsvField (or null = unmapped). */
  columnMap: Record<number, CanonicalCsvField | null>;
  /** Optional custom measurement mappings for unmapped numeric columns (Packing List). */
  customColumnMap?: Record<number, CustomColumnMapping>;
  /** Optional default packageUnitMeasurement (must be from WEBSITE_PACKAGE_UNITS or ''). */
  defaultPackageUnit: string;
}

export interface RowIssue {
  severity: 'error' | 'warning';
  field: string;
  message: string;
}

export interface PreviewCargoRow {
  rowIndex: number;
  sourceRowNumber: number;
  serialNo: string;
  marksNumber: string;
  descriptionOfGoods: string;
  descriptionSource: 'en' | 'zh' | 'empty';
  chineseDescription: string;
  englishDescription: string;
  rawPackageQty: string;
  packageQuantity: string;
  packageQuantityNum: number | null;
  packageType: string;
  rawLength: string;
  lengthCm: string;
  lengthCmNum: number | null;
  rawWidth: string;
  widthCm: string;
  widthCmNum: number | null;
  rawHeight: string;
  heightCm: string;
  heightCmNum: number | null;
  rawVolume: string;
  volumeCbm: string;
  volumeCbmNum: number | null;
  rawNetWeight: string;
  netWeightKg: string;
  netWeightKgNum: number | null;
  rawGrossWeight: string;
  grossWeightKg: string;
  grossWeightKgNum: number | null;
  grossWeightTon: string;
  grossWeightTonNum: number | null;
  freightTon: string;
  freightTonNum: number | null;
  customMeasurements: GoodsQuantityItem[];
  remark: string;
  issues: RowIssue[];
  hasError: boolean;
  hasWarning: boolean;
}

export interface ImportTotals {
  packages: number;
  netWeightKg: number;
  grossWeightKg: number;
  grossWeightTon: number;
  volumeCbm: number;
  freightTon: number;
}

export interface SummaryComparisonItem {
  field: CanonicalCsvField;
  label: string;
  csvSummaryValue: string;
  computedValue: string;
  matches: boolean;
  note?: string;
}

export interface SiblingReferenceInfo {
  label: string;
  count: number;
}

export interface BuildPreviewResult {
  rows: PreviewCargoRow[];
  totalRows: number;
  validCount: number;
  errorCount: number;
  warningRowCount: number;
  duplicateMarks: string[];
  unmappedColumns: { index: number; label: string; nonEmptyCount: number }[];
  totals: ImportTotals;
  summaryComparisons: SummaryComparisonItem[];
  globalWarnings: string[];
}

export function createDefaultColumnMap(
  parsed: ParsedCsvResult,
  docType: ImportDocumentType,
): Record<number, CanonicalCsvField | null> {
  const cfg = DOCUMENT_IMPORT_CONFIGS[docType];
  const map: Record<number, CanonicalCsvField | null> = {};

  for (const col of parsed.columns) {
    if (col.detectedField && cfg.fieldClassification[col.detectedField] !== 'na') {
      map[col.index] = col.detectedField;
    } else if (col.detectedField === 'serialNo') {
      map[col.index] = 'serialNo';
    } else {
      map[col.index] = null;
    }
  }
  return map;
}

function makeItemId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `csv-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
}

export function buildImportPreview(
  parsed: ParsedCsvResult,
  docType: ImportDocumentType,
  options: ImportOptions,
  siblingRefs: SiblingReferenceInfo[] = [],
): BuildPreviewResult {
  const cfg = DOCUMENT_IMPORT_CONFIGS[docType];

  // Invert columnMap: CanonicalCsvField -> column index
  const fieldToCol: Partial<Record<CanonicalCsvField, number>> = {};
  for (const [colIdxStr, field] of Object.entries(options.columnMap)) {
    if (field) {
      fieldToCol[field] = Number(colIdxStr);
    }
  }

  const getCell = (cells: string[], field: CanonicalCsvField): string => {
    const idx = fieldToCol[field];
    if (idx === undefined) return '';
    return (cells[idx] ?? '').trim();
  };

  const isFieldRelevant = (field: CanonicalCsvField): boolean => {
    const cls = cfg.fieldClassification[field];
    return cls === 'direct' || cls === 'transform' || cls === 'optional';
  };

  const parseNumericField = (
    raw: string,
    field: CanonicalCsvField,
    label: string,
    issues: RowIssue[],
    checkPositiveOnly: boolean,
  ): { str: string; num: number | null } => {
    const res = parseLocalizedNumber(raw, parsed.decimalSeparator);
    if (!res.ok) {
      if (isFieldRelevant(field) || field === 'grossWeightTon' || field === 'freightTon') {
        issues.push({
          severity: isFieldRelevant(field) ? 'error' : 'warning',
          field: label,
          message: `${label} could not be read ("${raw}").`,
        });
      }
      return { str: '', num: null };
    }
    if (res.empty || res.value === null) {
      return { str: '', num: null };
    }
    if (res.value < 0) {
      issues.push({
        severity: isFieldRelevant(field) ? 'error' : 'warning',
        field: label,
        message: `${label} cannot be less than zero.`,
      });
    } else if (checkPositiveOnly && res.value === 0 && isFieldRelevant(field)) {
      issues.push({
        severity: 'warning',
        field: label,
        message: `${label} is zero.`,
      });
    }
    return { str: res.normalized, num: res.value };
  };

  const marksCounter = new Map<string, number>();
  const rows: PreviewCargoRow[] = [];

  parsed.dataRows.forEach((srcRow, rowIndex) => {
    const issues: RowIssue[] = [];
    const serialNo = getCell(srcRow.cells, 'serialNo');
    const marksNumber = getCell(srcRow.cells, 'marksNumber');
    const chineseDescription = getCell(srcRow.cells, 'chineseDescription');
    const englishDescription = getCell(srcRow.cells, 'englishDescription');
    const packageType = getCell(srcRow.cells, 'packageType');
    const remark = getCell(srcRow.cells, 'remark');

    // Decision 2: English first, Chinese fallback. Never combine.
    let descriptionOfGoods = '';
    let descriptionSource: 'en' | 'zh' | 'empty' = 'empty';
    if (englishDescription) {
      descriptionOfGoods = englishDescription;
      descriptionSource = 'en';
    } else if (chineseDescription) {
      descriptionOfGoods = chineseDescription;
      descriptionSource = 'zh';
      issues.push({
        severity: 'warning',
        field: 'Description',
        message: 'Used Chinese name (English name was blank).',
      });
    } else {
      issues.push({
        severity: 'error',
        field: 'Description',
        message: 'Description is missing.',
      });
    }

    if (marksNumber) {
      marksCounter.set(marksNumber, (marksCounter.get(marksNumber) ?? 0) + 1);
    }

    const rawPackageQty = getCell(srcRow.cells, 'packageQuantity');
    const pkgQty = parseNumericField(rawPackageQty, 'packageQuantity', 'Package Quantity', issues, true);

    const rawLength = getCell(srcRow.cells, 'lengthCm');
    const lenCm = parseNumericField(rawLength, 'lengthCm', 'Length (CM)', issues, true);

    const rawWidth = getCell(srcRow.cells, 'widthCm');
    const widCm = parseNumericField(rawWidth, 'widthCm', 'Width (CM)', issues, true);

    const rawHeight = getCell(srcRow.cells, 'heightCm');
    const hgtCm = parseNumericField(rawHeight, 'heightCm', 'Height (CM)', issues, true);

    const rawVolume = getCell(srcRow.cells, 'volumeCbm');
    const volCbm = parseNumericField(rawVolume, 'volumeCbm', 'Volume (CBM)', issues, false);

    const rawNetWeight = getCell(srcRow.cells, 'netWeightKg');
    const nwKg = parseNumericField(rawNetWeight, 'netWeightKg', 'Net Weight (KG)', issues, false);

    const rawGrossWeight = getCell(srcRow.cells, 'grossWeightKg');
    const gwKg = parseNumericField(rawGrossWeight, 'grossWeightKg', 'Gross Weight (KG)', issues, false);

    const rawGwTon = getCell(srcRow.cells, 'grossWeightTon');
    const gwTon = parseNumericField(rawGwTon, 'grossWeightTon', 'Gross Weight (TON)', issues, false);

    const rawFt = getCell(srcRow.cells, 'freightTon');
    const ft = parseNumericField(rawFt, 'freightTon', 'Freight Ton (FT)', issues, false);

    // Optional custom measurement columns mapped by the user (extensibility without code changes)
    const customMeasurements: GoodsQuantityItem[] = [];
    if (options.customColumnMap && cfg.supportsGoodsQuantitySource) {
      for (const [colIdxStr, customDef] of Object.entries(options.customColumnMap)) {
        const desc = customDef.description.trim();
        const unit = customDef.unit.trim().toUpperCase();
        if (!desc) continue;
        const rawCustom = (srcRow.cells[Number(colIdxStr)] ?? '').trim();
        if (!rawCustom) continue;
        const parsedCustom = parseLocalizedNumber(rawCustom, parsed.decimalSeparator);
        if (!parsedCustom.ok) {
          issues.push({
            severity: 'error',
            field: desc,
            message: `${desc} could not be read ("${rawCustom}").`,
          });
          continue;
        }
        if (parsedCustom.value !== null && parsedCustom.value < 0) {
          issues.push({
            severity: 'error',
            field: desc,
            message: `${desc} cannot be less than zero.`,
          });
        }
        if (!parsedCustom.empty) {
          customMeasurements.push({
            id: makeItemId(),
            measurementType: 'custom',
            measurementDescription: desc,
            quantityOfGoods: parsedCustom.normalized,
            goodsUnitMeasurement: unit,
          });
        }
      }
    }

    // Cross-checks (warnings only)
    if (
      nwKg.num !== null &&
      gwKg.num !== null &&
      nwKg.num > gwKg.num + 0.001 &&
      (isFieldRelevant('netWeightKg') || isFieldRelevant('grossWeightKg'))
    ) {
      issues.push({
        severity: 'warning',
        field: 'Weight',
        message: 'Net weight is heavier than gross weight.',
      });
    }

    if (gwKg.num !== null && gwTon.num !== null && Math.abs(gwKg.num / 1000 - gwTon.num) > 0.05) {
      issues.push({
        severity: 'warning',
        field: 'Gross Weight',
        message: 'Gross weight in KGS and TON do not match.',
      });
    }

    if (
      lenCm.num !== null &&
      widCm.num !== null &&
      hgtCm.num !== null &&
      volCbm.num !== null &&
      lenCm.num > 0 &&
      widCm.num > 0 &&
      hgtCm.num > 0
    ) {
      const calcVol = (lenCm.num * widCm.num * hgtCm.num) / 1_000_000;
      if (Math.abs(calcVol - volCbm.num) > 0.1) {
        issues.push({
          severity: 'warning',
          field: 'Volume',
          message: 'Volume does not match dimensions.',
        });
      }
    }

    // Warn on missing optional fields relevant to the target doc
    if (isFieldRelevant('packageQuantity') && pkgQty.num === null) {
      issues.push({
        severity: 'warning',
        field: 'Packages',
        message: 'Package count is blank.',
      });
    }
    if (isFieldRelevant('grossWeightKg') && gwKg.num === null) {
      issues.push({
        severity: 'warning',
        field: 'Gross Weight',
        message: 'Gross weight is blank.',
      });
    }
    if (isFieldRelevant('volumeCbm') && volCbm.num === null) {
      issues.push({
        severity: 'warning',
        field: 'Volume',
        message: 'Volume is blank.',
      });
    }

    rows.push({
      rowIndex,
      sourceRowNumber: srcRow.sourceRowNumber,
      serialNo,
      marksNumber,
      descriptionOfGoods,
      descriptionSource,
      chineseDescription,
      englishDescription,
      rawPackageQty,
      packageQuantity: pkgQty.str,
      packageQuantityNum: pkgQty.num,
      packageType,
      rawLength,
      lengthCm: lenCm.str,
      lengthCmNum: lenCm.num,
      rawWidth,
      widthCm: widCm.str,
      widthCmNum: widCm.num,
      rawHeight,
      heightCm: hgtCm.str,
      heightCmNum: hgtCm.num,
      rawVolume,
      volumeCbm: volCbm.str,
      volumeCbmNum: volCbm.num,
      rawNetWeight,
      netWeightKg: nwKg.str,
      netWeightKgNum: nwKg.num,
      rawGrossWeight,
      grossWeightKg: gwKg.str,
      grossWeightKgNum: gwKg.num,
      grossWeightTon: gwTon.str,
      grossWeightTonNum: gwTon.num,
      freightTon: ft.str,
      freightTonNum: ft.num,
      customMeasurements,
      remark,
      issues,
      hasError: issues.some((i) => i.severity === 'error'),
      hasWarning: issues.some((i) => i.severity === 'warning'),
    });
  });

  // Duplicate marks warnings
  const duplicateMarks = Array.from(marksCounter.entries())
    .filter(([, count]) => count > 1)
    .map(([mark]) => mark);

  if (duplicateMarks.length > 0) {
    const dupSet = new Set(duplicateMarks);
    for (const row of rows) {
      if (dupSet.has(row.marksNumber)) {
        row.issues.push({
          severity: 'warning',
          field: 'Marks Number',
          message: `Duplicate marks number ("${row.marksNumber}").`,
        });
        row.hasWarning = true;
      }
    }
  }

  // Compute totals across valid (non-error) rows
  const validRows = rows.filter((r) => !r.hasError);
  const totals: ImportTotals = {
    packages: round3(validRows.reduce((s, r) => s + (r.packageQuantityNum ?? 0), 0)),
    netWeightKg: round3(validRows.reduce((s, r) => s + (r.netWeightKgNum ?? 0), 0)),
    grossWeightKg: round3(validRows.reduce((s, r) => s + (r.grossWeightKgNum ?? 0), 0)),
    grossWeightTon: round3(validRows.reduce((s, r) => s + (r.grossWeightTonNum ?? 0), 0)),
    volumeCbm: round3(validRows.reduce((s, r) => s + (r.volumeCbmNum ?? 0), 0)),
    freightTon: round3(validRows.reduce((s, r) => s + (r.freightTonNum ?? 0), 0)),
  };

  // Cross-check against detected CSV summary row (if present)
  const summaryComparisons: SummaryComparisonItem[] = [];
  if (parsed.summaryRow) {
    const checks: { field: CanonicalCsvField; label: string; computed: number; tol: number; note?: string }[] = [
      { field: 'packageQuantity', label: 'Total Packages', computed: totals.packages, tol: 0.01 },
      { field: 'volumeCbm', label: 'Total Volume (CBM)', computed: totals.volumeCbm, tol: 0.05 },
      { field: 'netWeightKg', label: 'Total Net Weight (KG)', computed: totals.netWeightKg, tol: 0.5 },
      { field: 'grossWeightKg', label: 'Total Gross Weight (KG)', computed: totals.grossWeightKg, tol: 0.5 },
      { field: 'freightTon', label: 'Total Freight Ton (FT)', computed: totals.freightTon, tol: 0.1 },
    ];
    for (const chk of checks) {
      const colIdx = fieldToCol[chk.field];
      if (colIdx === undefined) continue;
      const rawSum = parsed.summaryRow.valuesByCol[colIdx];
      if (!rawSum) continue;
      const parsedSum = parseLocalizedNumber(rawSum, parsed.decimalSeparator);
      if (!parsedSum.ok || parsedSum.value === null) continue;
      const matches = Math.abs(parsedSum.value - chk.computed) <= chk.tol;
      summaryComparisons.push({
        field: chk.field,
        label: chk.label,
        csvSummaryValue: parsedSum.normalized,
        computedValue: formatCleanNumber(chk.computed, 3),
        matches,
        note: matches ? undefined : 'Differs from CSV header summary row.',
      });
    }
  }

  // Unmapped non-empty columns (exclude user-defined custom measurement columns)
  const unmappedColumns = parsed.columns
    .filter(
      (c) =>
        !options.columnMap[c.index] &&
        !options.customColumnMap?.[c.index]?.description?.trim() &&
        c.nonEmptyCount > 0,
    )
    .map((c) => ({ index: c.index, label: c.label, nonEmptyCount: c.nonEmptyCount }));

  // Global warnings (short, plain-language messages for ordinary users)
  const globalWarnings: string[] = [];
  if (duplicateMarks.length > 0) {
    globalWarnings.push(
      `${duplicateMarks.length} marks number${duplicateMarks.length === 1 ? '' : 's'} appear more than once.`,
    );
  }
  for (const ref of siblingRefs) {
    if (ref.count > 0 && validRows.length > 0 && ref.count !== validRows.length) {
      globalWarnings.push(
        `This file has ${validRows.length} item${validRows.length === 1 ? '' : 's'}, while ${ref.label} has ${ref.count}.`,
      );
    }
  }
  if (unmappedColumns.length > 0) {
    globalWarnings.push(
      `${unmappedColumns.length} column${unmappedColumns.length === 1 ? '' : 's'} could not be matched automatically.`,
    );
  }

  return {
    rows,
    totalRows: rows.length,
    validCount: validRows.length,
    errorCount: rows.length - validRows.length,
    warningRowCount: rows.filter((r) => r.hasWarning).length,
    duplicateMarks,
    unmappedColumns,
    totals,
    summaryComparisons,
    globalWarnings,
  };
}

export function round3(n: number): number {
  return Math.round((n + Number.EPSILON) * 1000) / 1000;
}

/**
 * Safely sum a numeric string field across cargo items without float artifacts.
 */
export function sumNumericStrings<T>(items: T[], selector: (item: T) => string): string {
  const total = items.reduce((acc, item) => acc + (parseFloat(selector(item)) || 0), 0);
  if (total === 0) return '';
  return formatCleanNumber(total, 3);
}

/* ── Row → Document-specific cargo item mappers ── */

export function mapRowsToBolItems(rows: PreviewCargoRow[]): BolCargoItem[] {
  return rows
    .filter((r) => !r.hasError)
    .map((r) => ({
      id: makeItemId(),
      descriptionOfGoods: r.descriptionOfGoods,
      hsCodePol: '',
      grossWeight: r.grossWeightKg,
      packages: r.packageQuantity,
      volume: r.volumeCbm,
      marksNumber: r.marksNumber || undefined,
    }));
}

export function syncCiLegacyMirrors(item: CiCargoItem): CiCargoItem {
  const list = Array.isArray(item.goodsQuantities) ? item.goodsQuantities : [];
  const defaultQty = pickDefaultLegacyQuantity(list);
  return {
    ...item,
    quantityOfGoods: defaultQty?.quantityOfGoods ?? '',
    goodsUnitMeasurement: defaultQty?.goodsUnitMeasurement ?? '',
  };
}

export function hydrateCiCargoItem(item: CiCargoItem): CiCargoItem {
  if (Array.isArray(item.goodsQuantities)) {
    return item;
  }

  const list: GoodsQuantityItem[] = [];
  const legacyQty = (item.quantityOfGoods ?? '').trim();
  const legacyUnit = (item.goodsUnitMeasurement ?? '').trim();

  if (legacyQty) {
    const upperUnit = legacyUnit.toUpperCase();
    let measurementType = 'custom';
    let measurementDescription = legacyUnit ? `Quantity (${legacyUnit})` : 'Quantity';
    if (upperUnit === 'KGS' || upperUnit === 'KG' || upperUnit === 'TON' || upperUnit === 'MT') {
      measurementType = 'gross_weight';
      measurementDescription = 'Gross Weight';
    } else if (upperUnit === 'CBM' || upperUnit === 'M3') {
      measurementType = 'volume';
      measurementDescription = 'Volume';
    }
    list.push({
      id: makeItemId(),
      measurementType,
      measurementDescription,
      quantityOfGoods: legacyQty,
      goodsUnitMeasurement: legacyUnit,
    });
  }

  return {
    ...item,
    goodsQuantities: list,
  };
}

export function mapRowsToCiItems(
  rows: PreviewCargoRow[],
  defaultPackageUnit: string,
): CiCargoItem[] {
  // Never map Package Type → Package Unit Measurement.
  // Only apply defaultPackageUnit if explicitly selected by user from dropdown options.
  const pkgUnit = (WEBSITE_PACKAGE_UNITS as readonly string[]).includes(defaultPackageUnit)
    ? defaultPackageUnit
    : '';
  return rows
    .filter((r) => !r.hasError)
    .map((r) => {
      const goodsQuantities = buildPlGoodsQuantities(r);
      return syncCiLegacyMirrors({
        id: makeItemId(),
        descriptionOfGoods: r.descriptionOfGoods,
        goodsQuantities,
        quantityOfGoods: '',
        goodsUnitMeasurement: '',
        quantityOfPackage: r.packageQuantity,
        packageUnitMeasurement: pkgUnit,
        currency: 'USD',
        priceOfGoods: '',
        type: '',
        brand: '',
        hsCodePol: '',
        hsCodePod: '',
      });
    });
}

/**
 * Helper to read the first matching measurement value from a Packing List item's
 * unified goodsQuantities array (falling back to legacy scalar mirror fields).
 */
export function getPlMeasurementValue(
  item: PlCargoItem,
  measurementType: string,
  preferredUnits: string[] = [],
): string {
  const list = item.goodsQuantities;
  if (Array.isArray(list) && list.length > 0) {
    const matches = list.filter((g) => g.measurementType === measurementType && g.quantityOfGoods);
    if (matches.length > 0) {
      for (const u of preferredUnits) {
        const hit = matches.find((m) => m.goodsUnitMeasurement.toUpperCase() === u.toUpperCase());
        if (hit) return hit.quantityOfGoods;
      }
      return matches[0].quantityOfGoods;
    }
  }
  if (measurementType === 'net_weight') return item.netWeight || '';
  if (measurementType === 'gross_weight') return item.grossWeight || '';
  if (measurementType === 'volume') return item.volumeDimension || '';
  return '';
}

/**
 * Pick the default legacy scalar quantityOfGoods / goodsUnitMeasurement silently
 * for backward compatibility with existing backend services (PackingListProgressService,
 * MonitoringBarangService, MovementService) without exposing a "Primary" toggle in UI.
 * Preference: Gross Weight (KGS/KG) -> Net Weight (KGS/KG) -> Volume (CBM/M3) -> first trackable entry.
 */
function pickDefaultLegacyQuantity(list: GoodsQuantityItem[]): GoodsQuantityItem | undefined {
  const trackable = list.filter((g) => g.quantityOfGoods && isTrackableGoodsUnit(g.goodsUnitMeasurement));
  if (trackable.length === 0) return undefined;

  const byTypeAndUnits = (type: string, units: string[]) => {
    for (const u of units) {
      const hit = trackable.find(
        (g) => g.measurementType === type && g.goodsUnitMeasurement.toUpperCase() === u,
      );
      if (hit) return hit;
    }
    return undefined;
  };

  return (
    byTypeAndUnits('gross_weight', ['KGS', 'KG', 'TON', 'MT']) ??
    byTypeAndUnits('net_weight', ['KGS', 'KG', 'TON', 'MT']) ??
    byTypeAndUnits('volume', ['CBM', 'M3']) ??
    trackable[0]
  );
}

/**
 * Derive backward-compatible legacy scalar mirror fields on a Packing List cargo item
 * from its canonical goodsQuantities[] list so existing backend services and PreviewPibStep
 * continue working untouched with zero database migrations.
 */
export function syncPlLegacyMirrors(item: PlCargoItem): PlCargoItem {
  const list = Array.isArray(item.goodsQuantities) ? item.goodsQuantities : [];
  const defaultQty = pickDefaultLegacyQuantity(list);

  const pickFirst = (type: string, preferredUnits: string[]): string => {
    const matches = list.filter((g) => g.measurementType === type && g.quantityOfGoods);
    if (matches.length === 0) return '';
    for (const u of preferredUnits) {
      const hit = matches.find((m) => m.goodsUnitMeasurement.toUpperCase() === u.toUpperCase());
      if (hit) return hit.quantityOfGoods;
    }
    return matches[0].quantityOfGoods;
  };

  return {
    ...item,
    quantityOfGoods: defaultQty?.quantityOfGoods ?? '',
    goodsUnitMeasurement: defaultQty?.goodsUnitMeasurement ?? '',
    netWeight: pickFirst('net_weight', ['KGS', 'KG', 'TON', 'MT']),
    grossWeight: pickFirst('gross_weight', ['KGS', 'KG', 'TON', 'MT']),
    volumeDimension: pickFirst('volume', ['CBM', 'M3']),
  };
}

/**
 * Hydrate a legacy or mock Packing List cargo item (without goodsQuantities) into the
 * canonical unified goodsQuantities[] representation without duplicating entries.
 */
export function hydratePlCargoItem(item: PlCargoItem): PlCargoItem {
  if (Array.isArray(item.goodsQuantities)) {
    return item;
  }

  const list: GoodsQuantityItem[] = [];
  const legacyQty = (item.quantityOfGoods ?? '').trim();
  const legacyUnit = (item.goodsUnitMeasurement ?? '').trim();

  if (legacyQty) {
    const upperUnit = legacyUnit.toUpperCase();
    let measurementType = 'custom';
    let measurementDescription = legacyUnit ? `Quantity (${legacyUnit})` : 'Quantity';
    if (upperUnit === 'KGS' || upperUnit === 'KG' || upperUnit === 'TON' || upperUnit === 'MT') {
      measurementType = 'gross_weight';
      measurementDescription = 'Gross Weight';
    } else if (upperUnit === 'CBM' || upperUnit === 'M3') {
      measurementType = 'volume';
      measurementDescription = 'Volume';
    }
    list.push({
      id: makeItemId(),
      measurementType,
      measurementDescription,
      quantityOfGoods: legacyQty,
      goodsUnitMeasurement: legacyUnit,
    });
  }

  const pushIfMissing = (
    measurementType: string,
    measurementDescription: string,
    value: string,
    unit: string,
  ) => {
    const v = (value ?? '').trim();
    if (!v) return;
    const dup = list.some(
      (g) => g.measurementType === measurementType && g.quantityOfGoods === v,
    );
    if (!dup) {
      list.push({
        id: makeItemId(),
        measurementType,
        measurementDescription,
        quantityOfGoods: v,
        goodsUnitMeasurement: unit,
      });
    }
  };

  pushIfMissing('net_weight', 'Net Weight', item.netWeight, 'KGS');
  pushIfMissing('gross_weight', 'Gross Weight', item.grossWeight, 'KGS');
  pushIfMissing('volume', 'Volume', item.volumeDimension, 'CBM');

  return {
    ...item,
    goodsQuantities: list,
  };
}

/**
 * Find duplicate (measurementType/description, unit) keys inside a single cargo item's
 * goodsQuantities list. Two entries sharing measurementType with DIFFERENT units
 * (e.g. Gross Weight KGS vs Gross Weight TON) are valid and NOT considered duplicates.
 */
export function findDuplicateGoodsQuantityIds(list: GoodsQuantityItem[]): Set<string> {
  const counts = new Map<string, string[]>();
  for (const entry of list) {
    const typeKey =
      entry.measurementType === 'custom'
        ? `custom:${entry.measurementDescription.trim().toLowerCase()}`
        : entry.measurementType;
    const unitKey = entry.goodsUnitMeasurement.trim().toUpperCase();
    const composite = `${typeKey}::${unitKey}`;
    const ids = counts.get(composite) ?? [];
    ids.push(entry.id);
    counts.set(composite, ids);
  }
  const dups = new Set<string>();
  for (const ids of counts.values()) {
    if (ids.length > 1) {
      ids.forEach((id) => dups.add(id));
    }
  }
  return dups;
}

/**
 * Build the canonical extensible goodsQuantities[] entries from a parsed CSV row.
 */
export function buildPlGoodsQuantities(row: PreviewCargoRow): GoodsQuantityItem[] {
  const candidates: {
    measurementType: string;
    measurementDescription: string;
    quantityOfGoods: string;
    goodsUnitMeasurement: string;
  }[] = [
    { measurementType: 'length', measurementDescription: 'Length', quantityOfGoods: row.lengthCm, goodsUnitMeasurement: 'CM' },
    { measurementType: 'width', measurementDescription: 'Width', quantityOfGoods: row.widthCm, goodsUnitMeasurement: 'CM' },
    { measurementType: 'height', measurementDescription: 'Height', quantityOfGoods: row.heightCm, goodsUnitMeasurement: 'CM' },
    { measurementType: 'volume', measurementDescription: 'Volume', quantityOfGoods: row.volumeCbm, goodsUnitMeasurement: 'CBM' },
    { measurementType: 'net_weight', measurementDescription: 'Net Weight', quantityOfGoods: row.netWeightKg, goodsUnitMeasurement: 'KGS' },
    { measurementType: 'gross_weight', measurementDescription: 'Gross Weight', quantityOfGoods: row.grossWeightKg, goodsUnitMeasurement: 'KGS' },
    { measurementType: 'gross_weight', measurementDescription: 'Gross Weight', quantityOfGoods: row.grossWeightTon, goodsUnitMeasurement: 'TON' },
    { measurementType: 'freight_ton', measurementDescription: 'Freight Ton', quantityOfGoods: row.freightTon, goodsUnitMeasurement: 'FT' },
  ];

  const entries: GoodsQuantityItem[] = candidates
    .filter((c) => Boolean(c.quantityOfGoods))
    .map((c) => ({
      id: makeItemId(),
      measurementType: c.measurementType,
      measurementDescription: c.measurementDescription,
      quantityOfGoods: c.quantityOfGoods,
      goodsUnitMeasurement: c.goodsUnitMeasurement,
    }));

  // Append any user-mapped custom measurement columns
  for (const custom of row.customMeasurements) {
    entries.push({ ...custom, id: makeItemId() });
  }

  return entries;
}

export function mapRowsToPlItems(
  rows: PreviewCargoRow[],
  defaultPackageUnit: string,
): PlCargoItem[] {
  const pkgUnit = (WEBSITE_PACKAGE_UNITS as readonly string[]).includes(defaultPackageUnit)
    ? defaultPackageUnit
    : '';
  return rows
    .filter((r) => !r.hasError)
    .map((r) => {
      const goodsQuantities = buildPlGoodsQuantities(r);
      return syncPlLegacyMirrors({
        id: makeItemId(),
        descriptionOfGoods: r.descriptionOfGoods,
        type: '',
        brand: '',
        marksNumber: r.marksNumber || undefined,
        quantityOfPackage: r.packageQuantity,
        packageUnitMeasurement: pkgUnit,
        packageType: r.packageType || undefined,
        remark: r.remark || undefined,
        goodsQuantities,
        quantityOfGoods: '',
        goodsUnitMeasurement: '',
        netWeight: '',
        grossWeight: '',
        volumeDimension: '',
      });
    });
}

export function mapRowsToCooItems(
  rows: PreviewCargoRow[],
  defaultPackageUnit: string,
): CooCargoItem[] {
  const pkgUnit = (WEBSITE_PACKAGE_UNITS as readonly string[]).includes(defaultPackageUnit)
    ? defaultPackageUnit
    : '';
  return rows
    .filter((r) => !r.hasError)
    .map((r) => ({
      id: makeItemId(),
      descriptionOfGoods: r.descriptionOfGoods,
      quantityOfPackage: r.packageQuantity,
      packageUnitMeasurement: pkgUnit,
      type: '',
      hsCodePol: '',
      netWeight: r.netWeightKg,
      grossWeight: r.grossWeightKg,
      volume: r.volumeCbm,
      marksNumber: r.marksNumber || undefined,
      packageType: r.packageType || undefined,
    }));
}

export function mapRowsToInsuranceItems(rows: PreviewCargoRow[]): InsuranceCargoItem[] {
  return rows
    .filter((r) => !r.hasError)
    .map((r) => ({
      id: makeItemId(),
      descriptionOfGoods: r.descriptionOfGoods,
      hsCodePol: '',
    }));
}
