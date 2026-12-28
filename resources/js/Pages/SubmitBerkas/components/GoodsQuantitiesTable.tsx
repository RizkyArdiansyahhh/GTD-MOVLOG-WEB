import React from 'react';
import { Plus, Trash2 } from 'lucide-react';
import type { GoodsQuantityItem } from '../types/SubmitBerkas';
import {
  findDuplicateGoodsQuantityIds,
  MEASUREMENT_TYPE_REGISTRY,
  WEBSITE_GOODS_UNITS,
} from '../utils/cargoCsvMapping';

const KNOWN_MEASUREMENT_KEYS = new Set(MEASUREMENT_TYPE_REGISTRY.map((m) => m.key));
const KNOWN_GOODS_UNITS = new Set<string>(WEBSITE_GOODS_UNITS);

const controlStyle: React.CSSProperties = {
  width: '100%',
  height: 34,
  border: '1px solid #E2E8F0',
  borderRadius: 8,
  padding: '0 10px',
  fontSize: 12,
  color: '#06283A',
  background: '#fff',
  boxSizing: 'border-box',
};

function makeMeasurementId(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `gq-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

interface GoodsQuantitiesTableProps {
  entries: GoodsQuantityItem[];
  readOnly?: boolean;
  onChange: (next: GoodsQuantityItem[]) => void;
  helperText?: string;
}

export function GoodsQuantitiesTable({
  entries,
  readOnly = false,
  onChange,
  helperText = 'Quantity and unit for each measurement.',
}: GoodsQuantitiesTableProps) {
  const dupIds = findDuplicateGoodsQuantityIds(entries);

  const updateEntry = (entryId: string, patch: Partial<GoodsQuantityItem>) => {
    if (readOnly) return;
    onChange(entries.map((m) => (m.id === entryId ? { ...m, ...patch } : m)));
  };

  const addEntry = () => {
    if (readOnly) return;
    onChange([
      ...entries,
      {
        id: makeMeasurementId(),
        measurementType: 'custom',
        measurementDescription: '',
        quantityOfGoods: '',
        goodsUnitMeasurement: '',
      },
    ]);
  };

  const removeEntry = (entryId: string) => {
    if (readOnly) return;
    onChange(entries.filter((m) => m.id !== entryId));
  };

  return (
    <div
      style={{
        marginTop: 4,
        padding: 14,
        borderRadius: 10,
        border: '1px solid #E2E8F0',
        background: '#fff',
      }}
    >
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'space-between',
          flexWrap: 'wrap',
          gap: 8,
          marginBottom: 10,
        }}
      >
        <div>
          <span style={{ fontSize: 12.5, fontWeight: 700, color: '#06283A' }}>
            Quantity of Goods &amp; Unit Measurements ({entries.length})
          </span>
          <span style={{ display: 'block', fontSize: 11, color: '#64748B', marginTop: 1 }}>
            {helperText}
          </span>
        </div>
        {!readOnly && (
          <button
            type="button"
            onClick={addEntry}
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              gap: 4,
              padding: '6px 12px',
              borderRadius: 7,
              border: '1px dashed #B7791F',
              background: '#FFF8EC',
              color: '#B7791F',
              fontSize: 11.5,
              fontWeight: 600,
              cursor: 'pointer',
            }}
          >
            <Plus size={12} />
            Add Measurement
          </button>
        )}
      </div>

      {entries.length === 0 ? (
        <div
          style={{
            padding: '12px 10px',
            fontSize: 12,
            color: '#94A3B8',
            textAlign: 'center',
            border: '1px dashed #E2E8F0',
            borderRadius: 8,
          }}
        >
          No measurements added yet. Import a CSV or click &ldquo;Add Measurement&rdquo;.
        </div>
      ) : (
        <div style={{ overflowX: 'auto' }}>
          <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: 12, minWidth: 580 }}>
            <thead>
              <tr style={{ background: '#F8FAFC', borderBottom: '1px solid #E2E8F0', textAlign: 'left', color: '#475569' }}>
                <th style={{ padding: '7px 8px', fontWeight: 600, width: '38%' }}>Measurement Description</th>
                <th style={{ padding: '7px 8px', fontWeight: 600, width: '26%' }}>Quantity of Goods</th>
                <th style={{ padding: '7px 8px', fontWeight: 600, width: '28%' }}>Goods Unit Measurement</th>
                {!readOnly && <th style={{ padding: '7px 8px', width: '8%' }} />}
              </tr>
            </thead>
            <tbody>
              {entries.map((entry) => {
                const isDup = dupIds.has(entry.id);
                const isCustomType =
                  entry.measurementType === 'custom' || !KNOWN_MEASUREMENT_KEYS.has(entry.measurementType);
                const isCustomUnit =
                  entry.goodsUnitMeasurement !== '' && !KNOWN_GOODS_UNITS.has(entry.goodsUnitMeasurement);

                return (
                  <tr
                    key={entry.id}
                    style={{
                      borderBottom: '1px solid #F1F5F9',
                      background: isDup ? '#FFFBEB' : '#fff',
                      verticalAlign: 'top',
                    }}
                  >
                    <td style={{ padding: '8px 6px' }}>
                      <select
                        value={isCustomType ? 'custom' : entry.measurementType}
                        disabled={readOnly}
                        onChange={(e) => {
                          const val = e.target.value;
                          if (val === 'custom') {
                            updateEntry(entry.id, {
                              measurementType: 'custom',
                              measurementDescription: isCustomType ? entry.measurementDescription : '',
                            });
                          } else {
                            const def = MEASUREMENT_TYPE_REGISTRY.find((m) => m.key === val);
                            updateEntry(entry.id, {
                              measurementType: val,
                              measurementDescription: def?.description ?? val,
                              goodsUnitMeasurement: entry.goodsUnitMeasurement || def?.defaultUnits[0] || '',
                            });
                          }
                        }}
                        style={{
                          ...controlStyle,
                          background: readOnly ? '#F8FAFB' : '#fff',
                          color: readOnly ? '#4B5563' : '#06283A',
                          cursor: readOnly ? 'default' : 'pointer',
                        }}
                      >
                        {MEASUREMENT_TYPE_REGISTRY.map((def) => (
                          <option key={def.key} value={def.key}>
                            {def.description}
                          </option>
                        ))}
                        <option value="custom">Custom…</option>
                      </select>
                      {isCustomType && (
                        <input
                          type="text"
                          value={entry.measurementDescription}
                          readOnly={readOnly}
                          disabled={readOnly}
                          placeholder="e.g. Diameter, Area"
                          onChange={(e) =>
                            updateEntry(entry.id, { measurementDescription: e.target.value })
                          }
                          style={{
                            ...controlStyle,
                            height: 30,
                            fontSize: 11.5,
                            marginTop: 5,
                            background: readOnly ? '#F8FAFB' : '#fff',
                            color: readOnly ? '#4B5563' : '#06283A',
                            cursor: readOnly ? 'default' : 'text',
                          }}
                        />
                      )}
                      {isDup && (
                        <div style={{ fontSize: 10.5, color: '#B45309', marginTop: 3 }}>
                          Duplicate type &amp; unit on this item.
                        </div>
                      )}
                    </td>

                    <td style={{ padding: '8px 6px' }}>
                      <input
                        type="text"
                        inputMode="decimal"
                        value={entry.quantityOfGoods}
                        readOnly={readOnly}
                        disabled={readOnly}
                        placeholder="0"
                        onChange={(e) => {
                          let cleaned = e.target.value.replace(/[^0-9.]/g, '');
                          const firstDot = cleaned.indexOf('.');
                          if (firstDot !== -1) {
                            cleaned =
                              cleaned.slice(0, firstDot + 1) +
                              cleaned.slice(firstDot + 1).replace(/\./g, '');
                          }
                          updateEntry(entry.id, { quantityOfGoods: cleaned });
                        }}
                        style={{
                          ...controlStyle,
                          fontFamily: 'monospace',
                          background: readOnly ? '#F8FAFB' : '#fff',
                          color: readOnly ? '#4B5563' : '#06283A',
                          cursor: readOnly ? 'default' : 'text',
                        }}
                      />
                    </td>

                    <td style={{ padding: '8px 6px' }}>
                      <select
                        value={isCustomUnit ? '__custom__' : entry.goodsUnitMeasurement}
                        disabled={readOnly}
                        onChange={(e) => {
                          const val = e.target.value;
                          if (val === '__custom__') {
                            updateEntry(entry.id, {
                              goodsUnitMeasurement: isCustomUnit ? entry.goodsUnitMeasurement : 'CUSTOM',
                            });
                          } else {
                            updateEntry(entry.id, { goodsUnitMeasurement: val });
                          }
                        }}
                        style={{
                          ...controlStyle,
                          background: readOnly ? '#F8FAFB' : '#fff',
                          color: readOnly ? '#4B5563' : '#06283A',
                          cursor: readOnly ? 'default' : 'pointer',
                        }}
                      >
                        <option value="">Select Unit</option>
                        {WEBSITE_GOODS_UNITS.map((u) => (
                          <option key={u} value={u}>
                            {u}
                          </option>
                        ))}
                        <option value="__custom__">Custom…</option>
                      </select>
                      {isCustomUnit && (
                        <input
                          type="text"
                          value={entry.goodsUnitMeasurement}
                          readOnly={readOnly}
                          disabled={readOnly}
                          placeholder="Unit code"
                          onChange={(e) =>
                            updateEntry(entry.id, { goodsUnitMeasurement: e.target.value })
                          }
                          style={{
                            ...controlStyle,
                            height: 30,
                            fontSize: 11.5,
                            marginTop: 5,
                            background: readOnly ? '#F8FAFB' : '#fff',
                            color: readOnly ? '#4B5563' : '#06283A',
                            cursor: readOnly ? 'default' : 'text',
                          }}
                        />
                      )}
                    </td>

                    {!readOnly && (
                      <td style={{ padding: '8px 6px', textAlign: 'right' }}>
                        <button
                          type="button"
                          onClick={() => removeEntry(entry.id)}
                          aria-label="Remove measurement"
                          style={{
                            height: 34,
                            padding: '0 9px',
                            borderRadius: 7,
                            border: '1px solid #FECACA',
                            background: '#FEF2F2',
                            color: '#DC2626',
                            cursor: 'pointer',
                            display: 'inline-flex',
                            alignItems: 'center',
                          }}
                        >
                          <Trash2 size={13} />
                        </button>
                      </td>
                    )}
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
