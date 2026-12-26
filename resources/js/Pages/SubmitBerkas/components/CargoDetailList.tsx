import React, { useEffect, useState } from 'react';
import { ChevronLeft, ChevronRight, Plus, Trash2, Upload } from 'lucide-react';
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
}: CargoDetailListProps<T>) {
  const [page, setPage] = useState(1);

  const shouldPaginate = items.length > pageSize;
  const totalPages = shouldPaginate ? Math.ceil(items.length / pageSize) : 1;

  useEffect(() => {
    if (page > totalPages) {
      setPage(totalPages);
    }
  }, [page, totalPages]);

  const startIndex = shouldPaginate ? (page - 1) * pageSize : 0;
  const visibleItems = shouldPaginate ? items.slice(startIndex, startIndex + pageSize) : items;

  const addItem = () => {
    if (readOnly) return;
    const next = [...items, createEmptyItem()];
    onChange(next);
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
          marginBottom: summarySlot ? 12 : 16,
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

      <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
        {visibleItems.map((item, offset) => {
          const index = startIndex + offset;
          return (
            <div
              key={item.id}
              style={{
                border: '1px solid #E2E8F0',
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
          );
        })}
      </div>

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
            Showing {startIndex + 1}–{Math.min(startIndex + pageSize, items.length)} of {items.length} cargo items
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