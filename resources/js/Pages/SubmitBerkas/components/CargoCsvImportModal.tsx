import React, { useEffect, useMemo, useRef, useState } from 'react';
import {
  AlertCircle,
  AlertTriangle,
  CheckCircle2,
  ChevronDown,
  ChevronLeft,
  ChevronRight,
  ChevronUp,
  FileSpreadsheet,
  Loader2,
  SlidersHorizontal,
  Upload,
  X,
} from 'lucide-react';
import { showToast } from '@/Components/Toast';
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/Components/ui/table';
import {
  formatCleanNumber,
  parseCargoCsv,
  type CanonicalCsvField,
  type DecimalSeparatorOption,
  type DelimiterOption,
  type ParsedCsvResult,
} from '../utils/cargoCsvParser';
import {
  buildImportPreview,
  buildPlGoodsQuantities,
  CANONICAL_FIELD_META,
  createDefaultColumnMap,
  DOCUMENT_IMPORT_CONFIGS,
  WEBSITE_PACKAGE_UNITS,
  type CustomColumnMapping,
  type ImportDocumentType,
  type ImportMode,
  type ImportTotals,
  type PreviewCargoRow,
  type SiblingReferenceInfo,
} from '../utils/cargoCsvMapping';

export interface CargoCsvConfirmPayload {
  rows: PreviewCargoRow[];
  mode: ImportMode;
  defaultPackageUnit: string;
  totals: ImportTotals;
}

interface CargoCsvImportModalProps {
  open: boolean;
  docType: ImportDocumentType;
  existingItemCount: number;
  siblingRefs?: SiblingReferenceInfo[];
  onClose: () => void;
  onConfirm: (payload: CargoCsvConfirmPayload) => void;
}

type RowFilter = 'all' | 'ready' | 'issues';

const PREVIEW_PAGE_SIZE = 12;

function formatFileSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

export function CargoCsvImportModal({
  open,
  docType,
  existingItemCount,
  siblingRefs = [],
  onClose,
  onConfirm,
}: CargoCsvImportModalProps) {
  const config = DOCUMENT_IMPORT_CONFIGS[docType];
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const dialogRef = useRef<HTMLDivElement | null>(null);

  const [fileName, setFileName] = useState('');
  const [fileSize, setFileSize] = useState(0);
  const [rawText, setRawText] = useState<string | null>(null);
  const [isReading, setIsReading] = useState(false);
  const [fileError, setFileError] = useState<string | null>(null);
  const [isDragging, setIsDragging] = useState(false);

  const [delimiterOpt, setDelimiterOpt] = useState<DelimiterOption>('auto');
  const [decimalOpt, setDecimalOpt] = useState<DecimalSeparatorOption>('auto');
  const [headerOverride, setHeaderOverride] = useState<number | null>(null);

  const [columnMap, setColumnMap] = useState<Record<number, CanonicalCsvField | null>>({});
  const [customColumnMap, setCustomColumnMap] = useState<Record<number, CustomColumnMapping>>({});
  const [importMode, setImportMode] = useState<ImportMode>('replace');
  const [defaultPackageUnit, setDefaultPackageUnit] = useState<string>('');

  const [showColumnAdjust, setShowColumnAdjust] = useState(false);
  const [rowFilter, setRowFilter] = useState<RowFilter>('all');
  const [previewPage, setPreviewPage] = useState(1);

  useEffect(() => {
    if (!open) return;
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') {
        handleClose();
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  });

  const parsed: ParsedCsvResult | null = useMemo(() => {
    if (!rawText) return null;
    try {
      return parseCargoCsv(rawText, {
        delimiter: delimiterOpt,
        decimalSeparator: decimalOpt,
        headerRowIndexOverride: headerOverride,
      });
    } catch {
      return null;
    }
  }, [rawText, delimiterOpt, decimalOpt, headerOverride]);

  const preview = useMemo(() => {
    if (!parsed) return null;
    return buildImportPreview(
      parsed,
      docType,
      { columnMap, customColumnMap, defaultPackageUnit },
      siblingRefs,
    );
  }, [parsed, docType, columnMap, customColumnMap, defaultPackageUnit, siblingRefs]);

  const resetState = () => {
    setFileName('');
    setFileSize(0);
    setRawText(null);
    setIsReading(false);
    setFileError(null);
    setIsDragging(false);
    setDelimiterOpt('auto');
    setDecimalOpt('auto');
    setHeaderOverride(null);
    setColumnMap({});
    setCustomColumnMap({});
    setImportMode('replace');
    setDefaultPackageUnit('');
    setShowColumnAdjust(false);
    setRowFilter('all');
    setPreviewPage(1);
    if (fileInputRef.current) fileInputRef.current.value = '';
  };

  const handleClose = () => {
    resetState();
    onClose();
  };

  const loadFile = (file: File) => {
    setFileError(null);

    if (!/\.csv$/i.test(file.name) && file.type && !file.type.includes('csv') && file.type !== 'text/plain') {
      setFileError('Please choose a CSV file (.csv).');
      return;
    }
    if (file.size > 25 * 1024 * 1024) {
      setFileError('This file is too large (max 25 MB). Please split it into smaller files.');
      return;
    }

    setIsReading(true);
    const reader = new FileReader();
    reader.onload = () => {
      try {
        const text = typeof reader.result === 'string' ? reader.result : '';
        if (!text.trim()) {
          setFileError('This file is empty.');
          setIsReading(false);
          return;
        }
        const result = parseCargoCsv(text, { delimiter: 'auto', decimalSeparator: 'auto' });
        if (result.columns.length === 0 || result.dataRows.length === 0) {
          setFileError('No cargo items were found in this file.');
          setIsReading(false);
          return;
        }
        setFileName(file.name);
        setFileSize(file.size);
        setRawText(text);
        setDelimiterOpt('auto');
        setDecimalOpt('auto');
        setHeaderOverride(null);
        setColumnMap(createDefaultColumnMap(result, docType));
        setCustomColumnMap({});
        setDefaultPackageUnit('');
        setShowColumnAdjust(false);
        setRowFilter('all');
        setPreviewPage(1);
      } catch {
        setFileError('We could not read this file. Please check that it is a valid CSV.');
      } finally {
        setIsReading(false);
      }
    };
    reader.onerror = () => {
      setFileError('We could not read this file. Please try again.');
      setIsReading(false);
    };
    reader.readAsText(file, 'utf-8');
  };

  const reparseAndRemap = (
    nextDelim: DelimiterOption,
    nextDec: DecimalSeparatorOption,
    nextHeader: number | null,
  ) => {
    setDelimiterOpt(nextDelim);
    setDecimalOpt(nextDec);
    setHeaderOverride(nextHeader);
    if (!rawText) return;
    const result = parseCargoCsv(rawText, {
      delimiter: nextDelim,
      decimalSeparator: nextDec,
      headerRowIndexOverride: nextHeader,
    });
    setColumnMap(createDefaultColumnMap(result, docType));
    setCustomColumnMap({});
    setPreviewPage(1);
  };

  const handleMapChange = (colIndex: number, targetValue: string) => {
    if (targetValue === '__custom__') {
      setColumnMap((prev) => ({ ...prev, [colIndex]: null }));
      const colHeader = parsed?.columns.find((c) => c.index === colIndex)?.label ?? '';
      setCustomColumnMap((prev) => ({
        ...prev,
        [colIndex]: prev[colIndex] ?? { description: colHeader, unit: '' },
      }));
      setPreviewPage(1);
      return;
    }

    const targetField = (targetValue || null) as CanonicalCsvField | null;
    setCustomColumnMap((prev) => {
      if (!(colIndex in prev)) return prev;
      const next = { ...prev };
      delete next[colIndex];
      return next;
    });
    setColumnMap((prev) => {
      const next: Record<number, CanonicalCsvField | null> = { ...prev };
      if (targetField) {
        for (const [k, v] of Object.entries(next)) {
          if (v === targetField && Number(k) !== colIndex) {
            next[Number(k)] = null;
          }
        }
      }
      next[colIndex] = targetField;
      return next;
    });
    setPreviewPage(1);
  };

  const assignableFields = useMemo(() => {
    return (Object.keys(CANONICAL_FIELD_META) as CanonicalCsvField[]).filter(
      (k) => k === 'serialNo' || config.fieldClassification[k] !== 'na',
    );
  }, [config]);

  const filteredRows = useMemo(() => {
    if (!preview) return [];
    if (rowFilter === 'ready') return preview.rows.filter((r) => !r.hasError);
    if (rowFilter === 'issues') return preview.rows.filter((r) => r.hasError || r.hasWarning);
    return preview.rows;
  }, [preview, rowFilter]);

  const totalPages = Math.max(1, Math.ceil(filteredRows.length / PREVIEW_PAGE_SIZE));
  const safePage = Math.min(previewPage, totalPages);
  const pageRows = filteredRows.slice((safePage - 1) * PREVIEW_PAGE_SIZE, safePage * PREVIEW_PAGE_SIZE);

  const hasErrors = Boolean(preview && preview.errorCount > 0);
  const hasWarnings = Boolean(preview && (preview.warningRowCount > 0 || preview.globalWarnings.length > 0));
  const hasAnyIssues = hasErrors || hasWarnings;

  const handleConfirm = () => {
    if (!preview || preview.validCount === 0) {
      showToast.error('No valid cargo items to import.');
      return;
    }
    onConfirm({
      rows: preview.rows,
      mode: importMode,
      defaultPackageUnit,
      totals: preview.totals,
    });
    const skipped = preview.errorCount;
    showToast.success(
      skipped > 0
        ? `Imported ${preview.validCount} cargo items (${skipped} skipped).`
        : `Imported ${preview.validCount} cargo items.`,
      'CSV Imported',
    );
    handleClose();
  };

  if (!open) return null;

  const showMeasurementsCol = config.supportsGoodsQuantitySource;
  const showSummaryTotals =
    preview &&
    (preview.totals.packages > 0 ||
      preview.totals.grossWeightKg > 0 ||
      preview.totals.volumeCbm > 0);

  return (
    <div
      role="dialog"
      aria-modal="true"
      aria-labelledby="cargo-csv-modal-title"
      className="fixed inset-0 z-[1000] flex items-center justify-center bg-slate-900/45 p-3 sm:p-5 backdrop-blur-[2px]"
      onClick={(e) => {
        if (e.target === e.currentTarget) handleClose();
      }}
    >
      <div
        ref={dialogRef}
        className="flex max-h-[90vh] w-full max-w-4xl flex-col overflow-hidden rounded-xl border border-slate-200 bg-white shadow-2xl"
      >
        {/* Header */}
        <div className="flex items-center justify-between gap-4 border-b border-slate-200 px-5 py-4 sm:px-6">
          <div className="flex items-center gap-3 min-w-0">
            <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[#FFF8EC] text-[#B7791F]">
              <FileSpreadsheet className="h-5 w-5" />
            </div>
            <div className="min-w-0">
              <h2
                id="cargo-csv-modal-title"
                className="truncate text-base font-semibold text-[#06283A]"
              >
                Import Cargo CSV
              </h2>
              <p className="truncate text-xs text-slate-500">
                {config.label}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={handleClose}
            aria-label="Close"
            className="rounded-lg p-1.5 text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus:ring-2 focus:ring-[#06283A]/30"
          >
            <X className="h-5 w-5" />
          </button>
        </div>

        {/* Body */}
        <div className="flex-1 overflow-y-auto px-5 py-5 sm:px-6">
          {!parsed || !preview ? (
            <div className="space-y-4">
              <div
                onDragOver={(e) => {
                  e.preventDefault();
                  setIsDragging(true);
                }}
                onDragLeave={() => setIsDragging(false)}
                onDrop={(e) => {
                  e.preventDefault();
                  setIsDragging(false);
                  const f = e.dataTransfer.files?.[0];
                  if (f) loadFile(f);
                }}
                onClick={() => !isReading && fileInputRef.current?.click()}
                onKeyDown={(e) => {
                  if (!isReading && (e.key === 'Enter' || e.key === ' ')) {
                    e.preventDefault();
                    fileInputRef.current?.click();
                  }
                }}
                role="button"
                tabIndex={0}
                className={`flex flex-col items-center justify-center rounded-xl border-2 border-dashed px-6 py-14 text-center transition-colors focus:outline-none focus:ring-2 focus:ring-[#B7791F]/40 ${
                  isDragging
                    ? 'border-[#B7791F] bg-[#FFF8EC]'
                    : 'border-slate-300 bg-slate-50/60 hover:border-[#B7791F]/70 hover:bg-slate-50'
                } ${isReading ? 'cursor-wait opacity-75' : 'cursor-pointer'}`}
              >
                {isReading ? (
                  <>
                    <Loader2 className="mb-3 h-8 w-8 animate-spin text-[#06283A]" />
                    <p className="text-sm font-medium text-[#06283A]">Reading file…</p>
                  </>
                ) : (
                  <>
                    <div className="mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-white shadow-sm ring-1 ring-slate-200">
                      <Upload className="h-5 w-5 text-[#B7791F]" />
                    </div>
                    <p className="text-sm font-semibold text-[#06283A]">
                      Drop your CSV file here, or click to browse
                    </p>
                    <p className="mt-1.5 text-xs text-slate-500">
                      Accepts .csv files up to 25 MB
                    </p>
                  </>
                )}
                <input
                  ref={fileInputRef}
                  type="file"
                  accept=".csv,text/csv,text/plain"
                  className="hidden"
                  onChange={(e) => {
                    const f = e.target.files?.[0];
                    if (f) loadFile(f);
                  }}
                />
              </div>

              {fileError && (
                <div
                  role="alert"
                  className="flex items-start gap-2.5 rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-700"
                >
                  <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                  <span>{fileError}</span>
                </div>
              )}
            </div>
          ) : (
            <div className="space-y-4">
              {/* Selected File Summary Bar */}
              <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 bg-slate-50/70 px-4 py-3">
                <div className="flex items-center gap-3 min-w-0">
                  <div className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-white text-[#06283A] ring-1 ring-slate-200">
                    <FileSpreadsheet className="h-4 w-4" />
                  </div>
                  <div className="min-w-0">
                    <p className="truncate text-sm font-medium text-[#06283A]">{fileName}</p>
                    <p className="text-xs text-slate-500">
                      {formatFileSize(fileSize)} · {preview.totalRows} row{preview.totalRows === 1 ? '' : 's'}
                      {showSummaryTotals && preview.totals.packages > 0
                        ? ` · ${formatCleanNumber(preview.totals.packages, 3)} pkgs`
                        : ''}
                      {showSummaryTotals && preview.totals.grossWeightKg > 0
                        ? ` · ${formatCleanNumber(preview.totals.grossWeightKg, 3)} KGS`
                        : ''}
                      {showSummaryTotals && preview.totals.volumeCbm > 0
                        ? ` · ${formatCleanNumber(preview.totals.volumeCbm, 3)} CBM`
                        : ''}
                    </p>
                  </div>
                </div>
                <button
                  type="button"
                  onClick={resetState}
                  className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-[#06283A]/20"
                >
                  Change file
                </button>
              </div>

              {/* Compact Options Row */}
              <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="flex flex-wrap items-end gap-3">
                  <div>
                    <label className="mb-1 block text-xs font-medium text-slate-600">
                      Import option
                    </label>
                    <div
                      role="radiogroup"
                      aria-label="Import option"
                      className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5"
                    >
                      {(
                        [
                          { id: 'replace', label: 'Replace existing' },
                          { id: 'append', label: 'Append' },
                        ] as { id: ImportMode; label: string }[]
                      ).map((opt) => {
                        const active = importMode === opt.id;
                        return (
                          <button
                            key={opt.id}
                            type="button"
                            role="radio"
                            aria-checked={active}
                            onClick={() => setImportMode(opt.id)}
                            className={`rounded-md px-3 py-1.5 text-xs font-medium transition-colors focus:outline-none focus:ring-2 focus:ring-[#06283A]/25 ${
                              active
                                ? 'bg-white text-[#06283A] shadow-sm ring-1 ring-slate-200'
                                : 'text-slate-600 hover:text-slate-900'
                            }`}
                          >
                            {opt.label}
                          </button>
                        );
                      })}
                    </div>
                  </div>

                  {config.supportsDefaultPackageUnit && (
                    <div>
                      <label
                        htmlFor="csv-default-pkg-unit"
                        className="mb-1 block text-xs font-medium text-slate-600"
                      >
                        Package unit (optional)
                      </label>
                      <select
                        id="csv-default-pkg-unit"
                        value={defaultPackageUnit}
                        onChange={(e) => setDefaultPackageUnit(e.target.value)}
                        className="h-[34px] rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-[#06283A] focus:border-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#06283A]/15"
                      >
                        <option value="">Leave blank</option>
                        {WEBSITE_PACKAGE_UNITS.map((u) => (
                          <option key={u} value={u}>
                            {u}
                          </option>
                        ))}
                      </select>
                    </div>
                  )}
                </div>

                <button
                  type="button"
                  onClick={() => setShowColumnAdjust((v) => !v)}
                  aria-expanded={showColumnAdjust}
                  className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-50 focus:outline-none focus:ring-2 focus:ring-[#06283A]/20"
                >
                  <SlidersHorizontal className="h-3.5 w-3.5" />
                  Adjust columns
                  {showColumnAdjust ? (
                    <ChevronUp className="h-3.5 w-3.5 text-slate-400" />
                  ) : (
                    <ChevronDown className="h-3.5 w-3.5 text-slate-400" />
                  )}
                </button>
              </div>

              {/* Collapsible Column Mapping & File Settings */}
              {showColumnAdjust && (
                <div className="space-y-3 rounded-lg border border-slate-200 bg-slate-50/50 p-4">
                  <div className="flex flex-wrap gap-3">
                    <label className="text-xs text-slate-600">
                      <span className="mb-1 block font-medium">Separator</span>
                      <select
                        value={delimiterOpt}
                        onChange={(e) => reparseAndRemap(e.target.value as DelimiterOption, decimalOpt, headerOverride)}
                        className="h-8 rounded-md border border-slate-200 bg-white px-2 text-xs text-[#06283A] focus:border-[#06283A] focus:outline-none"
                      >
                        <option value="auto">Auto</option>
                        <option value=";">Semicolon (;)</option>
                        <option value=",">Comma (,)</option>
                        <option value={'\t'}>Tab</option>
                      </select>
                    </label>
                    <label className="text-xs text-slate-600">
                      <span className="mb-1 block font-medium">Decimal mark</span>
                      <select
                        value={decimalOpt}
                        onChange={(e) => reparseAndRemap(delimiterOpt, e.target.value as DecimalSeparatorOption, headerOverride)}
                        className="h-8 rounded-md border border-slate-200 bg-white px-2 text-xs text-[#06283A] focus:border-[#06283A] focus:outline-none"
                      >
                        <option value="auto">Auto</option>
                        <option value=",">Comma (1,50)</option>
                        <option value=".">Dot (1.50)</option>
                      </select>
                    </label>
                    <label className="text-xs text-slate-600">
                      <span className="mb-1 block font-medium">Header row</span>
                      <select
                        value={headerOverride === null ? 'auto' : String(headerOverride)}
                        onChange={(e) =>
                          reparseAndRemap(
                            delimiterOpt,
                            decimalOpt,
                            e.target.value === 'auto' ? null : Number(e.target.value),
                          )
                        }
                        className="h-8 rounded-md border border-slate-200 bg-white px-2 text-xs text-[#06283A] focus:border-[#06283A] focus:outline-none"
                      >
                        <option value="auto">Auto (Row {parsed.headerSourceRowNumber})</option>
                        {Array.from({ length: Math.min(10, parsed.rawNonEmptyCount) }).map((_, idx) => (
                          <option key={idx} value={String(idx)}>
                            Row {idx + 1}
                          </option>
                        ))}
                      </select>
                    </label>
                  </div>

                  <div className="overflow-hidden rounded-lg border border-slate-200 bg-white">
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead>File Column</TableHead>
                          <TableHead className="hidden sm:table-cell">Example</TableHead>
                          <TableHead>Match To</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {parsed.columns.map((col) => {
                          const mapped = columnMap[col.index] ?? null;
                          const customDef = customColumnMap[col.index];
                          const isCustom = Boolean(customDef) && !mapped;
                          return (
                            <TableRow key={col.index}>
                              <TableCell className="font-medium text-[#06283A]">
                                {col.label}
                              </TableCell>
                              <TableCell className="hidden max-w-[180px] truncate text-slate-500 sm:table-cell">
                                {col.sampleValues[0] || '—'}
                              </TableCell>
                              <TableCell>
                                <div className="flex flex-col gap-1.5">
                                  <select
                                    value={isCustom ? '__custom__' : (mapped ?? '')}
                                    onChange={(e) => handleMapChange(col.index, e.target.value)}
                                    className="h-8 w-full max-w-[260px] rounded-md border border-slate-200 bg-white px-2 text-xs text-[#06283A] focus:border-[#06283A] focus:outline-none"
                                  >
                                    <option value="">Skip column</option>
                                    {assignableFields.map((f) => (
                                      <option key={f} value={f}>
                                        {CANONICAL_FIELD_META[f].label}
                                      </option>
                                    ))}
                                    {config.supportsGoodsQuantitySource && (
                                      <option value="__custom__">Custom measurement…</option>
                                    )}
                                  </select>
                                  {isCustom && (
                                    <div className="flex gap-2">
                                      <input
                                        type="text"
                                        value={customDef.description}
                                        placeholder="Name (e.g. Diameter)"
                                        onChange={(e) =>
                                          setCustomColumnMap((prev) => ({
                                            ...prev,
                                            [col.index]: { ...prev[col.index], description: e.target.value },
                                          }))
                                        }
                                        className="h-7 flex-1 rounded-md border border-slate-200 px-2 text-xs focus:border-[#06283A] focus:outline-none"
                                      />
                                      <input
                                        type="text"
                                        value={customDef.unit}
                                        placeholder="Unit"
                                        onChange={(e) =>
                                          setCustomColumnMap((prev) => ({
                                            ...prev,
                                            [col.index]: { ...prev[col.index], unit: e.target.value },
                                          }))
                                        }
                                        className="h-7 w-20 rounded-md border border-slate-200 px-2 text-xs focus:border-[#06283A] focus:outline-none"
                                      />
                                    </div>
                                  )}
                                </div>
                              </TableCell>
                            </TableRow>
                          );
                        })}
                      </TableBody>
                    </Table>
                  </div>
                </div>
              )}

              {/* Concise Status Banner (Semantic Colors Only) */}
              {hasErrors ? (
                <div
                  role="alert"
                  className="flex items-start gap-2.5 rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-800"
                >
                  <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-red-600" />
                  <span>
                    {preview.errorCount} row{preview.errorCount === 1 ? '' : 's'} have problems and will be skipped.
                    {preview.warningRowCount > 0
                      ? ` ${preview.warningRowCount} row${preview.warningRowCount === 1 ? '' : 's'} have minor warnings.`
                      : ''}
                  </span>
                </div>
              ) : hasWarnings ? (
                <div className="flex items-start gap-2.5 rounded-lg border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-800">
                  <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                  <div className="space-y-0.5">
                    {preview.warningRowCount > 0 && (
                      <p className="m-0">
                        {preview.validCount} items ready. {preview.warningRowCount} row
                        {preview.warningRowCount === 1 ? '' : 's'} have notes to double-check.
                      </p>
                    )}
                    {preview.globalWarnings.map((w, i) => (
                      <p key={i} className="m-0 text-amber-700">
                        {w}
                      </p>
                    ))}
                  </div>
                </div>
              ) : (
                <div className="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-xs text-emerald-800">
                  <CheckCircle2 className="h-4 w-4 shrink-0 text-emerald-600" />
                  <span>{preview.validCount} items ready to import.</span>
                </div>
              )}

              {/* Simple Filter Tabs (only shown when relevant) */}
              {hasAnyIssues && (
                <div className="flex items-center gap-1.5 border-b border-slate-200 pb-2">
                  {(
                    [
                      { id: 'all', label: `All (${preview.totalRows})` },
                      { id: 'ready', label: `Ready (${preview.validCount})` },
                      { id: 'issues', label: `To check (${preview.rows.filter((r) => r.hasError || r.hasWarning).length})` },
                    ] as { id: RowFilter; label: string }[]
                  ).map((tab) => (
                    <button
                      key={tab.id}
                      type="button"
                      onClick={() => {
                        setRowFilter(tab.id);
                        setPreviewPage(1);
                      }}
                      className={`rounded-md px-2.5 py-1 text-xs font-medium transition-colors focus:outline-none focus:ring-2 focus:ring-[#06283A]/20 ${
                        rowFilter === tab.id
                          ? 'bg-[#06283A] text-white'
                          : 'text-slate-600 hover:bg-slate-100'
                      }`}
                    >
                      {tab.label}
                    </button>
                  ))}
                </div>
              )}

              {/* Clean Preview Table */}
              <div className="overflow-hidden rounded-lg border border-slate-200">
                <Table>
                  <TableHeader>
                    <TableRow className="bg-slate-50">
                      <TableHead className="w-12">#</TableHead>
                      <TableHead>Description</TableHead>
                      <TableHead className="w-20 text-right">Packages</TableHead>
                      {showMeasurementsCol ? (
                        <TableHead>Quantity of Goods &amp; Units</TableHead>
                      ) : (
                        <>
                          {docType === 'certificateOfOrigin' && (
                            <TableHead className="text-right">Net Wt (KGS)</TableHead>
                          )}
                          {(docType === 'billOfLading' || docType === 'certificateOfOrigin' || docType === 'insurance') && (
                            <>
                              <TableHead className="text-right">Gross Wt (KGS)</TableHead>
                              <TableHead className="text-right">Volume (CBM)</TableHead>
                            </>
                          )}
                        </>
                      )}
                      <TableHead className="w-24">Status</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {pageRows.length === 0 ? (
                      <TableRow>
                        <TableCell colSpan={6} className="py-8 text-center text-slate-400">
                          No rows match this view.
                        </TableCell>
                      </TableRow>
                    ) : (
                      pageRows.map((row) => {
                        const pairs = showMeasurementsCol ? buildPlGoodsQuantities(row) : null;
                        const firstError = row.issues.find((i) => i.severity === 'error');
                        const firstWarn = row.issues.find((i) => i.severity === 'warning');

                        return (
                          <TableRow
                            key={row.rowIndex}
                            className={
                              row.hasError
                                ? 'bg-red-50/60 hover:bg-red-50'
                                : row.hasWarning
                                  ? 'bg-amber-50/40 hover:bg-amber-50/70'
                                  : ''
                            }
                          >
                            <TableCell className="align-top font-mono text-slate-500">
                              {row.serialNo || row.rowIndex + 1}
                            </TableCell>
                            <TableCell className="max-w-[240px] align-top">
                              <p className="m-0 whitespace-pre-line font-medium text-[#06283A]">
                                {row.descriptionOfGoods || '—'}
                              </p>
                              {(docType === 'billOfLading' || docType === 'packingList' || docType === 'certificateOfOrigin') &&
                                row.marksNumber && (
                                  <p className="m-0 mt-0.5 text-[11px] text-slate-500">
                                    {row.marksNumber}
                                    {row.packageType ? ` · ${row.packageType}` : ''}
                                  </p>
                                )}
                              {firstError && (
                                <p className="m-0 mt-1 text-[11px] text-red-700">
                                  {firstError.message}
                                </p>
                              )}
                              {!firstError && firstWarn && (
                                <p className="m-0 mt-1 text-[11px] text-amber-700">
                                  {firstWarn.message}
                                </p>
                              )}
                            </TableCell>
                            <TableCell className="align-top text-right font-mono text-slate-700">
                              {row.packageQuantity || '—'}
                            </TableCell>

                            {pairs ? (
                              <TableCell className="min-w-[240px] align-top">
                                {pairs.length === 0 ? (
                                  <span className="text-slate-400">—</span>
                                ) : (
                                  <div className="flex flex-wrap gap-x-3 gap-y-1 text-[11.5px] text-slate-700">
                                    {pairs.map((p) => (
                                      <span key={p.id} className="whitespace-nowrap">
                                        <span className="text-slate-500">{p.measurementDescription}:</span>{' '}
                                        <span className="font-mono font-medium text-[#06283A]">
                                          {p.quantityOfGoods} {p.goodsUnitMeasurement}
                                        </span>
                                      </span>
                                    ))}
                                  </div>
                                )}
                              </TableCell>
                            ) : (
                              <>
                                {docType === 'certificateOfOrigin' && (
                                  <TableCell className="align-top text-right font-mono text-slate-700">
                                    {row.netWeightKg || '—'}
                                  </TableCell>
                                )}
                                {(docType === 'billOfLading' || docType === 'certificateOfOrigin' || docType === 'insurance') && (
                                  <>
                                    <TableCell className="align-top text-right font-mono text-slate-700">
                                      {row.grossWeightKg || '—'}
                                    </TableCell>
                                    <TableCell className="align-top text-right font-mono text-slate-700">
                                      {row.volumeCbm || '—'}
                                    </TableCell>
                                  </>
                                )}
                              </>
                            )}

                            <TableCell className="align-top whitespace-nowrap">
                              {row.hasError ? (
                                <span className="inline-flex items-center gap-1 font-medium text-red-700">
                                  <AlertCircle className="h-3.5 w-3.5" />
                                  Skip
                                </span>
                              ) : row.hasWarning ? (
                                <span className="inline-flex items-center gap-1 font-medium text-amber-700">
                                  <AlertTriangle className="h-3.5 w-3.5" />
                                  Check
                                </span>
                              ) : (
                                <span className="inline-flex items-center gap-1 font-medium text-emerald-700">
                                  <CheckCircle2 className="h-3.5 w-3.5" />
                                  Ready
                                </span>
                              )}
                            </TableCell>
                          </TableRow>
                        );
                      })
                    )}
                  </TableBody>
                </Table>
              </div>

              {/* Pagination */}
              {totalPages > 1 && (
                <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                  <span>
                    Showing {(safePage - 1) * PREVIEW_PAGE_SIZE + 1}–
                    {Math.min(safePage * PREVIEW_PAGE_SIZE, filteredRows.length)} of {filteredRows.length}
                  </span>
                  <div className="flex items-center gap-2">
                    <button
                      type="button"
                      disabled={safePage <= 1}
                      onClick={() => setPreviewPage((p) => Math.max(1, p - 1))}
                      className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1 font-medium text-slate-700 transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-45"
                    >
                      <ChevronLeft className="h-3.5 w-3.5" />
                      Prev
                    </button>
                    <span>
                      {safePage} / {totalPages}
                    </span>
                    <button
                      type="button"
                      disabled={safePage >= totalPages}
                      onClick={() => setPreviewPage((p) => Math.min(totalPages, p + 1))}
                      className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1 font-medium text-slate-700 transition-colors hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-45"
                    >
                      Next
                      <ChevronRight className="h-3.5 w-3.5" />
                    </button>
                  </div>
                </div>
              )}

              {docType === 'insurance' && (
                <p className="m-0 text-xs text-slate-500">
                  Totals will fill automatically. Enter Amount Insured manually after import.
                </p>
              )}
              {existingItemCount > 0 && importMode === 'replace' && (
                <p className="m-0 text-xs text-slate-500">
                  Current {existingItemCount} item{existingItemCount === 1 ? '' : 's'} will be replaced. You can review and edit everything before saving.
                </p>
              )}
            </div>
          )}
        </div>

        {/* Footer */}
        <div className="flex items-center justify-end gap-2.5 border-t border-slate-200 bg-slate-50/70 px-5 py-3.5 sm:px-6">
          <button
            type="button"
            onClick={handleClose}
            className="rounded-lg border border-slate-200 bg-white px-4 py-2 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-[#06283A]/20"
          >
            Cancel
          </button>
          {parsed && preview && (
            <button
              type="button"
              onClick={handleConfirm}
              disabled={preview.validCount === 0}
              className="rounded-lg bg-[#06283A] px-4 py-2 text-xs font-semibold text-white transition-colors hover:bg-[#0A3D5C] focus:outline-none focus:ring-2 focus:ring-[#06283A]/40 disabled:cursor-not-allowed disabled:bg-slate-300"
            >
              {preview.validCount > 0
                ? preview.errorCount > 0
                  ? `Import ${preview.validCount} Valid Items`
                  : `Import ${preview.validCount} Items`
                : 'Import'}
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
