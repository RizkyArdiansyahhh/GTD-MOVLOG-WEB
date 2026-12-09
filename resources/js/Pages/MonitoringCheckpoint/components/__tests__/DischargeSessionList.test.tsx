import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import DischargeSessionList from '../DischargeSessionList';

test('DischargeSessionList renders OPEN, CLOSED, voided, modified items, late_upload, and legacy notes', () => {
  const html = renderToStaticMarkup(
    React.createElement(DischargeSessionList, {
      onOpenLightbox: () => {},
      data: {
        bongkar_status: 'IN_PROGRESS',
        can_finish_bongkar: true,
        can_reopen_bongkar: false,
        total_quantity: 22.5,
        sessions: [
          {
            id: 'ds-1',
            session_number: 1,
            status: 'CLOSED',
            is_voided: false,
            source: 'session_api',
            version: 2,
            started_at: '2026-12-09T10:00:00Z',
            ended_at: '2026-12-09T11:00:00Z',
            notes: 'Sesi 1 selesai',
            total_quantity: 12.5,
            opened_by: { id: 'u1', name: 'PIC A' },
            closed_by: { id: 'u1', name: 'PIC A' },
            updated_by: null,
            voided_at: null,
            voided_by: null,
            void_reason: null,
            reopened_at: null,
            reopened_by: null,
            reopen_reason: null,
            summary: [{ packing_list_item_id: 'p1', item_name: 'Coal Bulk', unit: 'TON', total_quantity: 12.5 }],
            items: [
              {
                id: 'l1',
                packing_list_item_id: 'p1',
                item_name: 'Coal Bulk',
                measure_type: 'BULK',
                quantity: 10,
                unit: 'TON',
                notes: null,
                reported_at: null,
                reported_by: 'PIC A',
                voided_at: '2026-12-09T10:30:00Z',
                void_reason: 'diubah',
                replaced_by_log_id: 'l2',
                is_modified: true,
              },
              {
                id: 'l2',
                packing_list_item_id: 'p1',
                item_name: 'Coal Bulk',
                measure_type: 'BULK',
                quantity: 12.5,
                unit: 'TON',
                notes: null,
                reported_at: null,
                reported_by: 'PIC A',
                voided_at: null,
                void_reason: null,
                replaced_by_log_id: null,
                is_modified: false,
              },
            ],
            photos: [
              {
                id: 'ph1',
                field_key: 'foto_progress_bongkar',
                photo_url: '/storage/late.jpg',
                caption: 'Foto susulan',
                taken_at: null,
                late_upload: true,
              },
            ],
          },
          {
            id: 'ds-2',
            session_number: 2,
            status: 'OPEN',
            is_voided: true,
            source: 'session_api',
            version: 2,
            started_at: '2026-12-09T12:00:00Z',
            ended_at: null,
            notes: null,
            total_quantity: 0,
            opened_by: { id: 'u2', name: 'PIC B' },
            closed_by: null,
            updated_by: null,
            voided_at: '2026-12-09T12:10:00Z',
            voided_by: { id: 'u2', name: 'PIC B' },
            void_reason: 'Salah input tongkang',
            reopened_at: null,
            reopened_by: null,
            reopen_reason: null,
            summary: [],
            items: [],
            photos: [],
          },
        ],
        legacy_notes: {
          label: 'Catatan Sebelumnya (Legacy)',
          total_quantity: 10,
          items: [],
          photos: [],
        },
      },
    }),
  );

  assert.match(html, /Dalam Proses/);
  assert.match(html, /Sesi #1/);
  assert.match(html, /CLOSED/);
  assert.match(html, /Sesi #2/);
  assert.match(html, /Dibatalkan/);
  assert.match(html, /diubah/);
  assert.match(html, /Susulan/);
  assert.match(html, /Catatan Sebelumnya \(Legacy\)/);
});
