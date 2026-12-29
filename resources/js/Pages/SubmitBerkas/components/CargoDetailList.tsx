import React, { useEffect, useMemo, useState } from 'react';
import { AlertCircle, ChevronLeft, ChevronRight, Plus, Search, Trash2, Upload, X } from 'lucide-react';
import { Button } from '@/Components/ui/button';

interface CargoDetailListProps<T extends { id: string }> {
  title?: string;
  items: T[];
  onChange: (items: T[]) => void;
  createEmptyItem: () => T;
  renderItem: (item: T, index: number, update: (patch: Partial<T>) => void) => React.ReactNode;
  addLabel?: string;
  readOnly?: boolean;
  /** Optional handler to open the CSV import modal from the header. */
  onImportCsv?: () => void;
  importCsvLabel?: string;
  /** Optional summary strip displayed below the header (e.g. totals for Packing List). */
  summarySlot?: React.ReactNode;
  /** Paginate items when the list exceeds this size (keeps 136+ row imports responsive). */
  pageSize?: number;
  /** Optional indices (0-based) with validation errors so users can jump straight to them. */
  issueIndices?: Set<number>;
  /** Optional custom search text extractor; defaults to marksNumber/description/type/brand. */
  getSearchText?: (item: T) => string;
}

function defaultSearchText(item: unknown): string {
  if (!item || typeof item !== 'object') return '';
  const rec = item as Record<string, unknown>;
  return [
    rec.marksNumber,
    rec.descriptionOfGoods,
    rec.description,
    rec.type,
    rec.brand,
    rec.remark,
    rec.packageType,
  ]
    .filter((v) => typeof v === 'string' && v.trim() !== '')
    .join(' ')
    .toLowerCase();
}

export function CargoDetailList<T extends { id: string }>({
  title = 'Cargo Detail',
  items,
  onChange,
  createEmptyItem,
  renderItem,
  addLabel = 'Add Cargo',
  readOnly = false,
  onImportCsv,
  importCsvLabel = 'Import CSV',
  summarySlot,
  pageSize = 20,
  issueIndices,
  getSearchText,
}: CargoDetailListProps<T>) {
  const [page, setPage] = useState(1);
  const [searchQuery, setSearchQuery] = useState('');
  const [onlyIssues, setOnlyIssues] = useState(false);

  const issueCount = issueIndices?.size ?? 0;

  useEffect(() => {
    if (issueCount === 0 && onlyIssues) {
      setOnlyIssues(false);
    }
  }, [issueCount, onlyIssues]);

  const indexedItems = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    const result: Array<{ item: T; index: number }> = [];
    for (let i = 0; i < items.length; i++) {
      if (onlyIssues && !(issueIndices?.has(i))) continue;
      if (q) {
        const haystack = getSearchText
          ? getSearchText(items[i]).toLowerCase()
          : defaultSearchText(items[i]);
        if (!haystack.includes(q)) continue;
      }
      result.push({ item: items[i], index: i });
    }
    return result;
  }, [items, searchQuery, onlyIssues, issueIndices, getSearchText]);

  const shouldPaginate = indexedItems.length > pageSize;
  const totalPages = Math.max(1, shouldPaginate ? Math.ceil(indexedItems.length / pageSize) : 1);

  useEffect(() => {
    if (page > totalPages) {
      setPage(totalPages);
    }
  }, [page, totalPages]);

  const startIndex = shouldPaginate ? (page - 1) * pageSize : 0;
  const visibleEntries = shouldPaginate
    ? indexedItems.slice(startIndex, startIndex + pageSize)
    : indexedItems;

  const showFilterBar = items.length > 5 || issueCount > 0;

  const addItem = () => {
    if (readOnly) return;
    const next = [...items, createEmptyItem()];
    onChange(next);
    setSearchQuery('');
    setOnlyIssues(false);
    if (next.length > pageSize) {
      setPage(Math.ceil(next.length / pageSize));
    }
  };

  const removeItem = (id: string) => {
    if (readOnly) return;
    onChange(items.filter((item) => item.id !== id));
  };

  const updateItem = (id: string, patch: Partial<T>) => {
    if (readOnly) return;
    onChange(items.map((item) => (item.id === id ? { ...item, ...patch } : item)));
  };

  return (
    <div style={{ background: '#fff', borderRadius: 12, border: '1px solid #E5E7EB', padding: 20 }}>
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: 12,
          flexWrap: 'wrap',
          marginBottom: summarySlot || showFilterBar ? 12 : 16,
        }}
      >
        <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
          <p style={{ fontFamily: 'Poppins, sans-serif', fontWeight: 600, fontSize: 15, color: '#06283A', margin: 0 }}>
            {title}
          </p>
          {items.length > 0 && (
            <span
              style={{
                fontSize: 11,
                fontWeight: 600,
                color: '#475569',
                background: '#F1F5F9',
                borderRadius: 999,
                padding: '2px 9px',
              }}
            >
              {items.length} item{items.length === 1 ? '' : 's'}
            </span>
          )}
        </div>

        {!readOnly && onImportCsv && (
          <Button variant="outline" size="sm" onClick={onImportCsv}>
            <Upload className="text-[#B7791F]" />
            {importCsvLabel}
          </Button>
        )}
      </div>

      {summarySlot && <div style={{ marginBottom: 14 }}>{summarySlot}</div>}

      {showFilterBar && (
        <div
          style={{
            display: 'flex',
            alignItems: 'center',
            gap: 10,
            flexWrap: 'wrap',
            marginBottom: 14,
          }}
        >
          <div style={{ position: 'relative', flex: '1 1 240px', minWidth: 200 }}>
            <Search
              size={15}
              style={{
                position: 'absolute',
                left: 11,
                top: '50%',
                transform: 'translateY(-50%)',
                color: '#94A3B8',
                pointerEvents: 'none',
              }}
            />
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => {
                setSearchQuery(e.target.value);
                setPage(1);
              }}
              placeholder="Cari nomor marking, deskripsi, tipe, atau merek..."
              style={{
                width: '100%',
                padding: '8px 32px 8px 34px',
                borderRadius: 8,
                border: '1px solid #CBD5E1',
                fontSize: 12.5,
                color: '#06283A',
                background: '#F8FAFC',
                outline: 'none',
              }}
            />
            {searchQuery && (
              <button
                type="button"
                aria-label="Hapus pencarian"
                onClick={() => {
                  setSearchQuery('');
                  setPage(1);
                }}
                style={{
                  position: 'absolute',
                  right: 8,
                  top: '50%',
                  transform: 'translateY(-50%)',
                  border: 'none',
                  background: 'transparent',
                  color: '#64748B',
                  cursor: 'pointer',
                  padding: 2,
                  display: 'flex',
                }}
              >
                <X size={14} />
              </button>
            )}
          </div>

          {issueCount > 0 && (
            <button
              type="button"
              onClick={() => {
                setOnlyIssues((prev) => !prev);
                setPage(1);
              }}
              style={{
                display: 'inline-flex',
                alignItems: 'center',
                gap: 6,
                padding: '7px 12px',
                borderRadius: 8,
                border: onlyIssues ? '1px solid #DC2626' : '1px solid #FECACA',
                background: onlyIssues ? '#DC2626' : '#FEF2F2',
                color: onlyIssues ? '#fff' : '#B91C1C',
                fontSize: 12,
                fontWeight: 600,
                cursor: 'pointer',
              }}
            >
              <AlertCircle size={14} />
              Perlu dilengkapi ({issueCount})
            </button>
          )}
        </div>
      )}

      {visibleEntries.length === 0 ? (
        <div
          style={{
            padding: '24px 16px',
            textAlign: 'center',
            borderRadius: 10,
            border: '1px dashed #CBD5E1',
            background: '#F8FAFC',
            fontSize: 12.5,
            color: '#64748B',
          }}
        >
          Tidak ada item barang yang cocok dengan filter pencarian.
        </div>
      ) : (
        <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          {visibleEntries.map(({ item, index }) => (
            <div
              key={item.id}
              style={{
                border: issueIndices?.has(index) ? '1px solid #FCA5A5' : '1px solid #E2E8F0',
                borderRadius: 10,
                padding: 16,
                background: '#FAFBFC',
              }}
            >
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 12 }}>
                <span style={{ fontSize: 12, fontWeight: 600, color: '#6B7280' }}>Cargo Item {index + 1}</span>
                {!readOnly && items.length > 1 && (
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => removeItem(item.id)}
                    className="h-7 px-2 text-red-600 hover:bg-red-50 hover:text-red-700"
                  >
                    <Trash2 />
                    Delete Item
                  </Button>
                )}
              </div>

              {renderItem(item, index, (patch) => updateItem(item.id, patch))}
            </div>
          ))}
        </div>
      )}

      {shouldPaginate && (
        <div
          style={{
            marginTop: 14,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
            flexWrap: 'wrap',
            gap: 10,
            padding: '10px 12px',
            background: '#F8FAFC',
            borderRadius: 8,
            border: '1px solid #E2E8F0',
            fontSize: 12,
            color: '#475569',
          }}
        >
          <span>
            Showing {startIndex + 1}–{Math.min(startIndex + pageSize, indexedItems.length)} of {indexedItems.length} cargo items
            {indexedItems.length !== items.length ? ` (filtered from ${items.length})` : ''}
          </span>
          <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
            <Button
              variant="outline"
              size="sm"
              disabled={page <= 1}
              onClick={() => setPage((p) => Math.max(1, p - 1))}
            >
              <ChevronLeft /> Prev
            </Button>
            <span>
              Page {page} / {totalPages}
            </span>
            <Button
              variant="outline"
              size="sm"
              disabled={page >= totalPages}
              onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
            >
              Next <ChevronRight />
            </Button>
          </div>
        </div>
      )}

      {!readOnly && (
        <Button
          variant="outline"
          onClick={addItem}
          className="mt-3.5 border-dashed border-[#B7791F] bg-[#FFF8EC] text-[#B7791F] hover:bg-[#FFF1D0] hover:border-[#9C6518]"
        >
          <Plus />
          {addLabel}
        </Button>
      )}
    </div>
  );
}