import React, { useState, useEffect, useRef } from "react";
import {
  ChevronLeft,
  ChevronRight,
  ChevronDown,
  Download,
  X,
} from "lucide-react";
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
  if (Array.isArray(raw)) {
    return raw
      .map((v) => String(v ?? "").trim())
      .filter(Boolean)
      .join(", ");
  }
  if (typeof raw === "object") {
    const obj = raw as Record<string, unknown>;
    if ("checked" in obj) {
      const ts = obj.timestamp ?? obj.event_at ?? obj.time;
      if (obj.checked) {
        if (typeof ts === "string" && ts) {
          try {
            const formatted = new Date(ts).toLocaleString("id-ID", {
              day: "numeric",
              month: "short",
              hour: "2-digit",
              minute: "2-digit",
            });
            return `Terkonfirmasi · ${formatted}`;
          } catch {
            return "Terkonfirmasi";
          }
        }
        return "Terkonfirmasi";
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
  return str;
}

function statusLabel(raw: string): string {
  const s = raw.toLowerCase();
  if (s === "completed" || s === "selesai") return "Selesai";
  if (s === "in_progress" || s === "aktif" || s === "draft" || s === "partial")
    return "Berlangsung";
  return "Menunggu";
}

function statusVariant(raw: string): "done" | "active" | "idle" {
  const s = raw.toLowerCase();
  if (s === "completed" || s === "selesai") return "done";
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
      ? "bg-[#06283A]/8 text-[#06283A] border border-[#06283A]/15"
      : v === "active"
        ? "bg-amber-50 text-amber-700 border border-amber-200/80"
        : "bg-zinc-50 text-zinc-400 border border-zinc-200";
  return (
    <span
      className={`inline-flex items-center gap-1.5 rounded-md px-2 py-0.5 text-[10px] font-semibold tracking-wide ${cls}`}
    >
      <span
        className={`h-1.5 w-1.5 rounded-full ${v === "done" ? "bg-[#06283A]" : v === "active" ? "bg-amber-500" : "bg-zinc-300"}`}
      />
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
  const sectionSlotKeys = new Set(section.photoSlots.map((s) => s.key));
  const sectionPhotos = photos.filter(
    (p) => p.fieldKey && sectionSlotKeys.has(p.fieldKey),
  );

  return (
    <div className="px-4 py-3.5 space-y-3.5">
      {showHeader && section.title && (
        <div className="flex items-center justify-between border-b border-zinc-100 pb-1.5">
          <p className="text-[11px] font-semibold text-zinc-900">
            {section.title}
          </p>
          <span className="text-[9.5px] font-medium text-zinc-400">
            {section.fields.length} Field · {section.photoSlots.length} Foto
          </span>
        </div>
      )}

      {section.fields.length > 0 && (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2 md:grid-cols-3">
          {section.fields.map((field) => {
            const rawVal =
              formValuesMap.get(field.key) ??
              (field.key === "total_dipindah"
                ? formValuesMap.get("jumlah_dipindah_sesi")
                : undefined);
            const formatted = formatFieldValue(rawVal);
            const isFilled = Boolean(formatted);
            return (
              <div
                key={field.key}
                className={`rounded-lg border px-2.5 py-1.5 transition-colors ${
                  isFilled
                    ? "border-zinc-200/80 bg-zinc-50/40"
                    : "border-dashed border-zinc-200 bg-white"
                }`}
              >
                <span className="block text-[9.5px] font-medium uppercase tracking-wider text-zinc-400">
                  {field.label}
                </span>
                <span
                  className={`mt-0.5 block text-[11px] leading-snug ${
                    isFilled
                      ? "font-semibold text-zinc-900"
                      : "font-normal text-zinc-300 italic"
                  }`}
                >
                  {formatted || "Belum diisi"}
                </span>
              </div>
            );
          })}
        </div>
      )}

      {section.photoSlots.length > 0 && (
        <div>
          <p className="mb-2 text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
            Dokumentasi Foto ({sectionPhotos.length}/{section.photoSlots.length}
            )
          </p>
          <div className="grid grid-cols-3 gap-2.5 sm:grid-cols-4 md:grid-cols-5">
            {section.photoSlots.map((slot) => {
              const slotPhotos = sectionPhotos.filter(
                (p) => p.fieldKey === slot.key,
              );
              if (slotPhotos.length === 0) {
                return (
                  <div
                    key={slot.key}
                    className="flex flex-col items-center justify-center rounded-lg border border-dashed border-zinc-200 bg-zinc-50/50 p-2.5 text-center aspect-square"
                  >
                    <span className="h-1.5 w-1.5 rounded-full bg-zinc-300 mb-1" />
                    <span className="line-clamp-2 text-[10px] leading-tight text-zinc-500">
                      {slot.label}
                    </span>
                    <span className="mt-0.5 text-[9px] text-zinc-300 italic">
                      Kosong
                    </span>
                  </div>
                );
              }
              return slotPhotos.map((photo, idx) => {
                const caption =
                  photo.caption ||
                  (slotPhotos.length > 1
                    ? `${slot.label} #${idx + 1}`
                    : slot.label);
                return (
                  <div
                    key={photo.id}
                    className="group flex flex-col overflow-hidden rounded-lg border border-zinc-200/80 bg-white shadow-2xs hover:border-zinc-300 transition"
                  >
                    <button
                      type="button"
                      onClick={() => onOpenLightbox(photo.photoUrl, caption)}
                      className="relative aspect-square w-full overflow-hidden bg-zinc-100 cursor-pointer"
                    >
                      <img
                        src={photo.photoUrl}
                        alt={caption}
                        className="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
                      />
                    </button>
                    <div className="px-2 py-1.5 border-t border-zinc-100 bg-zinc-50/50">
                      <p className="line-clamp-1 text-[10px] font-medium text-zinc-600">
                        {caption}
                      </p>
                    </div>
                  </div>
                );
              });
            })}
          </div>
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
    <div className="divide-y divide-zinc-100">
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
        <div className="px-4 py-3.5">
          <p className="mb-2 text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
            Foto Dokumentasi Lainnya ({unmappedPhotos.length})
          </p>
          <div className="grid grid-cols-3 gap-2.5 sm:grid-cols-4 md:grid-cols-5">
            {unmappedPhotos.map((photo, idx) => {
              const caption = photo.caption || `Foto ${idx + 1}`;
              return (
                <div
                  key={photo.id}
                  className="group flex flex-col overflow-hidden rounded-lg border border-zinc-200/80 bg-white shadow-2xs hover:border-zinc-300 transition"
                >
                  <button
                    type="button"
                    onClick={() => onOpenLightbox(photo.photoUrl, caption)}
                    className="relative aspect-square w-full overflow-hidden bg-zinc-100 cursor-pointer"
                  >
                    <img
                      src={photo.photoUrl}
                      alt={caption}
                      className="h-full w-full object-cover transition-transform duration-300 group-hover:scale-105"
                    />
                  </button>
                  <div className="px-2 py-1.5 border-t border-zinc-100 bg-zinc-50/50">
                    <p className="line-clamp-1 text-[10px] font-medium text-zinc-600">
                      {caption}
                    </p>
                  </div>
                </div>
              );
            })}
          </div>
        </div>
      )}

      {!hasAnyData && (
        <div className="px-4 py-6 text-center">
          <p className="text-xs text-zinc-400 italic">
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
  const contentRef = useRef<HTMLDivElement>(null);

  return (
    <div
      className={`overflow-hidden rounded-xl border transition-colors ${
        isOpen
          ? "border-zinc-300/90 shadow-2xs"
          : "border-zinc-200/80 hover:border-zinc-300"
      } bg-white`}
    >
      <button
        type="button"
        onClick={onToggle}
        className="flex w-full items-center gap-3 px-4 py-2.5 text-left cursor-pointer"
      >
        <div className="min-w-0 flex-1">
          <span className="block truncate text-[11.5px] font-semibold text-zinc-900">
            {label}
          </span>
          {subtitle && (
            <span className="block text-[9.5px] text-zinc-400">{subtitle}</span>
          )}
        </div>
        <StatusPill raw={statusRaw} />
        <ChevronDown
          className={`h-3.5 w-3.5 shrink-0 text-zinc-400 transition-transform duration-200 ${
            isOpen ? "rotate-180" : ""
          }`}
        />
      </button>

      <div
        ref={contentRef}
        style={{
          maxHeight: isOpen
            ? contentRef.current
              ? contentRef.current.scrollHeight + "px"
              : "9999px"
            : "0px",
          overflow: "hidden",
          transition: "max-height 0.25s cubic-bezier(0.4,0,0.2,1)",
        }}
      >
        <div className="border-t border-zinc-100">{children}</div>
      </div>
    </div>
  );
}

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

  const [openMovementId, setOpenMovementId] = useState<string | null>(
    movements[0]?.id ?? null,
  );
  const [openGeneralSectionKey, setOpenGeneralSectionKey] = useState<
    string | null
  >(null);
  const [lightbox, setLightbox] = useState<{
    url: string;
    caption?: string;
  } | null>(null);

  const rawStatus = (step.status ?? "pending").toLowerCase();
  const isCompleted = rawStatus === "completed" || rawStatus === "selesai";
  const isInProgress = rawStatus === "in_progress" || rawStatus === "aktif";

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
    hasCheckpointScopeInSnapshot(step.templateSnapshot) ||
    generalSections.length > 0 ||
    Boolean(
      fallbackReport &&
      (fallbackValues.length > 0 ||
        fallbackPhotos.length > 0 ||
        Boolean(fallbackReport.description)),
    );

  // Reset open states when changing step; auto-open first general section that has data (or first section)
  useEffect(() => {
    setOpenMovementId(movements[0]?.id ?? null);
    if (generalSections.length > 0) {
      const firstFilled = generalSections.find((sec) => {
        const { filledCount } = resolveSectionStatus(
          sec,
          fallbackValuesMap,
          fallbackPhotos,
        );
        return filledCount > 0;
      });
      setOpenGeneralSectionKey((firstFilled ?? generalSections[0]).key);
    } else {
      setOpenGeneralSectionKey(null);
    }
  }, [step.checkpointId]);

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

  return (
    <div className="rounded-xl border border-zinc-200/80 bg-white shadow-2xs overflow-hidden">
      {/* ── Step header ── */}
      <div className="flex flex-col gap-2.5 border-b border-zinc-100 bg-zinc-50/50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <div className="flex items-center gap-2 mb-0.5">
            <span className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
              Tahap {step.order} dari {totalSteps}
            </span>
            <StatusPill raw={step.status} />
          </div>
          <h2 className="text-xs font-semibold text-zinc-900 leading-tight">
            {step.title}
          </h2>
        </div>

        {/* Prev / Next */}
        <div className="flex items-center gap-1.5">
          <button
            type="button"
            disabled={!hasPrev}
            onClick={onPrevStep}
            className={`inline-flex items-center gap-1 rounded-lg border px-2.5 py-1 text-[11px] font-medium transition ${
              hasPrev
                ? "border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 cursor-pointer"
                : "border-zinc-100 bg-zinc-50 text-zinc-300 cursor-not-allowed"
            }`}
          >
            <ChevronLeft className="h-3.5 w-3.5" />
            Sebelumnya
          </button>
          <button
            type="button"
            disabled={!hasNext}
            onClick={onNextStep}
            className={`inline-flex items-center gap-1 rounded-lg border px-2.5 py-1 text-[11px] font-medium transition ${
              hasNext
                ? "border-zinc-200 bg-white text-zinc-700 hover:bg-zinc-50 cursor-pointer"
                : "border-zinc-100 bg-zinc-50 text-zinc-300 cursor-not-allowed"
            }`}
          >
            Berikutnya
            <ChevronRight className="h-3.5 w-3.5" />
          </button>
        </div>
      </div>

      {/* ── Body ── */}
      <div className="p-4 space-y-4">
        {/* Laporan Umum Tahap — terpisah per laporan (bukan digabung) */}
        {hasGeneralTasks && generalSections.length > 0 && (
          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <p className="text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
                Laporan Umum Tahap ({generalSections.length})
              </p>
            </div>
            <div className="space-y-2">
              {generalSections.map((section) => {
                const { statusRaw, filledCount, totalCount } =
                  resolveSectionStatus(
                    section,
                    fallbackValuesMap,
                    fallbackPhotos,
                  );
                const isOpen = openGeneralSectionKey === section.key;
                return (
                  <ReportAccordionCard
                    key={section.key}
                    label={section.title ?? "Laporan Umum"}
                    subtitle={`${filledCount}/${totalCount} item terisi`}
                    statusRaw={statusRaw}
                    isOpen={isOpen}
                    onToggle={() =>
                      setOpenGeneralSectionKey(isOpen ? null : section.key)
                    }
                  >
                    <SectionBody
                      section={section}
                      formValuesMap={fallbackValuesMap}
                      photos={fallbackPhotos}
                      onOpenLightbox={(url, caption) =>
                        setLightbox({ url, caption })
                      }
                    />
                  </ReportAccordionCard>
                );
              })}
            </div>
          </div>
        )}

        {/* Case A: multi-armada → accordion per armada */}
        {movements.length > 1 && (
          <div className="space-y-2.5">
            <div className="flex flex-wrap items-center justify-between gap-2 pb-1.5 border-b border-zinc-100">
              <p className="text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
                Laporan Armada ({movements.length} Armada)
              </p>
              <div className="flex flex-wrap gap-1">
                {movements.map((m, idx) => {
                  const isSelected = openMovementId === m.id;
                  return (
                    <button
                      key={m.id}
                      type="button"
                      onClick={() => setOpenMovementId(m.id)}
                      className={`px-2.5 py-1 rounded-md text-[11px] font-medium transition cursor-pointer border ${
                        isSelected
                          ? "bg-[#06283A] text-white border-[#06283A]"
                          : "bg-zinc-50 text-zinc-600 border-zinc-200 hover:bg-zinc-100"
                      }`}
                    >
                      {m.name || `Armada ${idx + 1}`}
                    </button>
                  );
                })}
              </div>
            </div>
            <div className="space-y-2">
              {movements.map((m) => {
                const isOpen = openMovementId === m.id;
                const mReport = m.report;
                const mPhotos = mReport?.photos ?? [];

                return (
                  <ReportAccordionCard
                    key={m.id}
                    label={m.name}
                    statusRaw={m.status}
                    isOpen={isOpen}
                    onToggle={() => setOpenMovementId(isOpen ? null : m.id)}
                  >
                    <ArmadaPanel
                      step={step}
                      scope="MOVEMENT"
                      report={mReport}
                      photos={mPhotos}
                      onOpenLightbox={(url, caption) =>
                        setLightbox({ url, caption })
                      }
                    />
                    {m.dischargeSessions && (
                      <DischargeSessionList
                        data={m.dischargeSessions}
                        onOpenLightbox={(url, caption) =>
                          setLightbox({ url, caption })
                        }
                      />
                    )}
                  </ReportAccordionCard>
                );
              })}
            </div>
          </div>
        )}

        {/* Case B: single armada → tampil langsung terpisah per sub-laporan */}
        {movements.length === 1 && (
          <div className="space-y-2">
            <p className="text-[10px] font-semibold uppercase tracking-wider text-zinc-400">
              Laporan Armada · {movements[0].name}
            </p>
            <div className="rounded-xl border border-zinc-200/80 bg-white overflow-hidden">
              <ArmadaPanel
                step={step}
                scope="MOVEMENT"
                report={movements[0].report}
                photos={movements[0].report?.photos ?? []}
                onOpenLightbox={(url, caption) => setLightbox({ url, caption })}
              />
              {movements[0].dischargeSessions && (
                <DischargeSessionList
                  data={movements[0].dischargeSessions}
                  onOpenLightbox={(url, caption) => setLightbox({ url, caption })}
                />
              )}
            </div>
          </div>
        )}

        {/* Case C: tidak ada movement & tidak ada task umum → fallback */}
        {noMovements && !hasGeneralTasks && (
          <ArmadaPanel
            step={step}
            scope="CHECKPOINT"
            report={fallbackReport}
            photos={fallbackPhotos}
            onOpenLightbox={(url, caption) => setLightbox({ url, caption })}
          />
        )}
      </div>

      {/* ── Lightbox modal ── */}
      {lightbox && (
        <div
          role="dialog"
          aria-modal="true"
          className="fixed inset-0 z-50 flex items-center justify-center bg-black/80 backdrop-blur-sm p-4"
          onClick={() => setLightbox(null)}
        >
          <div
            className="relative w-full max-w-lg overflow-hidden rounded-xl bg-white shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between border-b border-zinc-100 px-4 py-2.5">
              <p className="text-xs font-semibold text-zinc-900">
                {lightbox.caption ?? "Foto Dokumentasi"}
              </p>
              <div className="flex items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => handleDownload(lightbox.url, lightbox.caption)}
                  className="inline-flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-2.5 py-1 text-[11px] font-medium text-zinc-700 hover:bg-zinc-50 transition cursor-pointer"
                >
                  <Download className="h-3.5 w-3.5" />
                  Unduh
                </button>
                <button
                  type="button"
                  onClick={() => setLightbox(null)}
                  className="rounded-lg p-1 text-zinc-400 hover:bg-zinc-100 transition cursor-pointer"
                >
                  <X className="h-4 w-4" />
                </button>
              </div>
            </div>
            <div className="flex max-h-[65vh] items-center justify-center bg-zinc-950 p-3">
              <img
                src={lightbox.url}
                alt={lightbox.caption ?? "Foto"}
                className="max-h-[62vh] w-auto object-contain rounded-lg"
              />
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
