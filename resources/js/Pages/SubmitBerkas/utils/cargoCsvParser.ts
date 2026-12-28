export type CsvDelimiter = ';' | ',' | '\t';
export type DelimiterOption = 'auto' | CsvDelimiter;
export type DecimalSeparator = '.' | ',';
export type DecimalSeparatorOption = 'auto' | DecimalSeparator;

export type CanonicalCsvField =
  | 'serialNo'
  | 'marksNumber'
  | 'chineseDescription'
  | 'englishDescription'
  | 'packageQuantity'
  | 'packageType'
  | 'lengthCm'
  | 'widthCm'
  | 'heightCm'
  | 'volumeCbm'
  | 'netWeightKg'
  | 'grossWeightKg'
  | 'grossWeightTon'
  | 'freightTon'
  | 'remark';

export interface ParsedCsvColumn {
  index: number;
  rawHeader: string;
  label: string;
  detectedField: CanonicalCsvField | null;
  nonEmptyCount: number;
  sampleValues: string[];
}

export interface ParsedCsvRow {
  /** 1-based record index inside the original CSV file (after multiline grouping). */
  sourceRowNumber: number;
  cells: string[];
}

export interface DetectedSummaryRow {
  sourceRowNumber: number;
  cells: string[];
  valuesByCol: Record<number, string>;
}

export interface ParsedCsvResult {
  delimiter: CsvDelimiter;
  decimalSeparator: DecimalSeparator;
  hadBom: boolean;
  totalSourceRecords: number;
  blankRowsSkipped: number;
  maxRawColumns: number;
  trimmedPaddingColumns: number;
  headerRowIndex: number; // index within nonEmptyRecords
  headerSourceRowNumber: number;
  metadataRows: ParsedCsvRow[];
  summaryRow: DetectedSummaryRow | null;
  columns: ParsedCsvColumn[];
  dataRows: ParsedCsvRow[];
  rawNonEmptyCount: number;
}

export interface ParseCsvOptions {
  delimiter?: DelimiterOption;
  decimalSeparator?: DecimalSeparatorOption;
  /** Optional 0-based override in the list of non-empty records. */
  headerRowIndexOverride?: number | null;
}

export function stripBom(text: string): { content: string; hadBom: boolean } {
  if (text.startsWith('\uFEFF')) {
    return { content: text.slice(1), hadBom: true };
  }
  return { content: text, hadBom: false };
}

/**
 * Auto-detects delimiter (';', ',', or '\t') outside quoted segments
 * over the first 25 non-empty lines.
 */
export function detectDelimiter(text: string): CsvDelimiter {
  const candidates: CsvDelimiter[] = [';', ',', '\t'];
  const sampleLines: string[] = [];

  let inQuotes = false;
  let current = '';
  for (let i = 0; i < text.length && sampleLines.length < 25; i++) {
    const ch = text[i];
    if (ch === '"') {
      if (inQuotes && text[i + 1] === '"') {
        current += '""';
        i++;
      } else {
        inQuotes = !inQuotes;
        current += ch;
      }
    } else if (!inQuotes && (ch === '\n' || ch === '\r')) {
      if (ch === '\r' && text[i + 1] === '\n') i++;
      if (current.trim().length > 0) {
        sampleLines.push(current);
      }
      current = '';
    } else {
      current += ch;
    }
  }
  if (current.trim().length > 0 && sampleLines.length < 25) {
    sampleLines.push(current);
  }

  const countOutsideQuotes = (line: string, delim: CsvDelimiter): number => {
    let q = false;
    let count = 0;
    for (let i = 0; i < line.length; i++) {
      const ch = line[i];
      if (ch === '"') {
        if (q && line[i + 1] === '"') i++;
        else q = !q;
      } else if (!q && ch === delim) {
        count++;
      }
    }
    return count;
  };

  let best: CsvDelimiter = ';';
  let bestScore = -1;

  for (const delim of candidates) {
    const counts = sampleLines.map((l) => countOutsideQuotes(l, delim));
    const nonZero = counts.filter((c) => c > 0);
    if (nonZero.length === 0) continue;
    const total = nonZero.reduce((a, b) => a + b, 0);
    const freq = nonZero.length;
    // Prefer delimiters present on many sample lines with high total occurrences.
    const score = freq * 1000 + total;
    if (score > bestScore) {
      bestScore = score;
      best = delim;
    }
  }

  return bestScore > 0 ? best : ',';
}

/**
 * RFC-4180 compliant parser that handles:
 * - UTF-8 BOM
 * - quoted multiline cells and escaped double quotes
 * - huge trailing delimiter padding (Excel exports with 16,000+ trailing ';')
 *   by trimming trailing empty fields on the fly without retaining them in memory
 * - skipping completely blank separator rows while preserving 1-based record numbers
 */
function parseRecordsStreaming(
  content: string,
  delimiter: CsvDelimiter,
): {
  nonEmptyRecords: ParsedCsvRow[];
  totalSourceRecords: number;
  blankRowsSkipped: number;
  maxRawColumns: number;
} {
  const nonEmptyRecords: ParsedCsvRow[] = [];
  let totalSourceRecords = 0;
  let blankRowsSkipped = 0;
  let maxRawColumns = 0;

  let row: string[] = [];
  let field = '';
  let inQuotes = false;
  let rawColCount = 0;
  let lastNonEmptyCol = -1;
  let len = content.length;

  const commitField = () => {
    const value = field;
    field = '';
    const trimmed = value.trim();
    if (trimmed.length > 0) {
      while (row.length < rawColCount) {
        row.push('');
      }
      row.push(value);
      lastNonEmptyCol = rawColCount;
    }
    rawColCount++;
  };

  const commitRow = () => {
    commitField();
    totalSourceRecords++;
    if (rawColCount > maxRawColumns) {
      maxRawColumns = rawColCount;
    }
    if (lastNonEmptyCol >= 0) {
      nonEmptyRecords.push({
        sourceRowNumber: totalSourceRecords,
        cells: row,
      });
    } else {
      blankRowsSkipped++;
    }
    row = [];
    rawColCount = 0;
    lastNonEmptyCol = -1;
  };

  for (let i = 0; i < len; i++) {
    const ch = content[i];

    if (inQuotes) {
      if (ch === '"') {
        if (i + 1 < len && content[i + 1] === '"') {
          field += '"';
          i++;
        } else {
          inQuotes = false;
        }
      } else {
        field += ch;
      }
      continue;
    }

    if (ch === '"' && field.length === 0) {
      inQuotes = true;
    } else if (ch === delimiter) {
      commitField();
    } else if (ch === '\r') {
      if (i + 1 < len && content[i + 1] === '\n') {
        i++;
      }
      commitRow();
    } else if (ch === '\n') {
      commitRow();
    } else {
      field += ch;
    }
  }

  // Flush final row if file does not end with a newline or has trailing content
  if (field.length > 0 || rawColCount > 0 || lastNonEmptyCol >= 0) {
    commitRow();
  }

  return {
    nonEmptyRecords,
    totalSourceRecords,
    blankRowsSkipped,
    maxRawColumns,
  };
}

/**
 * Matches a raw header cell (often bilingual/multiline) to a canonical CSV field.
 * Chinese keywords for EN/ZH description are checked BEFORE English labels to handle
 * source manifest typos such as `"英文品名\nChinese Description"`.
 */
export function matchCanonicalField(rawHeader: string): CanonicalCsvField | null {
  const normalized = rawHeader.replace(/\s+/g, ' ').trim();
  if (!normalized) return null;
  const lower = normalized.toLowerCase();

  // Check Chinese labels first (most unambiguous in bilingual manifests)
  if (normalized.includes('序号')) return 'serialNo';
  if (normalized.includes('箱件号')) return 'marksNumber';
  if (normalized.includes('英文品名')) return 'englishDescription';
  if (normalized.includes('中文品名')) return 'chineseDescription';
  if (normalized.includes('包装数量')) return 'packageQuantity';
  if (normalized.includes('包装种类')) return 'packageType';
  if (normalized.includes('净重')) return 'netWeightKg';
  if (normalized.includes('毛重')) {
    if (lower.includes('ton') || normalized.includes('吨')) return 'grossWeightTon';
    return 'grossWeightKg';
  }
  if (normalized.includes('体积')) return 'volumeCbm';
  if (normalized.includes('备注')) return 'remark';
  if (/^长(\s|$|l|[（(])/i.test(normalized)) return 'lengthCm';
  if (/^宽(\s|$|w|[（(])/i.test(normalized)) return 'widthCm';
  if (/^高(\s|$|h|[（(])/i.test(normalized)) return 'heightCm';

  // English / generic fallbacks
  if (/^(no\.?|seq\.?|serial(\s*(no|number))?|s\/n|#)$/i.test(lower)) return 'serialNo';
  if (lower.includes('marks') || lower.includes('case no') || lower.includes('box no')) return 'marksNumber';
  if (lower.includes('english description') || lower.includes('desc of goods') || lower.includes('description of goods') || lower === 'description' || lower === 'goods description') {
    return 'englishDescription';
  }
  if (lower.includes('chinese description') || lower.includes('local description')) return 'chineseDescription';
  if (lower.includes('number of packages') || lower.includes('package qty') || lower.includes('qty of package') || lower.includes('packages qty') || lower === 'packages' || lower === 'pkg qty') {
    return 'packageQuantity';
  }
  if (lower.includes('type of packages') || lower.includes('package type') || lower.includes('packing type')) return 'packageType';
  if (/\blength\b/i.test(lower) || /^l\s*[（(]cm[）)]$/i.test(lower)) return 'lengthCm';
  if (/\bwidth\b/i.test(lower) || /^w\s*[（(]cm[）)]$/i.test(lower)) return 'widthCm';
  if (/\bheight\b/i.test(lower) || /^h\s*[（(]cm[）)]$/i.test(lower)) return 'heightCm';
  if (/\bvol(ume)?\.?\b/i.test(lower) || lower.includes('cbm')) return 'volumeCbm';
  if (lower.includes('net weight') || /\bn\.?\s*w\.?\b/i.test(lower)) return 'netWeightKg';
  if (lower.includes('gross weight') || /\bg\.?\s*w\.?\b/i.test(lower)) {
    if (lower.includes('ton')) return 'grossWeightTon';
    return 'grossWeightKg';
  }
  if (/^ft[\s）)]*$/i.test(lower) || lower.includes('freight ton')) return 'freightTon';
  if (lower.includes('remark') || lower.includes('notes') || lower === 'note') return 'remark';

  return null;
}

function formatHeaderLabel(raw: string, index: number): string {
  const cleaned = raw.replace(/\r?\n/g, ' / ').replace(/\s+/g, ' ').trim();
  return cleaned || `Column ${index + 1}`;
}

function detectHeaderRowIndex(nonEmptyRecords: ParsedCsvRow[]): number {
  const scanLimit = Math.min(15, nonEmptyRecords.length);
  let bestIdx = 0;
  let bestScore = -1;

  for (let i = 0; i < scanLimit; i++) {
    const row = nonEmptyRecords[i];
    const matchedFields = new Set<CanonicalCsvField>();
    let nonEmptyCells = 0;

    for (const cell of row.cells) {
      const trimmed = cell.trim();
      if (!trimmed) continue;
      nonEmptyCells++;
      const matched = matchCanonicalField(trimmed);
      if (matched) matchedFields.add(matched);
    }

    // Score heavily on canonical field matches; break ties by cell count
    const score = matchedFields.size * 100 + nonEmptyCells;
    if (score > bestScore && nonEmptyCells >= 2) {
      bestScore = score;
      bestIdx = i;
    }
  }

  return bestIdx;
}

function looksLikeNumericToken(raw: string): boolean {
  const trimmed = raw.trim();
  if (!trimmed) return false;
  return /^-?\d{1,3}([.,]\d{3})*([.,]\d+)?$|^-?\d+([.,]\d+)?$/.test(trimmed);
}

/**
 * Auto-detects decimal separator from sample numeric cells across data rows.
 */
export function detectDecimalSeparator(
  dataRows: ParsedCsvRow[],
  delimiter: CsvDelimiter,
  columns: ParsedCsvColumn[],
): DecimalSeparator {
  const numericCols = columns
    .filter((c) =>
      ['volumeCbm', 'netWeightKg', 'grossWeightKg', 'grossWeightTon', 'lengthCm', 'widthCm', 'heightCm', 'freightTon', 'packageQuantity'].includes(
        c.detectedField ?? '',
      ),
    )
    .map((c) => c.index);

  const colsToCheck = numericCols.length > 0 ? numericCols : columns.map((c) => c.index);

  let commaDecimalVotes = 0;
  let dotDecimalVotes = 0;

  const limit = Math.min(60, dataRows.length);
  for (let i = 0; i < limit; i++) {
    for (const colIdx of colsToCheck) {
      const v = (dataRows[i].cells[colIdx] ?? '').trim();
      if (!looksLikeNumericToken(v)) continue;

      const hasComma = v.includes(',');
      const hasDot = v.includes('.');

      if (hasComma && hasDot) {
        if (v.lastIndexOf(',') > v.lastIndexOf('.')) commaDecimalVotes += 2;
        else dotDecimalVotes += 2;
      } else if (hasComma && !hasDot) {
        // e.g. 1300,00 or 24,524 or 0,10
        const parts = v.split(',');
        if (parts.length === 2 && parts[1].length >= 1 && parts[1].length <= 3) {
          commaDecimalVotes += parts[1].length === 2 || parts[0] === '0' ? 2 : 1;
        }
      } else if (hasDot && !hasComma) {
        const parts = v.split('.');
        if (parts.length === 2 && parts[1].length >= 1 && parts[1].length <= 3) {
          dotDecimalVotes += parts[1].length === 2 || parts[0] === '0' ? 2 : 1;
        }
      }
    }
  }

  if (commaDecimalVotes > dotDecimalVotes) return ',';
  if (dotDecimalVotes > commaDecimalVotes) return '.';
  return delimiter === ';' ? ',' : '.';
}

export interface ParsedNumberResult {
  ok: boolean;
  empty: boolean;
  value: number | null;
  normalized: string;
}

/**
 * Normalizes a localized numeric string to JS number + canonical dot-decimal string.
 * Rejects non-numeric junk instead of silently coercing it to 0.
 */
export function parseLocalizedNumber(
  raw: string,
  decimalSeparator: DecimalSeparator,
): ParsedNumberResult {
  const trimmed = raw.trim().replace(/\u00A0/g, '').replace(/\s+/g, '');
  if (!trimmed) {
    return { ok: true, empty: true, value: null, normalized: '' };
  }

  // Only digits, optional leading minus/plus, dots, and commas allowed.
  if (!/^[+-]?[\d.,]+$/.test(trimmed)) {
    return { ok: false, empty: false, value: null, normalized: '' };
  }

  const hasComma = trimmed.includes(',');
  const hasDot = trimmed.includes('.');
  let canonical = trimmed;

  if (hasComma && hasDot) {
    // Whichever separator appears last is the decimal separator.
    const lastComma = trimmed.lastIndexOf(',');
    const lastDot = trimmed.lastIndexOf('.');
    if (lastComma > lastDot) {
      canonical = trimmed.replace(/\./g, '').replace(',', '.');
    } else {
      canonical = trimmed.replace(/,/g, '');
    }
  } else if (hasComma) {
    if (decimalSeparator === ',') {
      const parts = trimmed.split(',');
      if (parts.length > 2) {
        return { ok: false, empty: false, value: null, normalized: '' };
      }
      canonical = trimmed.replace(',', '.');
    } else {
      // Dot-decimal file: treat comma as thousands separator only if grouping looks valid
      if (/^[+-]?\d{1,3}(,\d{3})+$/.test(trimmed)) {
        canonical = trimmed.replace(/,/g, '');
      } else {
        return { ok: false, empty: false, value: null, normalized: '' };
      }
    }
  } else if (hasDot) {
    if (decimalSeparator === ',') {
      if (/^[+-]?\d{1,3}(\.\d{3})+$/.test(trimmed)) {
        canonical = trimmed.replace(/\./g, '');
      } else {
        // Fallback: single dot with decimal part in a comma-mode file (e.g. mixed input)
        const parts = trimmed.split('.');
        if (parts.length > 2) {
          return { ok: false, empty: false, value: null, normalized: '' };
        }
        canonical = trimmed;
      }
    } else {
      const parts = trimmed.split('.');
      if (parts.length > 2) {
        return { ok: false, empty: false, value: null, normalized: '' };
      }
      canonical = trimmed;
    }
  }

  const num = Number(canonical);
  if (!Number.isFinite(num)) {
    return { ok: false, empty: false, value: null, normalized: '' };
  }

  return {
    ok: true,
    empty: false,
    value: num,
    normalized: formatCleanNumber(num, 4),
  };
}

export function formatCleanNumber(value: number, maxDecimals = 3): string {
  if (!Number.isFinite(value)) return '';
  const factor = Math.pow(10, maxDecimals);
  const rounded = Math.round((value + Number.EPSILON) * factor) / factor;
  // Avoid scientific notation and strip trailing decimal zeros
  return rounded.toFixed(maxDecimals).replace(/\.?0+$/, '');
}

function isSummaryLikeRow(row: ParsedCsvRow, columnCount: number): boolean {
  let numericCount = 0;
  let textCount = 0;
  for (let c = 0; c < columnCount; c++) {
    const val = (row.cells[c] ?? '').trim();
    if (!val) continue;
    if (looksLikeNumericToken(val)) {
      numericCount++;
    } else {
      textCount++;
    }
  }
  const first = (row.cells[0] ?? '').trim().toLowerCase();
  if (/^(total|grand total|合计|总计|sum)$/i.test(first) && numericCount >= 1) {
    return true;
  }
  // Pre-header summary rows in Excel exports typically have blank col 0 and several numbers
  if (!first && numericCount >= 3 && textCount === 0) {
    return true;
  }
  return false;
}

export function parseCargoCsv(rawText: string, options: ParseCsvOptions = {}): ParsedCsvResult {
  const { content, hadBom } = stripBom(rawText);
  const delimiter: CsvDelimiter =
    !options.delimiter || options.delimiter === 'auto'
      ? detectDelimiter(content)
      : options.delimiter;

  const { nonEmptyRecords, totalSourceRecords, blankRowsSkipped, maxRawColumns } =
    parseRecordsStreaming(content, delimiter);

  if (nonEmptyRecords.length === 0) {
    return {
      delimiter,
      decimalSeparator: options.decimalSeparator === 'auto' || !options.decimalSeparator ? '.' : options.decimalSeparator,
      hadBom,
      totalSourceRecords,
      blankRowsSkipped,
      maxRawColumns,
      trimmedPaddingColumns: maxRawColumns,
      headerRowIndex: 0,
      headerSourceRowNumber: 0,
      metadataRows: [],
      summaryRow: null,
      columns: [],
      dataRows: [],
      rawNonEmptyCount: 0,
    };
  }

  const headerRowIndex =
    options.headerRowIndexOverride !== null &&
    options.headerRowIndexOverride !== undefined &&
    options.headerRowIndexOverride >= 0 &&
    options.headerRowIndexOverride < nonEmptyRecords.length
      ? options.headerRowIndexOverride
      : detectHeaderRowIndex(nonEmptyRecords);

  const headerRow = nonEmptyRecords[headerRowIndex];
  const metadataRows = nonEmptyRecords.slice(0, headerRowIndex);
  const rawAfterHeader = nonEmptyRecords.slice(headerRowIndex + 1);

  // Determine the meaningful column count across header + data rows
  let columnCount = headerRow.cells.length;
  for (const r of rawAfterHeader) {
    if (r.cells.length > columnCount) columnCount = r.cells.length;
  }

  // Detect summary row before header (e.g., Row 4 in Chinese cargo manifest)
  let summaryRow: DetectedSummaryRow | null = null;
  for (const m of metadataRows) {
    if (isSummaryLikeRow(m, columnCount)) {
      const valuesByCol: Record<number, string> = {};
      for (let c = 0; c < columnCount; c++) {
        const v = (m.cells[c] ?? '').trim();
        if (v) valuesByCol[c] = v;
      }
      summaryRow = {
        sourceRowNumber: m.sourceRowNumber,
        cells: m.cells,
        valuesByCol,
      };
    }
  }

  // Filter out trailing/interleaved total rows from data rows
  const dataRows: ParsedCsvRow[] = [];
  for (const r of rawAfterHeader) {
    if (!summaryRow && isSummaryLikeRow(r, columnCount)) {
      const valuesByCol: Record<number, string> = {};
      for (let c = 0; c < columnCount; c++) {
        const v = (r.cells[c] ?? '').trim();
        if (v) valuesByCol[c] = v;
      }
      summaryRow = {
        sourceRowNumber: r.sourceRowNumber,
        cells: r.cells,
        valuesByCol,
      };
      continue;
    }
    if (isSummaryLikeRow(r, columnCount)) {
      continue;
    }
    dataRows.push(r);
  }

  // Build column descriptors; track duplicate canonical assignments (keep first occurrence auto-mapped)
  const usedCanonical = new Set<CanonicalCsvField>();
  const columns: ParsedCsvColumn[] = [];

  for (let c = 0; c < columnCount; c++) {
    const rawHeader = (headerRow.cells[c] ?? '').trim();
    const detected = matchCanonicalField(rawHeader);
    let uniqueDetected: CanonicalCsvField | null = null;
    if (detected && !usedCanonical.has(detected)) {
      usedCanonical.add(detected);
      uniqueDetected = detected;
    }

    const sampleValues: string[] = [];
    let nonEmptyCount = 0;
    for (const r of dataRows) {
      const val = (r.cells[c] ?? '').trim();
      if (val) {
        nonEmptyCount++;
        if (sampleValues.length < 3) {
          sampleValues.push(val);
        }
      }
    }

    // Keep columns that either have a header label or non-empty data
    if (!rawHeader && nonEmptyCount === 0) continue;

    columns.push({
      index: c,
      rawHeader,
      label: formatHeaderLabel(rawHeader, c),
      detectedField: uniqueDetected,
      nonEmptyCount,
      sampleValues,
    });
  }

  const decimalSeparator: DecimalSeparator =
    !options.decimalSeparator || options.decimalSeparator === 'auto'
      ? detectDecimalSeparator(dataRows, delimiter, columns)
      : options.decimalSeparator;

  return {
    delimiter,
    decimalSeparator,
    hadBom,
    totalSourceRecords,
    blankRowsSkipped,
    maxRawColumns,
    trimmedPaddingColumns: Math.max(0, maxRawColumns - columnCount),
    headerRowIndex,
    headerSourceRowNumber: headerRow.sourceRowNumber,
    metadataRows,
    summaryRow,
    columns,
    dataRows,
    rawNonEmptyCount: nonEmptyRecords.length,
  };
}
