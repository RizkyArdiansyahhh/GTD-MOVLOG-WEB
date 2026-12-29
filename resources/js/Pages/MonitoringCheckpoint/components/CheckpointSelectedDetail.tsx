import React, { useState, useEffect } from "react";
import {
  ChevronLeft,
  ChevronRight,
  ChevronDown,
  Download,
  X,
} from "lucide-react";
import { Button } from "@/Components/ui/button";
import type {
  CheckpointStepView,
  CheckpointLatestReport,
  CheckpointReportPhoto,
} from "../types/MonitoringCheckpoint";
import DischargeSessionList from "./DischargeSessionList";

interface CheckpointSelectedDetailProps {
  step: CheckpointStepView;
  totalSteps: number;
  onPrevStep: () => void;
  onNextStep: () => void;
  hasPrev: boolean;
  hasNext: boolean;
}

/* ─────────────────────────────── helpers ── */

const ACTION_TITLES: Record<string, string> = {
  persiapan_kapal: "Persiapan Kapal & Equipment",
  ciqp: "CIQP Clearance",
  perjalanan_pbm: "Perjalanan PBM",
  discharge_equipment: "Discharge Equipment",
  kargo_mv: "Kargo on MV",
  sandar_longside: "Sandar Longside",
  bongkar_mv: "Bongkar MV ke Tongkang",
  lashing: "Pemeriksaan Lashing",
  cast_off: "Cast Off Tongkang",
  jadwal_sandar: "Jadwal Sandar Pelindo",
  berthing: "Berthing & Proses Sandar",
  discharge_port: "Discharge di Pelabuhan",
  storage: "Cargo Temporary Storage",
  persiapan_port: "Persiapan Port & Equipment",
  detail_kendaraan: "Detail Kendaraan & Driver",
  vehicle: "Detail Kendaraan & Driver",
  muat_barang: "Muat Barang",
  cargo: "Muat Barang",
  truk_berangkat: "Truk Berangkat",
  surat_jalan: "Surat Jalan",
  penerimaan_site: "Penerimaan di Site",
  site_delivery: "Penerimaan di Site",
  dokumentasi: "Dokumentasi",
  documentation: "Dokumentasi",
  dokumen: "Dokumen Pengiriman",
};

function formatActionTitle(key: string): string {
  if (ACTION_TITLES[key]) return ACTION_TITLES[key];
  return key.replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase());
}

function formatFieldValue(raw: unknown): string {
  if (raw === null || raw === undefined) return "";
  if (typeof raw === "string" && raw.trim().startsWith("[")) {
    try {
      const parsed = JSON.parse(raw);
      if (Array.isArray(parsed)) {
        return formatFieldValue(parsed);
      }
    } catch {
      // fall through
    }
  }
  if (Array.isArray(raw)) {
    return raw
      .map((v) => {
        if (v && typeof v === "object" && "item_name" in (v as Record<string, unknown>)) {
          const obj = v as Record<string, unknown>;
          const name = String(obj.item_name ?? "").trim();
          const qty = obj.quantity !== undefined ? String(obj.quantity) : "";
          const unit = obj.unit ? ` ${String(obj.unit)}` : "";
          return name ? `${name} (${qty}${unit})`.trim() : "";
        }
        return String(v ?? "").trim();
      })
      .filter(Boolean)
      .join(", ");
  }
  if (typeof raw === "object") {
    const obj = raw as Record<string, unknown>;
    if ("checked" in obj) {
      const ts = obj.timestamp ?? obj.event_at ?? obj.time;
      const rawLat = obj.latitude ?? obj.lat;
      const rawLng = obj.longitude ?? obj.lng;
      const latNum = typeof rawLat === "number" ? rawLat : Number(rawLat);
      const lngNum = typeof rawLng === "number" ? rawLng : Number(rawLng);
      const gpsPart =
        rawLat != null &&
        rawLng != null &&
        !Number.isNaN(latNum) &&
        !Number.isNaN(lngNum)
          ? `GPS: ${latNum.toFixed(5)}, ${lngNum.toFixed(5)}`
          : null;

      if (obj.checked) {
        const parts = ["Terkonfirmasi"];
        if (typeof ts === "string" && ts) {
          try {
            const formatted = new Date(ts).toLocaleString("id-ID", {
              day: "numeric",
              month: "short",
              hour: "2-digit",
              minute: "2-digit",
            });
            parts.push(formatted);
          } catch {
            // ignore invalid date
          }
        }
        if (gpsPart) {
          parts.push(gpsPart);
        }
        return parts.join(" · ");
      }
      return "Belum dikonfirmasi";
    }
    return JSON.stringify(obj);
  }
  const str = String(raw).trim();
  if (!str) return "";
  if (
    (str.startsWith("[") && str.endsWith("]")) ||
    (str.startsWith("{") && str.endsWith("}"))
  ) {
    try {
      const parsed = JSON.parse(str);
      return formatFieldValue(parsed);
    } catch {
      return str;
    }
  }
  if (/^\d{4}-\d{2}-\d{2}$/.test(str.trim())) {
    const [y, m, d] = str.trim().split("-");
    return `${d}/${m}/${y}`;
  }
  return str;
}

function statusLabel(raw: string): string {
  const s = raw.toLowerCase();
  if (s === "completed" || s === "selesai") return "Selesai";
  if (s === "cleared") return "Cleared";
  if (s === "rejected" || s === "ditolak") return "Ditolak";
  if (s === "in_progress" || s === "aktif" || s === "draft" || s === "partial")
    return "Berlangsung";
  return "Menunggu";
}

function statusVariant(raw: string): "done" | "active" | "error" | "idle" {
  const s = raw.toLowerCase();
  if (s === "completed" || s === "selesai" || s === "cleared") return "done";
  if (s === "rejected" || s === "ditolak") return "error";
  if (s === "in_progress" || s === "aktif" || s === "draft" || s === "partial")
    return "active";
  return "idle";
}

/* ─────────────────────────────── status pill ── */

function StatusPill({
  raw,
  customLabel,
}: {
  raw: string;
  customLabel?: string;
}) {
  const v = statusVariant(raw);
  const label = customLabel ?? statusLabel(raw);
  const cls =
    v === "done"
      ? "bg-[#06283A] text-white border border-[#06283A]"
      : v === "error"
        ? "bg-red-50 text-red-700 border border-red-300"
        : v === "active"
          ? "bg-amber-50 text-amber-900 border border-amber-300"
          : "bg-slate-100 text-slate-700 border border-slate-300";
  const dotCls =
    v === "done"
      ? "bg-white"
      : v === "error"
        ? "bg-red-500"
        : v === "active"
          ? "bg-amber-500"
          : "bg-slate-500";
  return (
    <span
      className={`inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[10.5px] font-semibold ${cls}`}
    >
      <span className={`h-1.5 w-1.5 rounded-full ${dotCls}`} />
      {label}
    </span>
  );
}

/* ─────────────────── template & section resolution ── */

interface SnapshotField {
  key?: string;
  field_key?: string;
  label: string;
  required?: boolean;
  is_required?: boolean;
  field_type?: string;
  input_type?: string;
  scope?: string;
  action_key?: string;
}

interface SnapshotPhotoSlot {
  key?: string;
  field_key?: string;
  label: string;
  required?: boolean;
  is_required?: boolean;
  scope?: string;
  action_key?: string;
}

interface SnapshotActionGroup {
  key?: string;
  title: string;
  scope?: string;
  fields?: SnapshotField[];
  photo_slots?: SnapshotPhotoSlot[];
}

interface ScopedTaskSection {
  key: string;
  title: string | null;
  fields: Array<{
    key: string;
    label: string;
    required: boolean;
    field_type?: string;
  }>;
  photoSlots: Array<{ key: string; label: string; required: boolean }>;
}

function isPhotoField(f: SnapshotField): boolean {
  const ft = (f.field_type ?? "").toLowerCase();
  const it = (f.input_type ?? "").toLowerCase();
  return ft === "photo" || it.startsWith("photo");
}

function fieldKeyOf(f: { key?: string; field_key?: string }): string {
  return f.field_key ?? f.key ?? "";
}

function normalizeSection(
  key: string,
  title: string | null,
  rawFields: SnapshotField[],
  rawSlots: SnapshotPhotoSlot[],
): ScopedTaskSection {
  const fields: ScopedTaskSection["fields"] = [];
  const photoSlots: ScopedTaskSection["photoSlots"] = [];
  const seenPhotoKeys = new Set<string>();

  for (const s of rawSlots) {
    const k = fieldKeyOf(s);
    if (!k || seenPhotoKeys.has(k)) continue;
    seenPhotoKeys.add(k);
    photoSlots.push({
      key: k,
      label: s.label,
      required: Boolean(s.required ?? s.is_required),
    });
  }

  for (const f of rawFields) {
    const k = fieldKeyOf(f);
    if (!k) continue;
    if (isPhotoField(f)) {
      if (!seenPhotoKeys.has(k)) {
        seenPhotoKeys.add(k);
        photoSlots.push({
          key: k,
          label: f.label,
          required: Boolean(f.required ?? f.is_required),
        });
      }
    } else {
      fields.push({
        key: k,
        label: f.label,
        required: Boolean(f.required ?? f.is_required),
        field_type: f.field_type,
      });
    }
  }

  return { key, title, fields, photoSlots };
}

function hasCheckpointScopeInSnapshot(
  snapshot: Record<string, any> | null | undefined,
): boolean {
  if (!snapshot) return false;
  const actions = Array.isArray(snapshot.actions)
    ? (snapshot.actions as SnapshotActionGroup[])
    : Array.isArray(snapshot.task_groups)
      ? (snapshot.task_groups as SnapshotActionGroup[])
      : [];
  if (actions.length > 0) {
    return actions.some(
      (g) => (g.scope ?? "MOVEMENT").toUpperCase() === "CHECKPOINT",
    );
  }
  const fields = Array.isArray(snapshot.fields)
    ? (snapshot.fields as SnapshotField[])
    : [];
  const slots = Array.isArray(snapshot.photo_slots)
    ? (snapshot.photo_slots as SnapshotPhotoSlot[])
    : [];
  return (
    fields.some((f) => f.scope?.toUpperCase() === "CHECKPOINT") ||
    slots.some((s) => s.scope?.toUpperCase() === "CHECKPOINT")
  );
}

function resolveScopedSections(
  snapshot: Record<string, any> | null | undefined,
  scope: "CHECKPOINT" | "MOVEMENT",
  formValues: NonNullable<CheckpointLatestReport["formValues"]>,
): ScopedTaskSection[] {
  const actions = Array.isArray(snapshot?.actions)
    ? (snapshot!.actions as SnapshotActionGroup[])
    : Array.isArray(snapshot?.task_groups)
      ? (snapshot!.task_groups as SnapshotActionGroup[])
      : [];

  if (actions.length > 0) {
    const matched = actions.filter(
      (g) => (g.scope ?? "MOVEMENT").toUpperCase() === scope,
    );
    if (matched.length > 0) {
      return matched.map((g, idx) =>
        normalizeSection(
          g.key ?? `${scope}_${idx}`,
          g.title,
          Array.isArray(g.fields) ? g.fields : [],
          Array.isArray(g.photo_slots) ? g.photo_slots : [],
        ),
      );
    }
  }

  const allFields = Array.isArray(snapshot?.fields)
    ? (snapshot!.fields as SnapshotField[])
    : [];
  const allSlots = Array.isArray(snapshot?.photo_slots)
    ? (snapshot!.photo_slots as SnapshotPhotoSlot[])
    : [];

  const hasExplicitScopes =
    allFields.some((f) => Boolean(f.scope)) ||
    allSlots.some((s) => Boolean(s.scope));

  const scopedFields = hasExplicitScopes
    ? allFields.filter((f) => (f.scope ?? "MOVEMENT").toUpperCase() === scope)
    : scope === "MOVEMENT"
      ? allFields
      : [];

  const scopedSlots = hasExplicitScopes
    ? allSlots.filter((s) => (s.scope ?? "MOVEMENT").toUpperCase() === scope)
    : scope === "MOVEMENT"
      ? allSlots
      : [];

  // Group by action_key when available so reports never mix together
  const hasActionKeys =
    scopedFields.some((f) => Boolean(f.action_key)) ||
    scopedSlots.some((s) => Boolean(s.action_key));

  if (hasActionKeys) {
    const order: string[] = [];
    const fieldsByAction = new Map<string, SnapshotField[]>();
    const slotsByAction = new Map<string, SnapshotPhotoSlot[]>();

    for (const f of scopedFields) {
      const ak = f.action_key ?? `${scope.toLowerCase()}_other`;
      if (!order.includes(ak)) order.push(ak);
      const list = fieldsByAction.get(ak) ?? [];
      list.push(f);
      fieldsByAction.set(ak, list);
    }
    for (const s of scopedSlots) {
      const ak = s.action_key ?? `${scope.toLowerCase()}_other`;
      if (!order.includes(ak)) order.push(ak);
      const list = slotsByAction.get(ak) ?? [];
      list.push(s);
      slotsByAction.set(ak, list);
    }

    return order.map((ak) =>
      normalizeSection(
        ak,
        formatActionTitle(ak),
        fieldsByAction.get(ak) ?? [],
        slotsByAction.get(ak) ?? [],
      ),
    );
  }

  if (scopedFields.length === 0 && scopedSlots.length === 0) {
    if (formValues.length === 0) return [];
    return [
      normalizeSection(
        `${scope}_default`,
        null,
        formValues.map((fv) => ({
          key: fv.fieldKey,
          label: fv.label,
          required: false,
          field_type: fv.fieldType,
        })),
        [],
      ),
    ];
  }

  return [
    normalizeSection(`${scope}_default`, null, scopedFields, scopedSlots),
  ];
}

function resolveSectionStatus(
  section: ScopedTaskSection,
  formValuesMap: Map<string, unknown>,
  photos: CheckpointReportPhoto[],
): { statusRaw: string; filledCount: number; totalCount: number } {
  const filledFields = section.fields.filter((f) =>
    Boolean(formatFieldValue(formValuesMap.get(f.key))),
  ).length;
  const filledPhotos = section.photoSlots.filter((s) =>
    photos.some((p) => p.fieldKey === s.key),
  ).length;

  const totalCount = section.fields.length + section.photoSlots.length;
  const filledCount = filledFields + filledPhotos;

  if (filledCount === 0) {
    return { statusRaw: "pending", filledCount, totalCount };
  }

  const reqFields = section.fields.filter((f) => f.required);
  const reqPhotos = section.photoSlots.filter((s) => s.required);

  if (reqFields.length === 0 && reqPhotos.length === 0) {
    return { statusRaw: "completed", filledCount, totalCount };
  }

  const allReqDone =
    reqFields.every((f) =>
      Boolean(formatFieldValue(formValuesMap.get(f.key))),
    ) && reqPhotos.every((s) => photos.some((p) => p.fieldKey === s.key));

  return {
    statusRaw: allReqDone ? "completed" : "in_progress",
    filledCount,
    totalCount,
  };
}

/* ─────────────────── section content renderer ── */

interface SectionBodyProps {
  section: ScopedTaskSection;
  formValuesMap: Map<string, unknown>;
  photos: CheckpointReportPhoto[];
  onOpenLightbox: (url: string, caption?: string) => void;
  showHeader?: boolean;
}

function SectionBody({
  section,
  formValuesMap,
  photos,
  onOpenLightbox,
  showHeader = false,
}: SectionBodyProps) {
  const [showEmpty, setShowEmpty] = useState(false);

  const sectionSlotKeys = new Set(section.photoSlots.map((s) => s.key));
  const sectionPhotos = photos.filter(
    (p) => p.fieldKey && sectionSlotKeys.has(p.fieldKey),
  );

  const resolvedFields = section.fields.map((field) => {
    const rawVal =
      formValuesMap.get(field.key) ??
      (field.key === "total_dipindah"
        ? formValuesMap.get("jumlah_dipindah_sesi")
        : undefined);
    const formatted = formatFieldValue(rawVal);
    return { field, rawVal, formatted, isFilled: Boolean(formatted) };
  });

  const filledFields = resolvedFields.filter((f) => f.isFilled);
  const emptyFields = resolvedFields.filter((f) => !f.isFilled);

  const filledPhotoItems: {
    id: string;
    url: string;
    caption: string;
  }[] = [];
  const emptyPhotoSlots: SnapshotPhotoSlot[] = [];

  section.photoSlots.forEach((slot) => {
    const slotPhotos = sectionPhotos.filter((p) => p.fieldKey === slot.key);
    if (slotPhotos.length === 0) {
      emptyPhotoSlots.push(slot);
    } else {
      slotPhotos.forEach((photo, idx) => {
        const caption =
          photo.caption ||
          (slotPhotos.length > 1 ? `${slot.label} #${idx + 1}` : slot.label);
        filledPhotoItems.push({
          id: String(photo.id),
          url: photo.photoUrl,
          caption,
        });
      });
    }
  });

  const emptyCount = emptyFields.length + emptyPhotoSlots.length;
  const filledCount = filledFields.length + filledPhotoItems.length;
  const totalCount = section.fields.length + section.photoSlots.length;

  return (
    <div className="px-4 py-3.5 space-y-3">
      {showHeader && section.title && (
        <div className="flex items-center justify-between gap-3">
          <h4 className="text-xs font-bold text-[#06283A]">{section.title}</h4>
          {totalCount > 0 && (
            <span className="shrink-0 rounded-full bg-slate-100 border border-slate-200 px-2 py-0.5 text-[10.5px] font-semibold text-slate-700 tabular-nums">
              {filledCount} dari {totalCount} terisi
            </span>
          )}
        </div>
      )}

      {/* Filled data: compact 2-column key-value grid with high contrast */}
      {filledFields.length > 0 && (
        <dl className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
          {filledFields.map(({ field, rawVal, formatted }) => {
            let eventObj: Record<string, unknown> | null = null;
            if (rawVal && typeof rawVal === "object") {
              const obj = rawVal as Record<string, unknown>;
              if ("checked" in obj) eventObj = obj;
            } else if (typeof rawVal === "string" && rawVal.trim().startsWith("{")) {
              try {
                const parsed = JSON.parse(rawVal);
                if (parsed && typeof parsed === "object" && "checked" in parsed) {
                  eventObj = parsed as Record<string, unknown>;
                }
              } catch {
                // ignore
              }
            }

            if (eventObj) {
              const isChecked = Boolean(eventObj.checked);
              const ts = eventObj.timestamp ?? eventObj.event_at ?? eventObj.time;
              let timeText: string | null = null;
              if (typeof ts === "string" && ts) {
                try {
                  timeText = new Date(ts).toLocaleString("id-ID", {
                    day: "numeric",
                    month: "short",
                    year: "numeric",
                    hour: "2-digit",
                    minute: "2-digit",
                  });
                } catch {
                  timeText = null;
                }
              }
              const rawLat = eventObj.latitude ?? eventObj.lat;
              const rawLng = eventObj.longitude ?? eventObj.lng;
              const latNum = typeof rawLat === "number" ? rawLat : Number(rawLat);
              const lngNum = typeof rawLng === "number" ? rawLng : Number(rawLng);
              const hasGps =
                rawLat != null &&
                rawLng != null &&
                !Number.isNaN(latNum) &&
                !Number.isNaN(lngNum);

              return (
                <div
                  key={field.key}
                  className="rounded-xl border border-slate-200 bg-white px-3.5 py-2.5"
                >
                  <dt className="text-[11px] font-medium text-slate-500">
                    {field.label}
                  </dt>
                  <dd className="mt-1.5 space-y-1 text-xs">
                    <div className="flex items-center gap-1.5 font-semibold text-[#06283A]">
                      <span
                        className={`h-2 w-2 rounded-full ${
                          isChecked ? "bg-emerald-500" : "bg-slate-400"
                        }`}
                      />
                      <span>
                        {isChecked ? "Terkonfirmasi" : "Belum dikonfirmasi"}
                      </span>
                    </div>
                    {timeText && (
                      <p className="text-[11px] text-slate-600">
                        <span className="font-medium text-slate-500">Waktu: </span>
                        {timeText}
                      </p>
                    )}
                    {hasGps && (
                      <p className="text-[11px] text-slate-600 tabular-nums">
                        <span className="font-medium text-slate-500">GPS: </span>
                        {latNum.toFixed(5)}, {lngNum.toFixed(5)}
                      </p>
                    )}
                  </dd>
                </div>
              );
            }

            return (
              <div
                key={field.key}
                className="rounded-xl border border-slate-200 bg-white px-3 py-2"
              >
                <dt className="text-[11px] font-medium text-slate-600">
                  {field.label}
                </dt>
                <dd className="mt-0.5 text-xs font-semibold text-slate-900 leading-snug break-words">
                  {formatted}
                </dd>
              </div>
            );
          })}
        </dl>
      )}

      {/* Uploaded photos */}
      {filledPhotoItems.length > 0 && (
        <div className="space-y-2">
          <p className="text-[11px] font-semibold text-slate-700">
            Dokumentasi Foto ({filledPhotoItems.length})
          </p>
          <div className="grid grid-cols-3 gap-2.5 sm:grid-cols-4 md:grid-cols-5">
            {filledPhotoItems.map((photo) => (
              <button
                key={photo.id}
                type="button"
                onClick={() => onOpenLightbox(photo.url, photo.caption)}
                className="group flex flex-col overflow-hidden rounded-xl border border-slate-200 bg-white text-left transition hover:border-slate-400 hover:shadow-xs cursor-pointer"
              >
                <div className="relative aspect-square w-full overflow-hidden bg-slate-100">
                  <img
                    src={photo.url}
                    alt={photo.caption}
                    loading="lazy"
                    className="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
                  />
                </div>
                <div className="px-2 py-1.5 border-t border-slate-100">
                  <p className="line-clamp-1 text-[11px] font-medium text-slate-800">
                    {photo.caption}
                  </p>
                </div>
              </button>
            ))}
          </div>
        </div>
      )}

      {/* Empty state if nothing filled yet */}
      {filledFields.length === 0 && filledPhotoItems.length === 0 && (
        <p className="text-xs text-slate-600">
          Belum ada data atau foto yang diisi pada bagian ini.
        </p>
      )}

      {/* Subtle collapsible toggle for unfilled items */}
      {emptyCount > 0 && (
        <div className="pt-0.5">
          <button
            type="button"
            onClick={() => setShowEmpty((prev) => !prev)}
            className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-slate-600 hover:text-[#06283A] transition cursor-pointer"
          >
            <ChevronDown
              className={`h-3.5 w-3.5 transition-transform duration-200 ${
                showEmpty ? "rotate-180" : ""
              }`}
            />
            {showEmpty
              ? `Sembunyikan ${emptyCount} item belum diisi`
              : `Lihat ${emptyCount} item belum diisi`}
          </button>

          {showEmpty && (
            <div className="mt-2.5 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-3 space-y-2">
              {emptyFields.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                  {emptyFields.map(({ field }) => (
                    <span
                      key={field.key}
                      className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2 py-0.5 text-[11px] text-slate-700"
                    >
                      <span className="h-1.5 w-1.5 rounded-full bg-slate-400" />
                      {field.label}
                    </span>
                  ))}
                </div>
              )}
              {emptyPhotoSlots.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                  {emptyPhotoSlots.map((slot) => (
                    <span
                      key={slot.key}
                      className="inline-flex items-center gap-1.5 rounded-lg border border-dashed border-slate-300 bg-white px-2 py-0.5 text-[11px] text-slate-700"
                    >
                      Foto: {slot.label}
                    </span>
                  ))}
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </div>
  );
}

/* ─────────────────── armada panel (movement scope) ── */

interface ArmadaPanelProps {
  step: CheckpointStepView;
  scope: "CHECKPOINT" | "MOVEMENT";
  report: CheckpointLatestReport | null;
  photos: CheckpointReportPhoto[];
  onOpenLightbox: (url: string, caption?: string) => void;
}

function ArmadaPanel({
  step,
  scope,
  report,
  photos,
  onOpenLightbox,
}: ArmadaPanelProps) {
  const snapshot = step.templateSnapshot;
  const formValues = report?.formValues ?? [];
  const formValuesMap = new Map(
    formValues.map((fv) => [fv.fieldKey, fv.value]),
  );

  const sections = resolveScopedSections(snapshot, scope, formValues);
  const allSlotKeys = new Set(
    sections.flatMap((s) => s.photoSlots.map((slot) => slot.key)),
  );
  const unmappedPhotos = photos.filter(
    (p) => !p.fieldKey || !allSlotKeys.has(p.fieldKey),
  );
  const hasAnyData =
    sections.length > 0 || photos.length > 0 || Boolean(report);

  return (
    <div className="divide-y divide-slate-100">
      {sections.map((section) => (
        <SectionBody
          key={section.key}
          section={section}
          formValuesMap={formValuesMap}
          photos={photos}
          onOpenLightbox={onOpenLightbox}
          showHeader={Boolean(section.title)}
        />
      ))}

      {unmappedPhotos.length > 0 && (
        <div className="px-4 py-3.5 space-y-2">
          <p className="text-[11px] font-semibold text-slate-700">
            Foto Dokumentasi Lainnya ({unmappedPhotos.length})
          </p>
          <div className="grid grid-cols-3 gap-2.5 sm:grid-cols-4 md:grid-cols-5">
            {unmappedPhotos.map((photo, idx) => {
              const caption = photo.caption || `Foto ${idx + 1}`;
              return (
                <button
                  key={photo.id}
                  type="button"
                  onClick={() => onOpenLightbox(photo.photoUrl, caption)}
                  className="group flex flex-col overflow-hidden rounded-xl border border-slate-200 bg-white text-left transition hover:border-slate-400 hover:shadow-xs cursor-pointer"
                >
                  <div className="relative aspect-square w-full overflow-hidden bg-slate-100">
                    <img
                      src={photo.photoUrl}
                      alt={caption}
                      loading="lazy"
                      className="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
                    />
                  </div>
                  <div className="px-2 py-1.5 border-t border-slate-100">
                    <p className="line-clamp-1 text-[11px] font-medium text-slate-800">
                      {caption}
                    </p>
                  </div>
                </button>
              );
            })}
          </div>
        </div>
      )}

      {!hasAnyData && (
        <div className="px-4 py-6 text-center">
          <p className="text-xs text-slate-600">
            Belum ada laporan yang dikirim untuk tahap ini.
          </p>
        </div>
      )}

      {report?.description && (
        <div className="px-4 py-3">
          <p className="mb-1 text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
            Catatan Lapangan
          </p>
          <p className="text-xs leading-relaxed text-zinc-700 whitespace-pre-line">
            {report.description}
          </p>
        </div>
      )}
    </div>
  );
}

/* ─────────────────────── collapsible report card ── */

interface ReportAccordionCardProps {
  label: string;
  subtitle?: string;
  statusRaw: string;
  isOpen: boolean;
  onToggle: () => void;
  children: React.ReactNode;
}

function ReportAccordionCard({
  label,
  subtitle,
  statusRaw,
  isOpen,
  onToggle,
  children,
}: ReportAccordionCardProps) {
  return (
    <div
      className={`overflow-hidden rounded-xl border transition-colors ${
        isOpen
          ? "border-slate-300 shadow-2xs"
          : "border-slate-200 hover:border-slate-300"
      } bg-white`}
    >
      <button
        type="button"
        onClick={onToggle}
        aria-expanded={isOpen}
        className="flex w-full items-center gap-3 px-4 py-3 text-left cursor-pointer"
      >
        <div className="min-w-0 flex-1">
          <span className="block truncate text-xs font-bold text-[#06283A]">
            {label}
          </span>
          {subtitle && (
            <span className="mt-0.5 block text-[11px] font-medium text-slate-600">
              {subtitle}
            </span>
          )}
        </div>
        <StatusPill raw={statusRaw} />
        <ChevronDown
          className={`h-4 w-4 shrink-0 text-slate-500 transition-transform duration-200 ${
            isOpen ? "rotate-180" : ""
          }`}
        />
      </button>

      {isOpen && <div className="border-t border-slate-200">{children}</div>}
    </div>
  );
}

type SelectedReportItem =
  | { type: "armada"; id: string; sectionKey?: string }
  | { type: "general"; key: string }
  | null;

/* ─────────────────────────────────── main component ── */

export default function CheckpointSelectedDetail({
  step,
  totalSteps,
  onPrevStep,
  onNextStep,
  hasPrev,
  hasNext,
}: CheckpointSelectedDetailProps) {
  const movements = step.movements ?? [];

  const [lightbox, setLightbox] = useState<{
    url: string;
    caption?: string;
  } | null>(null);

  const noMovements = movements.length === 0;
  const fallbackReport = step.latestReport;
  const fallbackPhotos = fallbackReport?.photos ?? [];
  const fallbackValues = fallbackReport?.formValues ?? [];
  const fallbackValuesMap = new Map(
    fallbackValues.map((fv) => [fv.fieldKey, fv.value]),
  );

  const generalSections = resolveScopedSections(
    step.templateSnapshot,
    "CHECKPOINT",
    fallbackValues,
  );

  const hasGeneralTasks =
    (hasCheckpointScopeInSnapshot(step.templateSnapshot) ||
      generalSections.length > 0 ||
      Boolean(
        fallbackReport &&
        (fallbackValues.length > 0 ||
          fallbackPhotos.length > 0 ||
          Boolean(fallbackReport.description)),
      )) &&
    generalSections.length > 0;

  const getDefaultSelection = (): SelectedReportItem => {
    if (movements.length > 0) {
      const firstMov = movements[0];
      const movSections = resolveScopedSections(
        step.templateSnapshot,
        "MOVEMENT",
        firstMov.report?.formValues ?? [],
      ).filter((s) => s.key !== "operational" && s.key !== "preparation");
      return {
        type: "armada",
        id: firstMov.id,
        sectionKey: movSections[0]?.key,
      };
    }
    if (generalSections.length > 0) {
      const firstFilled = generalSections.find((sec) => {
        const { filledCount } = resolveSectionStatus(
          sec,
          fallbackValuesMap,
          fallbackPhotos,
        );
        return filledCount > 0;
      });
      return { type: "general", key: (firstFilled ?? generalSections[0]).key };
    }
    return null;
  };

  const [selectedItem, setSelectedItem] =
    useState<SelectedReportItem>(getDefaultSelection);
  const [expandedMovementIds, setExpandedMovementIds] = useState<
    Record<string, boolean>
  >(() => (movements.length > 0 ? { [movements[0].id]: true } : {}));

  // Sync default selection when switching step
  useEffect(() => {
    setSelectedItem(getDefaultSelection());
    setExpandedMovementIds(
      movements.length > 0 ? { [movements[0].id]: true } : {},
    );
  }, [step.checkpointId]);

  // Close lightbox on Escape key
  useEffect(() => {
    if (!lightbox) return;
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape") setLightbox(null);
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [lightbox]);

  const activeMovement =
    selectedItem?.type === "armada"
      ? (movements.find((m) => m.id === selectedItem.id) ??
        movements[0] ??
        null)
      : null;

  const activeMovementSections = activeMovement
    ? resolveScopedSections(
        step.templateSnapshot,
        "MOVEMENT",
        activeMovement.report?.formValues ?? [],
      )
    : [];

  const activeMovementSection =
    activeMovement && selectedItem?.type === "armada"
      ? (activeMovementSections.find(
          (s) => s.key === selectedItem.sectionKey,
        ) ??
        activeMovementSections[0] ??
        null)
      : null;

  const activeGeneralSection =
    selectedItem?.type === "general"
      ? (generalSections.find((s) => s.key === selectedItem.key) ??
        generalSections[0] ??
        null)
      : null;

  const handleDownload = async (url: string, caption?: string) => {
    try {
      const blob = await (await fetch(url)).blob();
      const blobUrl = window.URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = blobUrl;
      a.download = `${(caption ?? "foto").toLowerCase().replace(/[^a-z0-9]/g, "-")}.jpg`;
      document.body.appendChild(a);
      a.click();
      document.body.removeChild(a);
      window.URL.revokeObjectURL(blobUrl);
    } catch {
      window.open(url, "_blank");
    }
  };

  const armadaLabel = step.order <= 2 ? "Tongkang" : "Truk";
  const hasAnyListItems = movements.length > 0 || hasGeneralTasks;

  return (
    <div className="rounded-xl border border-slate-200 bg-white shadow-2xs overflow-hidden">
      {/* ── Clean Compact Step Header ── */}
      <div className="flex flex-col gap-2.5 border-b border-slate-200 bg-slate-50/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="min-w-0">
          <div className="flex items-center gap-2 mb-0.5">
            <span className="text-[11px] font-semibold text-slate-600">
              Tahap {step.order} dari {totalSteps}
            </span>
            <StatusPill raw={step.status} />
          </div>
          <h2 className="text-sm font-bold text-[#06283A] leading-snug">
            {step.title}
          </h2>
        </div>

        {/* Compact Prev / Next */}
        <div className="flex items-center gap-1.5 shrink-0">
          <Button
            variant="outline"
            size="sm"
            disabled={!hasPrev}
            onClick={onPrevStep}
            aria-label="Tahap sebelumnya"
          >
            <ChevronLeft />
            Sebelumnya
          </Button>
          <Button
            variant="outline"
            size="sm"
            disabled={!hasNext}
            onClick={onNextStep}
            aria-label="Tahap berikutnya"
          >
            Berikutnya
            <ChevronRight />
          </Button>
        </div>
      </div>

      {/* ── Master–Detail Split: Kiri = Daftar, Kanan = Detail Laporan Terpilih ── */}
      {hasAnyListItems ? (
        <div className="grid grid-cols-1 lg:grid-cols-[290px_minmax(0,1fr)] items-stretch">
          {/* PANEL KIRI: Daftar Armada & Laporan Umum */}
          <nav
            aria-label="Daftar laporan tahap"
            className="border-b lg:border-b-0 lg:border-r border-slate-200 bg-slate-50/40 p-3 space-y-4"
          >
            {movements.length > 0 && (
              <div className="space-y-1.5">
                <p className="px-2 text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                  Armada {armadaLabel} ({movements.length})
                </p>
                <div className="space-y-1.5">
                  {movements.map((m, idx) => {
                    const isArmadaActive = activeMovement?.id === m.id;
                    const isExpanded = !!expandedMovementIds[m.id];
                    const v = statusVariant(m.status);
                    const movValuesMap = new Map(
                      (m.report?.formValues ?? []).map((fv) => [
                        fv.fieldKey,
                        fv.value,
                      ]),
                    );
                    const movPhotos = m.report?.photos ?? [];
                    const movSections = resolveScopedSections(
                      step.templateSnapshot,
                      "MOVEMENT",
                      m.report?.formValues ?? [],
                    ).filter((s) => s.key !== "operational" && s.key !== "preparation");

                    return (
                      <div
                        key={m.id}
                        className="rounded-xl border border-slate-200 bg-white overflow-hidden"
                      >
                        <button
                          type="button"
                          onClick={() => {
                            const nextOpen = !isExpanded;
                            setExpandedMovementIds((prev) => ({
                              ...prev,
                              [m.id]: nextOpen,
                            }));
                            if (nextOpen && !isArmadaActive) {
                              setSelectedItem({
                                type: "armada",
                                id: m.id,
                                sectionKey: movSections[0]?.key,
                              });
                            }
                          }}
                          className={`w-full flex items-center justify-between gap-2 px-3 py-2.5 text-left transition cursor-pointer ${
                            isArmadaActive && !activeMovementSection
                              ? "bg-[#06283A] text-white"
                              : "bg-white text-slate-900 hover:bg-slate-50"
                          }`}
                        >
                          <div className="min-w-0 flex-1">
                            <p className="truncate text-xs font-semibold text-slate-900">
                              {m.name || `Armada ${idx + 1}`}
                            </p>
                            <p className="mt-0.5 text-[10.5px] font-medium text-slate-600">
                              {statusLabel(m.status)} · {movSections.length} laporan
                            </p>
                          </div>
                          <span
                            className={`h-2 w-2 shrink-0 rounded-full ${
                              v === "done"
                                ? "bg-[#06283A]"
                                : v === "error"
                                  ? "bg-red-500"
                                  : v === "active"
                                    ? "bg-amber-500"
                                    : "bg-slate-400"
                            }`}
                          />
                          <ChevronDown
                            className={`h-4 w-4 shrink-0 text-slate-500 transition-transform duration-200 ${
                              isExpanded ? "rotate-180" : ""
                            }`}
                          />
                        </button>

                        {isExpanded && movSections.length > 0 && (
                          <div className="border-t border-slate-100 bg-slate-50/40 p-1.5 space-y-1">
                            {movSections.map((sec) => {
                              const isSecSelected =
                                isArmadaActive &&
                                activeMovementSection?.key === sec.key;
                              const baseSecStatus = resolveSectionStatus(
                                sec,
                                movValuesMap,
                                movPhotos,
                              );
                              const explicitMovSecStatus =
                                m.report?.actionStatuses?.[sec.key];
                              const isDischargeSec =
                                (sec.key === "bongkar_mv" ||
                                  sec.key === "discharge" ||
                                  sec.key === "discharge_port") &&
                                !!m.dischargeSessions;
                              const dischargeBongkarStatus =
                                m.dischargeSessions?.bongkar_status;
                              const statusRaw = isDischargeSec
                                ? dischargeBongkarStatus === "FINISHED"
                                  ? "completed"
                                  : dischargeBongkarStatus === "IN_PROGRESS"
                                    ? "in_progress"
                                    : "pending"
                                : explicitMovSecStatus === "draft"
                                  ? "in_progress"
                                  : explicitMovSecStatus === "completed"
                                    ? "completed"
                                    : baseSecStatus.statusRaw;
                              const filledCount = baseSecStatus.filledCount;
                              const totalCount = baseSecStatus.totalCount;
                              const sv = statusVariant(statusRaw);
                              return (
                                <button
                                  key={sec.key}
                                  type="button"
                                  onClick={() =>
                                    setSelectedItem({
                                      type: "armada",
                                      id: m.id,
                                      sectionKey: sec.key,
                                    })
                                  }
                                  className={`w-full flex items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-left transition cursor-pointer ${
                                    isSecSelected
                                      ? "bg-[#06283A] text-white shadow-2xs"
                                      : "bg-white text-slate-800 hover:bg-slate-100/70 border border-slate-200/70"
                                  }`}
                                >
                                  <div className="min-w-0 flex-1">
                                    <p
                                      className={`truncate text-[11.5px] font-semibold ${
                                        isSecSelected
                                          ? "text-white"
                                          : "text-slate-900"
                                      }`}
                                    >
                                      {sec.title ?? sec.key}
                                    </p>
                                    <p
                                      className={`mt-0.5 text-[10px] font-medium tabular-nums ${
                                        isSecSelected
                                          ? "text-slate-200"
                                          : "text-slate-500"
                                      }`}
                                    >
                                      {filledCount} dari {totalCount} terisi
                                    </p>
                                  </div>
                                  <span
                                    className={`h-1.5 w-1.5 shrink-0 rounded-full ${
                                      isSecSelected
                                        ? "bg-white"
                                        : sv === "done"
                                          ? "bg-[#06283A]"
                                          : sv === "error"
                                            ? "bg-red-500"
                                            : sv === "active"
                                              ? "bg-amber-500"
                                              : "bg-slate-400"
                                    }`}
                                  />
                                </button>
                              );
                            })}
                          </div>
                        )}
                      </div>
                    );
                  })}
                </div>
              </div>
            )}

            {hasGeneralTasks && (
              <div className="space-y-1.5">
                <p className="px-2 text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                  Laporan Umum ({generalSections.length})
                </p>
                <div className="space-y-1">
                  {generalSections.map((section) => {
                    const isSelected =
                      activeGeneralSection?.key === section.key;
                    const baseSectionStatus = resolveSectionStatus(
                      section,
                      fallbackValuesMap,
                      fallbackPhotos,
                    );
                    const isCiqpRecord =
                      section.key === "ciqp" && !!step.ciqpRecord;
                    const explicitActionStatus =
                      fallbackReport?.actionStatuses?.[section.key];
                    const statusRaw = isCiqpRecord
                      ? step.ciqpRecord!.status
                      : explicitActionStatus === "draft"
                        ? "in_progress"
                        : explicitActionStatus === "completed"
                          ? "completed"
                          : baseSectionStatus.statusRaw;
                    const filledCount = isCiqpRecord
                      ? step.ciqpRecord!.cleared_count
                      : baseSectionStatus.filledCount;
                    const totalCount = isCiqpRecord
                      ? step.ciqpRecord!.required_count
                      : baseSectionStatus.totalCount;
                    const v = statusVariant(statusRaw);
                    return (
                      <button
                        key={section.key}
                        type="button"
                        onClick={() =>
                          setSelectedItem({
                            type: "general",
                            key: section.key,
                          })
                        }
                        className={`w-full flex items-center justify-between gap-2.5 rounded-xl px-3 py-2.5 text-left transition cursor-pointer border ${
                          isSelected
                            ? "bg-[#06283A] text-white border-[#06283A] shadow-2xs"
                            : "bg-white text-slate-900 border-slate-200 hover:border-slate-300 hover:bg-slate-50"
                        }`}
                      >
                        <div className="min-w-0 flex-1">
                          <p
                            className={`truncate text-xs font-semibold ${
                              isSelected ? "text-white" : "text-slate-900"
                            }`}
                          >
                            {section.title ?? "Laporan Umum"}
                          </p>
                          <p
                            className={`mt-0.5 text-[10.5px] font-medium tabular-nums ${
                              isSelected ? "text-slate-200" : "text-slate-600"
                            }`}
                          >
                            {filledCount} dari {totalCount} terisi
                          </p>
                        </div>
                        <span
                          className={`h-2 w-2 shrink-0 rounded-full ${
                            isSelected
                              ? "bg-white"
                              : v === "done"
                                ? "bg-[#06283A]"
                                : v === "error"
                                  ? "bg-red-500"
                                  : v === "active"
                                    ? "bg-amber-500"
                                    : "bg-slate-400"
                          }`}
                        />
                      </button>
                    );
                  })}
                </div>
              </div>
            )}
          </nav>

          {/* PANEL KANAN: Detail Laporan Terpilih */}
          <div className="min-w-0 bg-white">
            {activeMovement &&
              (() => {
                const movValuesMap = new Map(
                  (activeMovement.report?.formValues ?? []).map((fv) => [
                    fv.fieldKey,
                    fv.value,
                  ]),
                );
                const fallbackDnDate = (
                  activeMovement.report as Record<string, unknown> | undefined
                )?.deliveryNoteDate;
                if (
                  !movValuesMap.has("delivery_note_date") &&
                  typeof fallbackDnDate === "string" &&
                  fallbackDnDate.trim() !== ""
                ) {
                  movValuesMap.set("delivery_note_date", fallbackDnDate.trim());
                }
                const movPhotos = activeMovement.report?.photos ?? [];
                const baseSecStatus = activeMovementSection
                  ? resolveSectionStatus(
                      activeMovementSection,
                      movValuesMap,
                      movPhotos,
                    )
                  : null;
                const explicitMovSecStatus = activeMovementSection
                  ? activeMovement.report?.actionStatuses?.[
                      activeMovementSection.key
                    ]
                  : undefined;
                const isDischargeSection =
                  activeMovementSection &&
                  (activeMovementSection.key === "bongkar_mv" ||
                    activeMovementSection.key === "discharge" ||
                    activeMovementSection.key === "discharge_port") &&
                  !!activeMovement.dischargeSessions;
                const dischargeBongkarStatus =
                  activeMovement.dischargeSessions?.bongkar_status;
                const secStatus = baseSecStatus
                  ? {
                      ...baseSecStatus,
                      statusRaw: isDischargeSection
                        ? dischargeBongkarStatus === "FINISHED"
                          ? "completed"
                          : dischargeBongkarStatus === "IN_PROGRESS"
                            ? "in_progress"
                            : "pending"
                        : explicitMovSecStatus === "draft"
                          ? "in_progress"
                          : explicitMovSecStatus === "completed"
                            ? "completed"
                            : baseSecStatus.statusRaw,
                    }
                  : null;

                return (
                  <div>
                    <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                      <div className="min-w-0">
                        <p className="text-[11px] font-medium text-slate-600">
                          Armada {armadaLabel} · {activeMovement.name}
                          {secStatus
                            ? ` · ${secStatus.filledCount} dari ${secStatus.totalCount} terisi`
                            : ""}
                        </p>
                        <h3 className="truncate text-sm font-bold text-[#06283A]">
                          {activeMovementSection?.title ?? activeMovement.name}
                        </h3>
                      </div>
                      <StatusPill
                        raw={secStatus?.statusRaw ?? activeMovement.status}
                      />
                    </div>

                    {isDischargeSection ? (
                      <DischargeSessionList
                        data={activeMovement.dischargeSessions!}
                        onOpenLightbox={(url, caption) =>
                          setLightbox({ url, caption })
                        }
                      />
                    ) : activeMovementSection ? (
                      <SectionBody
                        section={
                          activeMovementSection.key === "lashing"
                            ? {
                                ...activeMovementSection,
                                fields: [
                                  ...activeMovementSection.fields,
                                  ...(movValuesMap.has("status_lashing") &&
                                  !activeMovementSection.fields.some(
                                    (f) => f.key === "status_lashing",
                                  )
                                    ? [
                                        {
                                          key: "status_lashing",
                                          label: "Status Lashing",
                                          required: true,
                                        },
                                      ]
                                    : []),
                                  ...(movValuesMap.has("jenis_pengaman") &&
                                  !activeMovementSection.fields.some(
                                    (f) => f.key === "jenis_pengaman",
                                  )
                                    ? [
                                        {
                                          key: "jenis_pengaman",
                                          label: "Jenis Pengaman / Wire Sling",
                                          required: false,
                                        },
                                      ]
                                    : []),
                                ],
                              }
                            : (activeMovementSection.key === "muat_barang" ||
                                  activeMovementSection.key === "cargo" ||
                                  activeMovementSection.key === "penerimaan_site" ||
                                  activeMovementSection.key === "site_delivery")
                              ? {
                                  ...activeMovementSection,
                                  fields: [
                                    ...activeMovementSection.fields,
                                    ...(movValuesMap.has("packing_list_items") &&
                                    !activeMovementSection.fields.some(
                                      (f) => f.key === "packing_list_items",
                                    )
                                      ? [
                                          {
                                            key: "packing_list_items",
                                            label: "Rincian Item Packing List",
                                            required: false,
                                          },
                                        ]
                                      : []),
                                  ],
                                  photoSlots:
                                    activeMovementSection.key === "muat_barang" ||
                                    activeMovementSection.key === "cargo"
                                      ? [
                                          ...activeMovementSection.photoSlots,
                                          ...(activeMovementSection.photoSlots.some(
                                            (p) => p.key === "foto_muat_barang",
                                          )
                                            ? []
                                            : [
                                                {
                                                  key: "foto_muat_barang",
                                                  label: "Foto Muat Barang",
                                                  required: false,
                                                },
                                              ]),
                                        ]
                                      : activeMovementSection.photoSlots,
                                }
                            : (activeMovementSection.key === "detail_kendaraan" ||
                                  activeMovementSection.key === "vehicle")
                              ? {
                                  ...activeMovementSection,
                                  photoSlots: activeMovementSection.photoSlots.some(
                                    (p) => p.key === "tire_photos",
                                  )
                                    ? activeMovementSection.photoSlots
                                    : [
                                        ...activeMovementSection.photoSlots,
                                        {
                                          key: "tire_photos",
                                          label: "Foto Ban",
                                          required: false,
                                        },
                                      ],
                                }
                            : activeMovementSection.key === "surat_jalan"
                              ? {
                                  ...activeMovementSection,
                                  fields: [
                                    ...activeMovementSection.fields,
                                    ...((movValuesMap.has("delivery_note_date") ||
                                      Boolean(
                                        (firstMov.report as Record<string, unknown> | undefined)
                                          ?.deliveryNoteDate,
                                      )) &&
                                    !activeMovementSection.fields.some(
                                      (f) => f.key === "delivery_note_date",
                                    )
                                      ? [
                                          {
                                            key: "delivery_note_date",
                                            label: "Tanggal Surat Jalan",
                                            required: false,
                                          },
                                        ]
                                      : []),
                                  ],
                                }
                              : activeMovementSection
                        }
                        formValuesMap={movValuesMap}
                        photos={movPhotos}
                        onOpenLightbox={(url, caption) =>
                          setLightbox({ url, caption })
                        }
                      />
                    ) : (
                      <ArmadaPanel
                        step={step}
                        scope="MOVEMENT"
                        report={activeMovement.report}
                        photos={movPhotos}
                        onOpenLightbox={(url, caption) =>
                          setLightbox({ url, caption })
                        }
                      />
                    )}
                    {activeMovement.report?.description && (
                      <div className="mx-4 mb-4 rounded-xl border border-slate-200 bg-white px-3.5 py-2.5">
                        <p className="text-[11px] font-medium text-slate-500">
                          Catatan
                        </p>
                        <p className="mt-0.5 text-xs text-slate-800 whitespace-pre-line">
                          {activeMovement.report.description}
                        </p>
                      </div>
                    )}
                  </div>
                );
              })()}

            {activeGeneralSection && (
              <div>
                {(() => {
                  const baseSectionStatus = resolveSectionStatus(
                    activeGeneralSection,
                    fallbackValuesMap,
                    fallbackPhotos,
                  );
                  const isCiqpRecord =
                    activeGeneralSection.key === "ciqp" && !!step.ciqpRecord;
                  const explicitActionStatus =
                    fallbackReport?.actionStatuses?.[activeGeneralSection.key];
                  const statusRaw = isCiqpRecord
                    ? step.ciqpRecord!.status
                    : explicitActionStatus === "draft"
                      ? "in_progress"
                      : explicitActionStatus === "completed"
                        ? "completed"
                        : baseSectionStatus.statusRaw;
                  const filledCount = isCiqpRecord
                    ? step.ciqpRecord!.cleared_count
                    : baseSectionStatus.filledCount;
                  const totalCount = isCiqpRecord
                    ? step.ciqpRecord!.required_count
                    : baseSectionStatus.totalCount;
                  return (
                    <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                      <div className="min-w-0">
                        <p className="text-[11px] font-medium text-slate-600">
                          Laporan Umum · {filledCount} dari {totalCount}{" "}
                          {isCiqpRecord ? "instansi cleared" : "terisi"}
                        </p>
                        <h3 className="truncate text-sm font-bold text-[#06283A]">
                          {activeGeneralSection.title ?? "Laporan Umum"}
                        </h3>
                      </div>
                      <StatusPill raw={statusRaw} />
                    </div>
                  );
                })()}

                {activeGeneralSection.key === "persiapan_kapal" ? (
                  (() => {
                    const parseList = (raw?: string): string[] => {
                      if (!raw) return [];
                      const trimmed = raw.trim();
                      if (!trimmed || trimmed === "READY" || trimmed === "NOT_READY") {
                        return [];
                      }
                      if (trimmed.startsWith("[")) {
                        try {
                          const parsed = JSON.parse(trimmed);
                          if (Array.isArray(parsed)) {
                            return parsed.map((v) => String(v ?? "").trim()).filter(Boolean);
                          }
                        } catch {
                          // fallback
                        }
                      }
                      return trimmed.split(",").map((s) => s.trim()).filter(Boolean);
                    };

                    const selectedUnits = parseList(fallbackValuesMap.get("kesiapan_unit"));
                    const selectedEq = parseList(fallbackValuesMap.get("equipment_sts"));
                    const standardUnits = [
                      "Mother Vessel Siap",
                      "Tongkang Siap",
                      "Tim PBM Siap",
                    ];
                    const prepPhotos = fallbackPhotos.filter(
                      (p) =>
                        p.actionKey === "persiapan_kapal" ||
                        p.fieldKey === "foto_equipment_lct",
                    );

                    return (
                      <div className="p-4 space-y-4">
                        <div className="rounded-xl border border-slate-200 bg-white overflow-hidden">
                          <div className="border-b border-slate-100 bg-white px-3.5 py-2.5">
                            <p className="text-xs font-bold text-[#06283A]">
                              Kesiapan Unit
                            </p>
                          </div>
                          <div className="divide-y divide-slate-100">
                            {standardUnits.map((unit) => {
                              const isReady = selectedUnits.includes(unit);
                              return (
                                <div
                                  key={unit}
                                  className="flex items-center justify-between px-3.5 py-2.5"
                                >
                                  <span className="text-xs font-medium text-slate-800">
                                    {unit}
                                  </span>
                                  {isReady ? (
                                    <span className="inline-flex h-5 w-5 items-center justify-center rounded-full bg-[#06283A] text-white text-[11px] font-bold">
                                      ✓
                                    </span>
                                  ) : (
                                    <span className="inline-flex h-5 w-5 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-300 text-xs">
                                      –
                                    </span>
                                  )}
                                </div>
                              );
                            })}
                          </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-3.5">
                          <p className="text-xs font-bold text-[#06283A] mb-2.5">
                            Equipment STS
                          </p>
                          {selectedEq.length > 0 ? (
                            <div className="flex flex-wrap gap-1.5">
                              {selectedEq.map((eq) => (
                                <span
                                  key={eq}
                                  className="inline-flex items-center rounded-full border border-[#06283A]/20 bg-[#06283A]/5 px-2.5 py-1 text-xs font-semibold text-[#06283A]"
                                >
                                  {eq}
                                </span>
                              ))}
                            </div>
                          ) : (
                            <p className="text-xs text-slate-400">
                              Belum ada alat dipilih
                            </p>
                          )}
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-3.5">
                          <div className="flex items-center justify-between mb-2.5">
                            <p className="text-xs font-bold text-[#06283A]">
                              Foto Equipment & Persiapan
                            </p>
                            {prepPhotos.length === 0 && (
                              <span className="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-[11px] font-semibold text-amber-800">
                                Belum diunggah
                              </span>
                            )}
                          </div>
                          {prepPhotos.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                              {prepPhotos.map((photo) => (
                                <button
                                  key={photo.id}
                                  type="button"
                                  onClick={() =>
                                    setLightbox({
                                      url: photo.photoUrl,
                                      caption: photo.caption ?? "Foto Equipment & Persiapan",
                                    })
                                  }
                                  className="h-16 w-16 overflow-hidden rounded-lg border border-slate-200 hover:opacity-90"
                                >
                                  <img
                                    src={photo.photoUrl}
                                    alt={photo.caption ?? "Foto Equipment"}
                                    className="h-full w-full object-cover"
                                  />
                                </button>
                              ))}
                            </div>
                          ) : (
                            <p className="text-xs text-slate-400">
                              Belum ada foto equipment yang diunggah.
                            </p>
                          )}
                        </div>
                      </div>
                    );
                  })()
                ) : activeGeneralSection.key === "persiapan_port" ? (
                  (() => {
                    const rawEq = fallbackValuesMap.get("equipment_port");
                    let selectedEq: string[] = [];
                    if (rawEq && rawEq !== "-") {
                      const trimmed = rawEq.trim();
                      if (trimmed.startsWith("[")) {
                        try {
                          const parsed = JSON.parse(trimmed);
                          if (Array.isArray(parsed)) {
                            selectedEq = parsed.map((x) => String(x).trim()).filter(Boolean);
                          }
                        } catch {
                          selectedEq = trimmed.split(",").map((s) => s.trim()).filter(Boolean);
                        }
                      } else {
                        selectedEq = trimmed.split(",").map((s) => s.trim()).filter(Boolean);
                      }
                    }

                    const portPhotos = fallbackPhotos.filter(
                      (p) =>
                        p.actionKey === "persiapan_port" ||
                        p.fieldKey === "foto_crane_sling_prep" ||
                        p.fieldKey.startsWith("foto_equipment_"),
                    );

                    return (
                      <div className="p-4 space-y-4">
                        <div className="rounded-xl border border-slate-200 bg-white p-3.5">
                          <p className="mb-2.5 text-xs font-bold text-[#06283A]">
                            Equipment Port
                          </p>
                          {selectedEq.length > 0 ? (
                            <div className="flex flex-wrap gap-1.5">
                              {selectedEq.map((eq) => (
                                <span
                                  key={eq}
                                  className="inline-flex items-center rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-[#06283A]"
                                >
                                  {eq}
                                </span>
                              ))}
                            </div>
                          ) : (
                            <p className="text-xs text-slate-400">
                              Belum ada peralatan port yang dipilih.
                            </p>
                          )}
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-3.5">
                          <p className="mb-2.5 text-xs font-bold text-[#06283A]">
                            Dokumentasi Foto Peralatan ({portPhotos.length})
                          </p>
                          {portPhotos.length > 0 ? (
                            <div className="grid grid-cols-2 sm:grid-cols-3 gap-2.5">
                              {portPhotos.map((photo, idx) => (
                                <a
                                  key={photo.id ?? idx}
                                  href={photo.url}
                                  target="_blank"
                                  rel="noreferrer"
                                  className="group relative aspect-square overflow-hidden rounded-lg border border-slate-200 bg-slate-100"
                                >
                                  <img
                                    src={photo.url}
                                    alt={photo.label || "Foto Equipment Port"}
                                    className="h-full w-full object-cover transition group-hover:scale-105"
                                  />
                                  {photo.label && (
                                    <div className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/70 to-transparent px-2 py-1">
                                      <p className="truncate text-[10px] font-medium text-white">
                                        {photo.label}
                                      </p>
                                    </div>
                                  )}
                                </a>
                              ))}
                            </div>
                          ) : (
                            <p className="text-xs text-slate-400">
                              Belum ada foto peralatan port yang diunggah.
                            </p>
                          )}
                        </div>
                      </div>
                    );
                  })()
                ) : activeGeneralSection.key === "ciqp" && step.ciqpRecord ? (
                  <div className="p-4 space-y-3">
                    {(fallbackValuesMap.get("waktu_mulai_ciqp") ||
                      fallbackValuesMap.get("catatan_ciqp")) && (
                      <div className="rounded-xl border border-slate-200 bg-slate-50/60 px-3.5 py-2.5 text-xs text-slate-700 space-y-1">
                        {fallbackValuesMap.get("waktu_mulai_ciqp") && (
                          <p>
                            <span className="font-semibold text-slate-500">
                              Waktu Mulai:{" "}
                            </span>
                            {formatFieldValue(
                              fallbackValuesMap.get("waktu_mulai_ciqp"),
                            )}
                          </p>
                        )}
                        {fallbackValuesMap.get("catatan_ciqp") && (
                          <p>
                            <span className="font-semibold text-slate-500">
                              Catatan Umum:{" "}
                            </span>
                            {String(fallbackValuesMap.get("catatan_ciqp"))}
                          </p>
                        )}
                      </div>
                    )}

                    <div className="rounded-xl border border-slate-200 bg-white overflow-hidden">
                      <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/70 px-3.5 py-2.5">
                        <div className="flex items-center gap-2">
                          <span className="text-xs font-bold text-[#06283A]">
                            Progress per Instansi
                          </span>
                          <span className="rounded-full bg-slate-200/70 px-2 py-0.5 text-[11px] font-semibold text-slate-700">
                            {step.ciqpRecord.cleared_count}/
                            {step.ciqpRecord.required_count} Cleared
                          </span>
                        </div>
                        <StatusPill raw={step.ciqpRecord.status} />
                      </div>
                      <div className="divide-y divide-slate-100">
                        {step.ciqpRecord.agencies.map((agency) => {
                          const badgeClass = !agency.is_required
                            ? "bg-slate-100 text-slate-500"
                            : agency.status === "CLEARED"
                              ? "bg-emerald-50 text-emerald-700"
                              : agency.status === "IN_PROGRESS"
                                ? "bg-amber-50 text-amber-700"
                                : agency.status === "REJECTED"
                                  ? "bg-red-50 text-red-700"
                                  : "bg-slate-100 text-slate-700";

                          return (
                            <div
                              key={agency.agency_code}
                              className={`px-3.5 py-2.5 ${!agency.is_required ? "opacity-60" : ""}`}
                            >
                              <div className="flex items-center justify-between gap-2">
                                <div className="min-w-0">
                                  <p className="text-xs font-semibold text-[#06283A]">
                                    {agency.label}
                                  </p>
                                  {(agency.document_number ||
                                    agency.valid_until) && (
                                    <p className="mt-0.5 text-[11px] text-slate-500">
                                      {agency.document_number
                                        ? `No: ${agency.document_number}`
                                        : ""}
                                      {agency.document_number &&
                                      agency.valid_until
                                        ? " · "
                                        : ""}
                                      {agency.valid_until
                                        ? `Berlaku: ${agency.valid_until}`
                                        : ""}
                                    </p>
                                  )}
                                </div>
                                <span
                                  className={`shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold ${badgeClass}`}
                                >
                                  {!agency.is_required
                                    ? "Tidak Diperlukan"
                                    : agency.status}
                                </span>
                              </div>

                              {agency.notes && (
                                <p className="mt-1 text-[11px] text-slate-600">
                                  {agency.notes}
                                </p>
                              )}

                              {agency.photos && agency.photos.length > 0 && (
                                <div className="mt-2 flex flex-wrap gap-1.5">
                                  {agency.photos.map((photo) => (
                                    <button
                                      key={photo.id}
                                      type="button"
                                      onClick={() =>
                                        setLightbox({
                                          url: photo.photo_url,
                                          caption:
                                            photo.caption ??
                                            `${agency.label} - Bukti CIQP`,
                                        })
                                      }
                                      className="h-11 w-11 overflow-hidden rounded-lg border border-slate-200 hover:opacity-90"
                                    >
                                      <img
                                        src={photo.photo_url}
                                        alt={photo.caption ?? agency.label}
                                        className="h-full w-full object-cover"
                                      />
                                    </button>
                                  ))}
                                </div>
                              )}

                              {agency.updated_by_name && (
                                <p className="mt-1.5 text-[10px] text-slate-400">
                                  Update: {agency.updated_by_name}
                                  {agency.updated_at
                                    ? ` · ${new Date(
                                        agency.updated_at,
                                      ).toLocaleString("id-ID", {
                                        day: "numeric",
                                        month: "short",
                                        hour: "2-digit",
                                        minute: "2-digit",
                                      })}`
                                    : ""}
                                </p>
                              )}
                            </div>
                          );
                        })}
                      </div>
                    </div>
                  </div>
                ) : activeGeneralSection.key === "perjalanan_pbm" &&
                  step.pbmTrips &&
                  step.pbmTrips.length > 0 ? (
                  <div className="space-y-3">
                    {step.pbmTrips.map((trip) => {
                      const isVoid = trip.status === "void";
                      const isCompleted = trip.status === "completed";
                      return (
                        <div
                          key={trip.id}
                          className="rounded-xl border border-slate-200 bg-white p-3.5"
                        >
                          <div className="flex items-center justify-between gap-2 pb-2.5 border-b border-slate-100">
                            <span className="text-xs font-bold text-[#06283A]">
                              Perjalanan #{trip.tripNo}
                            </span>
                            <span
                              className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                isVoid
                                  ? "bg-red-50 text-red-700"
                                  : isCompleted
                                    ? "bg-emerald-50 text-emerald-700"
                                    : "bg-slate-100 text-slate-700"
                              }`}
                            >
                              {isVoid
                                ? "Dibatalkan (Void)"
                                : isCompleted
                                  ? "Selesai"
                                  : "Berjalan"}
                            </span>
                          </div>
                          {isVoid && trip.voidReason && (
                            <p className="mt-2 text-xs text-red-600">
                              Alasan void: {trip.voidReason}
                              {trip.voidedByName
                                ? ` (${trip.voidedByName})`
                                : ""}
                            </p>
                          )}
                          <div className="mt-2.5 grid grid-cols-1 gap-2 sm:grid-cols-3">
                            {[
                              {
                                label: "1. Ke Anchorage",
                                at: trip.departedAt,
                                by: trip.departedByName,
                                lat: trip.departedLat,
                                lng: trip.departedLng,
                              },
                              {
                                label: "2. Tiba MV",
                                at: trip.arrivedAt,
                                by: trip.arrivedByName,
                                lat: trip.arrivedLat,
                                lng: trip.arrivedLng,
                              },
                              {
                                label: "3. Onboard MV",
                                at: trip.onboardAt,
                                by: trip.onboardByName,
                                lat: trip.onboardLat,
                                lng: trip.onboardLng,
                              },
                            ].map((m) => (
                              <div
                                key={m.label}
                                className="rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2"
                              >
                                <p className="text-[11px] font-semibold text-slate-800">
                                  {m.label}
                                </p>
                                {m.at ? (
                                  <>
                                    <p className="mt-0.5 text-[11px] text-slate-600">
                                      {new Date(m.at).toLocaleString("id-ID", {
                                        day: "numeric",
                                        month: "short",
                                        hour: "2-digit",
                                        minute: "2-digit",
                                      })}
                                      {m.by ? ` · ${m.by}` : ""}
                                    </p>
                                    {m.lat != null && m.lng != null && (
                                      <p className="mt-0.5 text-[10px] text-slate-500 tabular-nums">
                                        {m.lat.toFixed(5)}, {m.lng.toFixed(5)}
                                      </p>
                                    )}
                                  </>
                                ) : (
                                  <p className="mt-0.5 text-[11px] text-slate-400">
                                    Belum dicatat
                                  </p>
                                )}
                              </div>
                            ))}
                          </div>
                        </div>
                      );
                    })}
                  </div>
                ) : (
                  <SectionBody
                    section={activeGeneralSection}
                    formValuesMap={fallbackValuesMap}
                    photos={fallbackPhotos}
                    onOpenLightbox={(url, caption) =>
                      setLightbox({ url, caption })
                    }
                  />
                )}
              </div>
            )}
          </div>
        </div>
      ) : (
        noMovements &&
        !hasGeneralTasks && (
          <ArmadaPanel
            step={step}
            scope="CHECKPOINT"
            report={fallbackReport}
            photos={fallbackPhotos}
            onOpenLightbox={(url, caption) => setLightbox({ url, caption })}
          />
        )
      )}

      {/* ── Lightbox modal ── */}
      {lightbox && (
        <div
          role="dialog"
          aria-modal="true"
          aria-label={lightbox.caption ?? "Foto Dokumentasi"}
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4"
          onClick={() => setLightbox(null)}
        >
          <div
            className="relative w-full max-w-2xl overflow-hidden rounded-2xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-slate-100 px-5 py-3">
              <p className="text-sm font-semibold text-slate-900">
                {lightbox.caption ?? "Foto Dokumentasi"}
              </p>
              <div className="flex items-center gap-2">
                <Button
                  variant="outline"
                  size="sm"
                  onClick={() => handleDownload(lightbox.url, lightbox.caption)}
                >
                  <Download />
                  Unduh
                </Button>
                <Button
                  variant="icon"
                  size="icon-sm"
                  aria-label="Tutup pratinjau"
                  title="Tutup"
                  onClick={() => setLightbox(null)}
                >
                  <X />
                </Button>
              </div>
            </div>
            <div className="flex max-h-[75vh] items-center justify-center bg-slate-950 p-4">
              <img
                src={lightbox.url}
                alt={lightbox.caption ?? "Foto"}
                className="max-h-[70vh] w-auto object-contain rounded-xl"
              />
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
