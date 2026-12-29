import { useState, useMemo, useEffect, useRef } from "react";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { Check, ChevronDown, ChevronLeft, ChevronRight, Search, X } from "lucide-react";
import { Button, buttonVariants } from "@/Components/ui/button";
import { cn } from "@/lib/utils";
import DashboardLayout from "@/Layouts/DashboardLayout";
import PageHeader from "@/Components/PageHeader";
import type { WorkSession, FieldWorker, SessionStage } from "./types";
import { STAGE_LABELS } from "./types";
import { mockWorkSessions, mockFieldWorkers } from "./mockData";
import { useAutoRefresh } from "@/hooks/useAutoRefresh";

interface ShowProps {
  session?: WorkSession | null;
  requestedId?: string;
  fieldWorkers?: FieldWorker[];
  canEditAllocation?: boolean;
}

function getStageWorkers(
  stage: SessionStage,
  fieldWorkers: FieldWorker[],
  overrideWorkerIds?: string[],
): FieldWorker[] {
  const resolveWorker = (
    id: string,
    fallback?: { name?: string; email?: string; phone?: string },
  ): FieldWorker | null => {
    if (!id) return null;
    const fromList = fieldWorkers.find((w) => w.id === id);
    if (fromList) return fromList;
    if (fallback?.name) {
      return {
        id,
        name: fallback.name,
        email: fallback.email,
        phone: fallback.phone,
      };
    }
    return null;
  };

  const result: FieldWorker[] = [];
  const seen = new Set<string>();

  if (overrideWorkerIds !== undefined) {
    overrideWorkerIds.forEach((id) => {
      if (!id || seen.has(id)) return;
      const resolved = resolveWorker(id);
      if (resolved) {
        seen.add(id);
        result.push(resolved);
      }
    });
    return result;
  }

  if (stage.workers && stage.workers.length > 0) {
    const sorted = [...stage.workers].sort(
      (a, b) => (b.is_primary ? 1 : 0) - (a.is_primary ? 1 : 0),
    );
    sorted.forEach((w) => {
      if (!w.id || seen.has(w.id)) return;
      const resolved = resolveWorker(w.id, w);
      if (resolved) {
        seen.add(w.id);
        result.push(resolved);
      }
    });
  }

  if (
    result.length === 0 &&
    stage.pic_user?.id &&
    !seen.has(stage.pic_user.id)
  ) {
    const resolved = resolveWorker(stage.pic_user.id, stage.pic_user);
    if (resolved) {
      result.push(resolved);
    }
  }

  return result;
}

function getInitials(name?: string): string {
  if (!name) return "—";
  const parts = name.trim().split(/\s+/);
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

function formatSessionDate(raw?: string): string {
  if (!raw) return "—";
  const normalized = raw.includes("T") ? raw : raw.replace(" ", "T");
  const date = new Date(normalized);
  if (Number.isNaN(date.getTime())) return raw;

  const months = [
    "Jan",
    "Feb",
    "Mar",
    "Apr",
    "Mei",
    "Jun",
    "Jul",
    "Agu",
    "Sep",
    "Okt",
    "Nov",
    "Des",
  ];
  const day = date.getDate();
  const month = months[date.getMonth()];
  const year = date.getFullYear();
  const hours = String(date.getHours()).padStart(2, "0");
  const minutes = String(date.getMinutes()).padStart(2, "0");
  return `${day} ${month} ${year}, ${hours}:${minutes}`;
}

interface InlinePicSelectProps {
  workers: FieldWorker[];
  value: string[];
  lockedPrimaryId?: string;
  onChange: (workerIds: string[]) => void;
}

function InlinePicSelect({
  workers,
  value,
  lockedPrimaryId,
  onChange,
}: InlinePicSelectProps) {
  const [isOpen, setIsOpen] = useState(false);
  const [query, setQuery] = useState("");
  const containerRef = useRef<HTMLDivElement>(null);
  const searchRef = useRef<HTMLInputElement>(null);

  const selectedWorkers = useMemo(() => {
    return value
      .map((id) => workers.find((w) => w.id === id))
      .filter((w): w is FieldWorker => Boolean(w));
  }, [workers, value]);

  const filteredWorkers = useMemo(() => {
    if (!query.trim()) return workers;
    const q = query.toLowerCase().trim();
    return workers.filter(
      (w) =>
        w.name.toLowerCase().includes(q) ||
        (w.email && w.email.toLowerCase().includes(q)) ||
        (w.phone && w.phone.toLowerCase().includes(q)),
    );
  }, [workers, query]);

  useEffect(() => {
    if (!isOpen) return;
    const handleOutside = (e: MouseEvent) => {
      if (
        containerRef.current &&
        !containerRef.current.contains(e.target as Node)
      ) {
        setIsOpen(false);
      }
    };
    const handleKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setIsOpen(false);
    };
    document.addEventListener("mousedown", handleOutside);
    document.addEventListener("keydown", handleKey);
    return () => {
      document.removeEventListener("mousedown", handleOutside);
      document.removeEventListener("keydown", handleKey);
    };
  }, [isOpen]);

  useEffect(() => {
    if (isOpen && searchRef.current) {
      searchRef.current.focus();
    }
  }, [isOpen]);

  const toggleWorker = (workerId: string) => {
    if (lockedPrimaryId && workerId === lockedPrimaryId) {
      return;
    }
    if (value.includes(workerId)) {
      onChange(value.filter((id) => id !== workerId));
    } else {
      onChange([...value, workerId]);
    }
  };

  const promoteToPrimary = (workerId: string, e: React.MouseEvent) => {
    e.stopPropagation();
    if (lockedPrimaryId) return;
    const others = value.filter((id) => id !== workerId);
    onChange([workerId, ...others]);
  };

  const primaryWorker = selectedWorkers[0] || null;
  const extraCount = Math.max(0, selectedWorkers.length - 1);

  return (
    <div ref={containerRef} className="relative flex-1 min-w-0">
      <button
        type="button"
        onClick={() => setIsOpen((prev) => !prev)}
        className={`w-full h-9 px-3 rounded-lg border bg-white flex items-center justify-between gap-2 text-left transition-all cursor-pointer ${
          isOpen
            ? "border-slate-400 ring-2 ring-slate-100"
            : "border-slate-200 hover:border-slate-300"
        }`}
      >
        <div className="flex items-center gap-2 min-w-0">
          {primaryWorker ? (
            <>
              <span className="w-5 h-5 rounded-full bg-slate-100 text-[#06283A] text-[9px] font-semibold flex items-center justify-center shrink-0">
                {getInitials(primaryWorker.name)}
              </span>
              <span className="text-xs font-medium text-[#06283A] truncate">
                {primaryWorker.name}
              </span>
              {extraCount > 0 ? (
                <span className="text-[11px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 shrink-0">
                  +{extraCount} pendamping
                </span>
              ) : (
                primaryWorker.email && (
                  <span className="text-[11px] text-slate-400 truncate hidden sm:inline">
                    &middot; {primaryWorker.email}
                  </span>
                )
              )}
            </>
          ) : (
            <span className="text-xs text-slate-400">
              Pilih petugas lapangan
            </span>
          )}
        </div>

        <ChevronDown
          size={14}
          className={`text-slate-400 shrink-0 transition-transform duration-150 ${
            isOpen ? "rotate-180 text-slate-600" : ""
          }`}
        />
      </button>

      {isOpen && (
        <div className="absolute z-40 left-0 right-0 mt-1.5 bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          {workers.length > 4 && (
            <div className="p-2 border-b border-slate-100 flex items-center gap-2 bg-slate-50/70">
              <Search size={13} className="text-slate-400 ml-1 shrink-0" />
              <input
                ref={searchRef}
                type="text"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder="Cari petugas..."
                className="w-full text-xs bg-transparent text-[#06283A] placeholder:text-slate-400 focus:outline-none"
              />
            </div>
          )}

          <div className="max-h-56 overflow-y-auto py-1">
            {filteredWorkers.length === 0 ? (
              <p className="py-4 text-center text-[11px] text-slate-400">
                Petugas tidak ditemukan.
              </p>
            ) : (
              filteredWorkers.map((w) => {
                const selectedIndex = value.indexOf(w.id);
                const isSelected = selectedIndex !== -1;
                const isPrimary = selectedIndex === 0;
                const isLockedPrimary = Boolean(
                  lockedPrimaryId && w.id === lockedPrimaryId,
                );

                return (
                  <div
                    key={w.id}
                    role="button"
                    tabIndex={isLockedPrimary ? -1 : 0}
                    onClick={() => toggleWorker(w.id)}
                    onKeyDown={(e) => {
                      if (
                        !isLockedPrimary &&
                        (e.key === "Enter" || e.key === " ")
                      ) {
                        e.preventDefault();
                        toggleWorker(w.id);
                      }
                    }}
                    className={`w-full px-3 py-2 flex items-center justify-between gap-2.5 text-left transition-colors ${
                      isLockedPrimary
                        ? "bg-slate-50/90 cursor-default"
                        : isSelected
                          ? "bg-slate-50 cursor-pointer"
                          : "hover:bg-slate-50/70 cursor-pointer"
                    }`}
                  >
                    <div className="flex items-center gap-2.5 min-w-0">
                      <span className="w-6 h-6 rounded-full bg-slate-100 text-slate-600 text-[10px] font-semibold flex items-center justify-center shrink-0">
                        {getInitials(w.name)}
                      </span>
                      <div className="min-w-0">
                        <div className="flex items-center gap-1.5">
                          <span className="text-xs font-medium text-[#06283A] truncate">
                            {w.name}
                          </span>
                          {isPrimary && (
                            <span className="text-[10px] px-1.5 rounded bg-slate-200/80 text-slate-700 font-medium shrink-0">
                              {isLockedPrimary ? "Utama · Tetap" : "Utama"}
                            </span>
                          )}
                        </div>
                        {w.email && (
                          <p className="text-[11px] text-slate-400 truncate">
                            {w.email}
                          </p>
                        )}
                      </div>
                    </div>

                    <div className="flex items-center gap-2 shrink-0">
                      {isSelected && !isPrimary && !lockedPrimaryId && (
                        <Button
                          variant="ghost"
                          size="sm"
                          onClick={(e) => promoteToPrimary(w.id, e)}
                          className="h-6 px-2 text-[10px] font-medium text-slate-500 hover:text-[#06283A]"
                        >
                          Jadikan Utama
                        </Button>
                      )}

                      <span
                        className={`w-4 h-4 rounded border flex items-center justify-center ${
                          isLockedPrimary
                            ? "border-slate-300 bg-slate-200 text-slate-500"
                            : isSelected
                              ? "border-[#06283A] bg-[#06283A] text-white"
                              : "border-slate-300 bg-white"
                        }`}
                      >
                        {isSelected && <Check size={10} strokeWidth={3} />}
                      </span>
                    </div>
                  </div>
                );
              })
            )}
          </div>

          <div className="px-3 py-2 border-t border-slate-100 bg-slate-50/50 flex items-center justify-between text-[11px] text-slate-400">
            <span>{selectedWorkers.length} petugas dipilih</span>
            <Button
              variant="ghost"
              size="sm"
              onClick={() => setIsOpen(false)}
              className="h-6 px-2 text-[11px] font-medium text-slate-600 hover:text-[#06283A]"
            >
              Selesai
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}

export default function KelolaSesiShow({
  session: propSession,
  requestedId: propRequestedId,
  fieldWorkers: propFieldWorkers,
  canEditAllocation: propCanEditAllocation,
}: ShowProps) {
  const page = usePage<{
    session?: WorkSession | null;
    requestedId?: string;
    fieldWorkers?: FieldWorker[];
    canEditAllocation?: boolean;
    flash?: { success?: string };
    errors?: Record<string, string>;
  }>();
  const pageProps = page.props;
  const canEditAllocation = Boolean(
    propCanEditAllocation ?? pageProps.canEditAllocation ?? false,
  );

  const requestedId = useMemo(() => {
    if (propRequestedId) return propRequestedId;
    if (pageProps.requestedId) return pageProps.requestedId;
    const segments = (page.url || "").split("?")[0].split("/").filter(Boolean);
    return segments[segments.length - 1] || "";
  }, [propRequestedId, pageProps.requestedId, page.url]);

  const serverSession = propSession ?? pageProps.session ?? null;

  const session = useMemo(() => {
    if (serverSession) return serverSession;
    if (!requestedId) return null;
    return (
      mockWorkSessions.find(
        (s) =>
          s.id.toLowerCase() === requestedId.toLowerCase() ||
          s.sessionId.toLowerCase() === requestedId.toLowerCase(),
      ) || null
    );
  }, [serverSession, requestedId]);

  const isMockSession = !serverSession && Boolean(session);

  const fieldWorkers = useMemo(() => {
    const raw = propFieldWorkers || pageProps.fieldWorkers || [];
    return raw.length > 0 ? raw : mockFieldWorkers;
  }, [propFieldWorkers, pageProps.fieldWorkers]);

  const stages = useMemo(() => session?.stages || [], [session?.stages]);
  const isSessionDelivered =
    session?.status === "delivered" || session?.status === "selesai";

  // Batch PIC editing state (Multi-PIC: index 0 = PIC Utama, sisanya = Pendamping)
  const [isBatchEditing, setIsBatchEditing] = useState(false);
  const [batchDrafts, setBatchDrafts] = useState<Record<string, string[]>>({});
  const [isSaving, setIsSaving] = useState(false);
  const [picOverrides, setPicOverrides] = useState<Record<string, string[]>>(
    {},
  );
  const [savedMessage, setSavedMessage] = useState<string | null>(null);
  const [showAllUnitsModal, setShowAllUnitsModal] = useState(false);
  const [unitSearch, setUnitSearch] = useState("");
  const [unitPage, setUnitPage] = useState(1);

  useEffect(() => {
    setIsBatchEditing(false);
    setBatchDrafts({});
    setPicOverrides({});
    setSavedMessage(null);
    setShowAllUnitsModal(false);
    setUnitSearch("");
    setUnitPage(1);
  }, [session?.id]);

  useAutoRefresh({
    only: ["session"],
    intervalMs: 25000,
    enabled:
      Boolean(session) &&
      !isMockSession &&
      !isSessionDelivered &&
      !isBatchEditing,
  });

  if (!session) {
    return (
      <DashboardLayout>
        <Head title="Detail Sesi — Global Trans Djaya" />
        <div className="space-y-6">
          <PageHeader
            title="Sesi Tidak Ditemukan"
            subtitle="Data sesi pekerja tidak ditemukan atau sudah dihapus."
            breadcrumbs={[
              { label: "Worker Sessions", href: "/sesi-pekerja" },
              { label: requestedId || "Detail" },
            ]}
          />
          <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-12 text-center space-y-4">
            <p className="text-sm font-medium text-gray-600">
              Sesi{" "}
              <span className="font-mono font-semibold text-[#06283A]">
                {requestedId}
              </span>{" "}
              tidak ditemukan.
            </p>
            <Link
              href="/sesi-pekerja"
              className={cn(
                buttonVariants({ variant: "primary", size: "lg" }),
                "bg-[#F6C343] text-[#06283A] hover:bg-[#E5B232] active:bg-[#D4A226] focus-visible:ring-[#F6C343]/50",
              )}
            >
              Kembali ke Worker Sessions
            </Link>
          </div>
        </div>
      </DashboardLayout>
    );
  }

  const allUnits = session.units ?? [];
  const unitSummary = (() => {
    if (allUnits.length === 0) {
      return session.cargoName || session.unitName || "—";
    }
    if (allUnits.length <= 3) {
      return allUnits
        .map((u) => `${u.unit_name}${u.quantity > 1 ? ` ×${u.quantity}` : ""}`)
        .join(", ");
    }
    const preview = allUnits
      .slice(0, 2)
      .map((u) => `${u.unit_name}${u.quantity > 1 ? ` ×${u.quantity}` : ""}`)
      .join(", ");
    return `${preview} (+${allUnits.length - 2} item lainnya)`;
  })();

  const UNIT_PAGE_SIZE = 25;
  const filteredUnits = unitSearch.trim()
    ? allUnits.filter((u) => {
        const q = unitSearch.trim().toLowerCase();
        return (
          u.unit_name.toLowerCase().includes(q) ||
          (u.notes || "").toLowerCase().includes(q)
        );
      })
    : allUnits;
  const totalUnitPages = Math.max(
    1,
    Math.ceil(filteredUnits.length / UNIT_PAGE_SIZE),
  );
  const safeUnitPage = Math.min(unitPage, totalUnitPages);
  const paginatedUnits = filteredUnits.slice(
    (safeUnitPage - 1) * UNIT_PAGE_SIZE,
    safeUnitPage * UNIT_PAGE_SIZE,
  );

  const isInTransit =
    session.status === "in_transit" || session.status === "in_transitS";
  const statusLabel = isSessionDelivered
    ? "Selesai"
    : isInTransit
      ? "Dalam Perjalanan"
      : "Menunggu";

  const assignedStagesCount = stages.filter(
    (st) => getStageWorkers(st, fieldWorkers, picOverrides[st.id]).length > 0,
  ).length;

  const activeStage = stages.find((st) => st.status === "aktif");
  const currentStageLabel = isSessionDelivered
    ? "Selesai di Site"
    : activeStage
      ? activeStage.stage_name ||
        STAGE_LABELS[activeStage.stage_type] ||
        `Tahap ${activeStage.stage_order}`
      : "Belum Dimulai";

  const quantityLabel =
    session.totalQuantity && session.totalQuantity > 0
      ? `${Number(session.totalQuantity).toLocaleString("id-ID")} ${session.cargoUnit || "Unit"}`
      : null;

  const editableStages = stages.filter((st) => st.status !== "selesai");

  const startBatchEdit = () => {
    if (editableStages.length === 0) return;
    setSavedMessage(null);
    const initial: Record<string, string[]> = {};
    editableStages.forEach((st) => {
      initial[st.id] = getStageWorkers(
        st,
        fieldWorkers,
        picOverrides[st.id],
      ).map((w) => w.id);
    });
    setBatchDrafts(initial);
    setIsBatchEditing(true);
  };

  const cancelBatchEdit = () => {
    setIsBatchEditing(false);
    setBatchDrafts({});
  };

  const missingBatchStagesCount = editableStages.filter(
    (st) =>
      Array.from(new Set((batchDrafts[st.id] || []).filter(Boolean))).length ===
      0,
  ).length;

  const hasBatchChanges = editableStages.some((st) => {
    const currentIds = getStageWorkers(
      st,
      fieldWorkers,
      picOverrides[st.id],
    ).map((w) => w.id);
    const draftIds = Array.from(
      new Set((batchDrafts[st.id] || []).filter(Boolean)),
    );
    if (currentIds.length !== draftIds.length) return true;
    return currentIds.some((id, idx) => draftIds[idx] !== id);
  });

  const handleSaveBatchAll = () => {
    if (missingBatchStagesCount > 0 || !hasBatchChanges) return;

    const assignmentsPayload: Record<string, string[]> = {};
    editableStages.forEach((st) => {
      let cleanIds = Array.from(
        new Set((batchDrafts[st.id] || []).filter(Boolean)),
      );
      if (cleanIds.length === 0) return;

      if (st.status === "aktif") {
        const lockedPrimary = getStageWorkers(
          st,
          fieldWorkers,
          picOverrides[st.id],
        )[0]?.id;
        if (lockedPrimary) {
          cleanIds = [
            lockedPrimary,
            ...cleanIds.filter((id) => id !== lockedPrimary),
          ];
        }
      }
      assignmentsPayload[st.id] = cleanIds;
    });

    if (Object.keys(assignmentsPayload).length === 0) return;

    if (isMockSession) {
      setIsSaving(true);
      setTimeout(() => {
        setPicOverrides((prev) => ({ ...prev, ...assignmentsPayload }));
        setSavedMessage(
          "Seluruh penugasan PIC berhasil disimpan. Notifikasi dikirim sekali per petugas.",
        );
        setIsBatchEditing(false);
        setIsSaving(false);
      }, 220);
      return;
    }

    setIsSaving(true);
    router.post(
      `/sesi-pekerja/${session.id}/assign-all`,
      { assignments: assignmentsPayload },
      {
        preserveScroll: true,
        onSuccess: () => {
          setPicOverrides((prev) => ({ ...prev, ...assignmentsPayload }));
          setSavedMessage(
            "Seluruh penugasan PIC berhasil disimpan. Notifikasi dikirim sekali per petugas.",
          );
          setIsBatchEditing(false);
          setBatchDrafts({});
        },
        onFinish: () => setIsSaving(false),
      },
    );
  };

  return (
    <DashboardLayout>
      <Head title={`Sesi ${session.sessionId} — Global Trans Djaya`} />

      <div className="space-y-6">
        {/* ── Page Header ── */}
        <PageHeader
          title={session.sessionId}
          subtitle="Pengelolaan penugasan petugas lapangan (PIC) pada setiap tahapan pengiriman."
          breadcrumbs={[
            { label: "Worker Sessions", href: "/sesi-pekerja" },
            { label: session.sessionId },
          ]}
          actions={
            <Link
              href="/sesi-pekerja"
              className={buttonVariants({ variant: "outline", size: "default" })}
            >
              &larr; Kembali
            </Link>
          }
        />

        {/* ── Notifikasi Sukses / Error ── */}
        {(savedMessage || pageProps.flash?.success) && (
          <div className="px-4 py-3 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-between gap-3 text-xs font-medium text-emerald-800">
            <div className="flex items-center gap-2">
              <Check
                size={15}
                strokeWidth={2.5}
                className="text-emerald-600 shrink-0"
              />
              <span>{savedMessage || pageProps.flash?.success}</span>
            </div>
            <Button
              variant="icon"
              size="icon-sm"
              onClick={() => setSavedMessage(null)}
              className="text-emerald-600 hover:bg-emerald-100 hover:text-emerald-800"
              aria-label="Tutup pesan"
              title="Tutup"
            >
              <X />
            </Button>
          </div>
        )}

        {pageProps.errors?.stage && (
          <div className="px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
            {pageProps.errors.stage}
          </div>
        )}

        {/* ── Split 2-Kolom Layout ── */}
        <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
          {/* ── Kiri (4 Kolom): Informasi Sesi ── */}
          <div className="lg:col-span-4 bg-white rounded-2xl border border-slate-200/70 shadow-2xs overflow-hidden">
            {/* Identitas & Status */}
            <div className="p-5 border-b border-slate-100">
              <div className="flex items-center justify-between gap-2">
                <span className="text-[11px] font-medium text-slate-400">
                  Informasi Sesi
                </span>
                <span
                  className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-medium ${
                    isSessionDelivered
                      ? "bg-emerald-50 text-emerald-700"
                      : isInTransit
                        ? "bg-amber-50 text-amber-800"
                        : "bg-slate-100 text-slate-600"
                  }`}
                >
                  <span
                    className={`w-1.5 h-1.5 rounded-full ${
                      isSessionDelivered
                        ? "bg-emerald-500"
                        : isInTransit
                          ? "bg-[#F5B800]"
                          : "bg-slate-400"
                    }`}
                  />
                  {statusLabel}
                </span>
              </div>

              <p className="text-[15px] font-semibold tracking-tight text-[#06283A] mt-1.5">
                {session.sessionId}
              </p>
              {session.createdAt && (
                <p className="text-[11px] text-slate-400 mt-0.5">
                  Dibuat {formatSessionDate(session.createdAt)}
                </p>
              )}
            </div>

            {/* Detail Pengiriman */}
            <div className="p-5 space-y-4">
              <div className="grid grid-cols-1 gap-3.5">
                <div className="flex items-start justify-between gap-4">
                  <span className="text-[11px] text-slate-400 shrink-0">
                    Pelanggan
                  </span>
                  <span className="text-xs font-medium text-[#06283A] text-right">
                    {session.customerName || "—"}
                  </span>
                </div>

                <div className="flex items-start justify-between gap-4">
                  <span className="text-[11px] text-slate-400 shrink-0">
                    Muatan
                  </span>
                  <div className="text-right min-w-0">
                    <span className="text-xs font-medium text-slate-700 leading-relaxed block">
                      {unitSummary}
                    </span>
                    {allUnits.length > 3 && (
                      <button
                        type="button"
                        onClick={() => {
                          setUnitSearch("");
                          setUnitPage(1);
                          setShowAllUnitsModal(true);
                        }}
                        className="mt-1 text-[11px] font-semibold text-[#06283A] hover:underline cursor-pointer"
                      >
                        Lihat semua ({allUnits.length} item)
                      </button>
                    )}
                  </div>
                </div>

                {quantityLabel && (
                  <div className="flex items-start justify-between gap-4">
                    <span className="text-[11px] text-slate-400 shrink-0">
                      Kuantitas
                    </span>
                    <span className="text-xs font-medium text-slate-700 text-right">
                      {quantityLabel}
                    </span>
                  </div>
                )}

                <div className="flex items-start justify-between gap-4">
                  <span className="text-[11px] text-slate-400 shrink-0">
                    Tahap Saat Ini
                  </span>
                  <span className="text-xs font-medium text-[#06283A] text-right">
                    {currentStageLabel}
                  </span>
                </div>
              </div>

              {(session.origin || session.destination) && (
                <div className="rounded-xl bg-slate-50/70 border border-slate-100 p-3.5">
                  <p className="text-[11px] font-medium text-slate-400 mb-2.5">
                    Rute Pengiriman
                  </p>
                  <div className="relative pl-4 space-y-3 before:content-[''] before:absolute before:left-[3px] before:top-2 before:bottom-2 before:w-px before:bg-slate-200">
                    <div className="relative">
                      <span className="absolute -left-4 top-1 w-[7px] h-[7px] rounded-full bg-[#06283A]" />
                      <p className="text-[10px] text-slate-400 leading-none">
                        Asal
                      </p>
                      <p className="text-xs font-medium text-[#06283A] mt-0.5">
                        {session.origin || "—"}
                      </p>
                    </div>

                    <div className="relative">
                      <span className="absolute -left-4 top-1 w-[7px] h-[7px] rounded-full bg-[#F5B800]" />
                      <p className="text-[10px] text-slate-400 leading-none">
                        Tujuan
                      </p>
                      <p className="text-xs font-medium text-[#06283A] mt-0.5">
                        {session.destination || "—"}
                      </p>
                    </div>
                  </div>
                </div>
              )}

              {session.notes && (
                <div className="pt-3 border-t border-slate-100">
                  <p className="text-[11px] text-slate-400 mb-1">Catatan</p>
                  <p className="text-xs text-slate-600 leading-relaxed">
                    {session.notes}
                  </p>
                </div>
              )}
            </div>

            {/* Footer Kelengkapan PIC */}
            <div className="px-5 py-3.5 bg-slate-50/50 border-t border-slate-100 flex items-center justify-between text-[11px]">
              <span className="text-slate-400">Kelengkapan PIC</span>
              <span
                className={`font-medium ${
                  assignedStagesCount === stages.length && stages.length > 0
                    ? "text-emerald-700"
                    : "text-[#06283A]"
                }`}
              >
                {assignedStagesCount === stages.length && stages.length > 0
                  ? "Seluruh Tahap Terisi"
                  : `${assignedStagesCount} dari ${stages.length} Tahap`}
              </span>
            </div>
          </div>

          {/* ── Kanan (8 Kolom): Daftar Penugasan PIC ── */}
          <div className="lg:col-span-8 bg-white rounded-2xl border border-slate-200 shadow-2xs">
            <div className="px-5 py-3.5 border-b border-slate-200/80 flex flex-wrap items-center justify-between gap-2">
              <div>
                <h2 className="text-sm font-semibold text-[#06283A]">
                  Daftar Penugasan PIC
                </h2>
                <p className="text-xs text-slate-500 mt-0.5">
                  Susun PIC seluruh tahap sekaligus lalu simpan satu kali agar
                  notifikasi tidak terkirim berulang.
                </p>
              </div>
              {editableStages.length > 0 && !isBatchEditing && (
                <button
                  type="button"
                  onClick={startBatchEdit}
                  className="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-[#06283A] hover:bg-[#093852] text-white transition-colors cursor-pointer shrink-0"
                >
                  Atur Semua PIC
                </button>
              )}
            </div>

            {isBatchEditing && (
              <div className="px-5 py-2.5 bg-sky-50/70 border-b border-sky-100 text-[11.5px] text-slate-700">
                Mode susun sekaligus aktif — atur PIC di setiap tahap, lalu
                klik <span className="font-semibold">Simpan Semua</span> di
                bawah agar setiap PIC hanya menerima satu notifikasi.
              </div>
            )}

            <div className="divide-y divide-slate-100">
              {stages.map((st, idx) => {
                const stageName =
                  st.stage_name ||
                  STAGE_LABELS[st.stage_type] ||
                  `Tahap ${st.stage_order}`;
                const isDone = st.status === "selesai";
                const isActive = st.status === "aktif";
                const stageWorkers = getStageWorkers(
                  st,
                  fieldWorkers,
                  picOverrides[st.id],
                );
                const hasWorkers = stageWorkers.length > 0;

                return (
                  <div
                    key={st.id}
                    className={`px-5 py-3.5 transition-colors ${
                      idx === stages.length - 1 ? "rounded-b-2xl" : ""
                    } bg-white hover:bg-slate-50/40`}
                  >
                    <div className="flex items-start gap-3">
                      {/* Step Number Circle */}
                      <div className="pt-0.5 shrink-0">
                        <div
                          className={`w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-semibold ${
                            isDone
                              ? "bg-emerald-600 text-white"
                              : isActive
                                ? "bg-[#06283A] text-white"
                                : "bg-slate-100 text-slate-500 border border-slate-200"
                          }`}
                        >
                          {isDone ? (
                            <Check size={11} strokeWidth={3} />
                          ) : (
                            st.stage_order
                          )}
                        </div>
                      </div>

                      {/* Stage Content */}
                      <div className="flex-1 min-w-0">
                        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                          <div className="flex items-center gap-2 flex-wrap">
                            <h3 className="text-[13px] font-semibold text-slate-900">
                              Tahap {st.stage_order} &mdash; {stageName}
                            </h3>
                            <span
                              className={`text-[11px] font-medium px-2 py-0.5 rounded-md border ${
                                isDone
                                  ? "bg-emerald-50 text-emerald-700 border-emerald-200/80"
                                  : isActive
                                    ? "bg-sky-50 text-sky-700 border-sky-200/80"
                                    : "bg-slate-100 text-slate-600 border-slate-200/70"
                              }`}
                            >
                              {isDone
                                ? "Selesai"
                                : isActive
                                  ? "Sedang Berlangsung"
                                  : "Belum Dimulai"}
                            </span>
                          </div>

                          {isDone ? (
                            <span className="text-[11px] text-slate-500">
                              Tidak dapat diubah
                            </span>
                          ) : isBatchEditing ? (
                            idx > 0 &&
                            (batchDrafts[stages[idx - 1]?.id]?.length || 0) >
                              0 &&
                            !(isActive && hasWorkers) ? (
                              <button
                                type="button"
                                onClick={() => {
                                  const prevIds =
                                    batchDrafts[stages[idx - 1].id] || [];
                                  setBatchDrafts((prev) => ({
                                    ...prev,
                                    [st.id]: [...prevIds],
                                  }));
                                }}
                                className="text-[11px] font-medium text-slate-500 hover:text-[#06283A] transition-colors cursor-pointer"
                              >
                                Salin dari Tahap {stages[idx - 1].stage_order}
                              </button>
                            ) : null
                          ) : null}
                        </div>

                        {/* View Mode: Compact 2-Column PIC Grid */}
                        {!isBatchEditing && (
                          <div className="mt-2.5">
                            {hasWorkers ? (
                              <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                {stageWorkers.map((w, wIdx) => (
                                  <div
                                    key={w.id}
                                    className="flex items-center gap-2.5 rounded-lg border border-slate-200/90 bg-slate-50/50 px-3 py-2"
                                  >
                                    <div className="w-7 h-7 rounded-full bg-slate-200/70 text-[#06283A] flex items-center justify-center text-[10px] font-bold shrink-0">
                                      {getInitials(w.name)}
                                    </div>
                                    <div className="min-w-0 flex-1">
                                      <div className="flex items-center justify-between gap-1.5">
                                        <p className="text-xs font-semibold text-slate-800 truncate">
                                          {w.name}
                                        </p>
                                        {stageWorkers.length > 1 && (
                                          <span
                                            className={`text-[10px] font-medium px-1.5 py-0.5 rounded border shrink-0 ${
                                              wIdx === 0
                                                ? "bg-sky-50 text-sky-700 border-sky-200/70"
                                                : "bg-white text-slate-600 border-slate-200"
                                            }`}
                                          >
                                            {wIdx === 0
                                              ? "Utama"
                                              : "Pendamping"}
                                          </span>
                                        )}
                                      </div>
                                      <p className="text-[11px] text-slate-500 truncate">
                                        {w.email ||
                                          w.phone ||
                                          "Petugas Lapangan"}
                                      </p>
                                    </div>
                                  </div>
                                ))}
                              </div>
                            ) : (
                              <div className="inline-flex items-center gap-2 rounded-lg border border-dashed border-slate-200 bg-slate-50/40 px-3 py-1.5">
                                <span className="text-[11px] font-medium text-slate-500">
                                  Belum ada PIC ditetapkan
                                </span>
                              </div>
                            )}
                          </div>
                        )}

                        {/* Batch Edit Mode: Multi-stage draft selector */}
                        {isBatchEditing && !isDone && (
                          <div className="mt-3 space-y-2">
                            {isActive && hasWorkers && (
                              <p className="text-[11px] text-slate-600 bg-slate-100/80 border border-slate-200/80 rounded-lg px-3 py-1.5">
                                Tahap sedang berlangsung. PIC Utama tetap
                                terkunci; Anda dapat menambah pendamping.
                              </p>
                            )}
                            <InlinePicSelect
                              workers={fieldWorkers}
                              value={batchDrafts[st.id] || []}
                              lockedPrimaryId={
                                isActive && hasWorkers
                                  ? stageWorkers[0]?.id
                                  : undefined
                              }
                              onChange={(ids) =>
                                setBatchDrafts((prev) => ({
                                  ...prev,
                                  [st.id]: ids,
                                }))
                              }
                            />
                          </div>
                        )}
                      </div>
                    </div>
                  </div>
                );
              })}
            </div>

            {isBatchEditing && (
              <div className="px-5 py-3.5 bg-slate-50/80 border-t border-slate-200/80 rounded-b-2xl flex flex-wrap items-center justify-between gap-3">
                <span className="text-[11.5px] text-slate-500">
                  {missingBatchStagesCount > 0
                    ? `Lengkapi PIC pada ${missingBatchStagesCount} tahap lagi untuk menyimpan.`
                    : !hasBatchChanges
                      ? "Belum ada perubahan penugasan PIC."
                      : "Semua tahap sudah terisi. Siap disimpan."}
                </span>
                <div className="flex items-center gap-2 ml-auto">
                  <button
                    type="button"
                    onClick={cancelBatchEdit}
                    disabled={isSaving}
                    className="h-9 px-4 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-xs font-medium text-slate-600 cursor-pointer transition-colors"
                  >
                    Batal
                  </button>
                  <button
                    type="button"
                    disabled={
                      isSaving || missingBatchStagesCount > 0 || !hasBatchChanges
                    }
                    onClick={handleSaveBatchAll}
                    className="h-9 px-4 rounded-lg text-xs font-semibold transition-all hover:brightness-105 disabled:opacity-45 disabled:hover:brightness-100 disabled:cursor-not-allowed cursor-pointer"
                    style={{
                      backgroundColor: "#F5B800",
                      color: "#06283A",
                    }}
                  >
                    {isSaving ? "Menyimpan Semua..." : "Simpan Semua"}
                  </button>
                </div>
              </div>
            )}
          </div>
        </div>
      </div>

      {showAllUnitsModal && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/45 p-4"
          onClick={() => setShowAllUnitsModal(false)}
        >
          <div
            className="w-full max-w-lg rounded-2xl bg-white border border-slate-200 shadow-xl overflow-hidden flex flex-col max-h-[80vh]"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between">
              <div>
                <h3 className="text-sm font-semibold text-[#06283A]">
                  Daftar Muatan ({allUnits.length} item)
                </h3>
                <p className="text-[11px] text-slate-500 mt-0.5">
                  Sesi {session.sessionId}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setShowAllUnitsModal(false)}
                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 cursor-pointer"
                aria-label="Tutup"
              >
                <X size={16} />
              </button>
            </div>

            <div className="px-5 py-3 border-b border-slate-100">
              <div className="relative">
                <Search
                  size={14}
                  className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400"
                />
                <input
                  type="text"
                  value={unitSearch}
                  onChange={(e) => {
                    setUnitSearch(e.target.value);
                    setUnitPage(1);
                  }}
                  placeholder="Cari nama barang..."
                  className="w-full h-9 pl-8 pr-8 text-xs rounded-lg border border-slate-200 bg-slate-50 focus:bg-white focus:border-[#06283A] focus:outline-none"
                />
                {unitSearch && (
                  <button
                    type="button"
                    onClick={() => {
                      setUnitSearch("");
                      setUnitPage(1);
                    }}
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600 cursor-pointer"
                  >
                    <X size={13} />
                  </button>
                )}
              </div>
            </div>

            <div className="flex-1 overflow-y-auto divide-y divide-slate-100 px-5">
              {paginatedUnits.length === 0 ? (
                <p className="py-8 text-center text-xs text-slate-400">
                  Tidak ada barang yang cocok dengan pencarian.
                </p>
              ) : (
                paginatedUnits.map((u, i) => (
                  <div
                    key={u.id || i}
                    className="py-2.5 flex items-start justify-between gap-3 text-xs"
                  >
                    <div className="min-w-0">
                      <p className="font-medium text-slate-800 break-words">
                        {(safeUnitPage - 1) * UNIT_PAGE_SIZE + i + 1}.{" "}
                        {u.unit_name}
                      </p>
                      {u.notes && (
                        <p className="text-[11px] text-slate-500 mt-0.5">
                          {u.notes}
                        </p>
                      )}
                    </div>
                    <span className="shrink-0 font-mono text-[11px] font-semibold px-2 py-0.5 rounded bg-slate-100 text-slate-700">
                      ×{u.quantity}
                    </span>
                  </div>
                ))
              )}
            </div>

            {totalUnitPages > 1 && (
              <div className="px-5 py-3 border-t border-slate-200 bg-slate-50/70 flex items-center justify-between text-[11px] text-slate-600">
                <span>
                  {(safeUnitPage - 1) * UNIT_PAGE_SIZE + 1}–
                  {Math.min(
                    safeUnitPage * UNIT_PAGE_SIZE,
                    filteredUnits.length,
                  )}{" "}
                  dari {filteredUnits.length} item
                </span>
                <div className="flex items-center gap-1.5">
                  <button
                    type="button"
                    disabled={safeUnitPage <= 1}
                    onClick={() => setUnitPage((p) => Math.max(1, p - 1))}
                    className="inline-flex items-center gap-1 px-2 py-1 rounded border border-slate-200 bg-white hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                  >
                    <ChevronLeft size={13} /> Prev
                  </button>
                  <span className="font-mono px-1">
                    {safeUnitPage} / {totalUnitPages}
                  </span>
                  <button
                    type="button"
                    disabled={safeUnitPage >= totalUnitPages}
                    onClick={() =>
                      setUnitPage((p) => Math.min(totalUnitPages, p + 1))
                    }
                    className="inline-flex items-center gap-1 px-2 py-1 rounded border border-slate-200 bg-white hover:bg-slate-50 disabled:opacity-40 cursor-pointer"
                  >
                    Next <ChevronRight size={13} />
                  </button>
                </div>
              </div>
            )}
          </div>
        </div>
      )}
    </DashboardLayout>
  );
}
