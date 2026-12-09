import React, { useState } from "react";
import { ChevronDown, Camera, Clock, AlertCircle, RotateCcw } from "lucide-react";
import type {
  DischargeSessionData,
  DischargeSessionItem,
  DischargeSessionPhoto,
} from "../types/MonitoringCheckpoint";

interface DischargeSessionListProps {
  data?: DischargeSessionData | null;
  onOpenLightbox: (url: string, caption?: string) => void;
}

function formatIsoTime(iso?: string | null): string {
  if (!iso) return "—";
  try {
    return new Date(iso).toLocaleString("id-ID", {
      day: "2-digit",
      month: "short",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  } catch {
    return iso;
  }
}

function BongkarStatusBadge({ status }: { status: string }) {
  const normalized = (status || "NOT_STARTED").toUpperCase();
  const styles: Record<string, string> = {
    NOT_STARTED: "bg-zinc-100 text-zinc-600 border-zinc-200",
    IN_PROGRESS: "bg-amber-50 text-amber-700 border-amber-200",
    FINISHED: "bg-emerald-50 text-emerald-700 border-emerald-200",
  };
  const labels: Record<string, string> = {
    NOT_STARTED: "Belum Mulai",
    IN_PROGRESS: "Dalam Proses",
    FINISHED: "Selesai Bongkar",
  };

  return (
    <span
      className={`inline-flex items-center rounded-full border px-2 py-0.5 text-[10px] font-medium ${
        styles[normalized] ?? styles.NOT_STARTED
      }`}
    >
      {labels[normalized] ?? normalized}
    </span>
  );
}

function SessionStatusBadge({ session }: { session: DischargeSessionItem }) {
  if (session.is_voided) {
    return (
      <span className="inline-flex items-center rounded-full border border-red-200 bg-red-50 px-2 py-0.5 text-[10px] font-medium text-red-700">
        Dibatalkan
      </span>
    );
  }
  if (session.status === "OPEN") {
    return (
      <span className="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-medium text-amber-700">
        OPEN
      </span>
    );
  }
  return (
    <span className="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-700">
      CLOSED
    </span>
  );
}

function PhotoThumbnails({
  photos,
  onOpenLightbox,
}: {
  photos: DischargeSessionPhoto[];
  onOpenLightbox: (url: string, caption?: string) => void;
}) {
  if (!photos || photos.length === 0) return null;
  return (
    <div className="mt-2.5">
      <p className="mb-1.5 flex items-center gap-1 text-[10px] font-medium text-zinc-500">
        <Camera className="h-3 w-3" />
        Dokumentasi ({photos.length})
      </p>
      <div className="grid grid-cols-3 gap-2 sm:grid-cols-5">
        {photos.map((photo) => (
          <button
            key={photo.id}
            type="button"
            onClick={() =>
              onOpenLightbox(
                photo.photo_url,
                photo.caption ?? (photo.late_upload ? "Foto Susulan" : "Foto Sesi Bongkar"),
              )
            }
            className="group relative aspect-square overflow-hidden rounded-lg border border-zinc-200 bg-zinc-100 cursor-pointer"
          >
            <img
              src={photo.photo_url}
              alt={photo.caption ?? "Foto Sesi"}
              className="h-full w-full object-cover transition group-hover:scale-105"
            />
            {photo.late_upload && (
              <span className="absolute bottom-1 left-1 rounded bg-amber-600/90 px-1 py-0.5 text-[8.5px] font-semibold text-white">
                Susulan
              </span>
            )}
          </button>
        ))}
      </div>
    </div>
  );
}

export default function DischargeSessionList({
  data,
  onOpenLightbox,
}: DischargeSessionListProps) {
  const sessions = data?.sessions ?? [];
  const legacy = data?.legacy_notes ?? null;

  const [openIds, setOpenIds] = useState<Record<string, boolean>>(() => {
    const initial: Record<string, boolean> = {};
    if (sessions.length > 0) {
      const latestActive = [...sessions].reverse().find((s) => !s.is_voided) ?? sessions[0];
      if (latestActive) {
        initial[latestActive.id] = true;
      }
    }
    return initial;
  });
  const [legacyOpen, setLegacyOpen] = useState<boolean>(sessions.length === 0 && Boolean(legacy));

  if (!data) return null;

  const toggle = (id: string) => {
    setOpenIds((prev) => ({ ...prev, [id]: !prev[id] }));
  };

  return (
    <div className="border-t border-zinc-100 bg-zinc-50/40 px-4 py-3 space-y-2.5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          <span className="text-[10.5px] font-semibold uppercase tracking-wider text-zinc-500">
            Sesi Bongkar ({sessions.filter((s) => !s.is_voided).length} Sesi)
          </span>
          <BongkarStatusBadge status={data.bongkar_status} />
        </div>
        <span className="text-[11px] font-semibold text-zinc-800">
          Total: {data.total_quantity}
        </span>
      </div>

      {sessions.length === 0 && !legacy && (
        <p className="text-[11px] text-zinc-400 italic">
          Belum ada sesi bongkar yang dicatat untuk armada ini.
        </p>
      )}

      <div className="space-y-2">
        {sessions.map((session) => {
          const isOpen = Boolean(openIds[session.id]);
          return (
            <div
              key={session.id}
              className={`rounded-lg border bg-white overflow-hidden transition ${
                session.is_voided ? "border-red-200/80 opacity-80" : "border-zinc-200/80"
              }`}
            >
              <button
                type="button"
                onClick={() => toggle(session.id)}
                className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left hover:bg-zinc-50/70 transition cursor-pointer"
              >
                <div className="flex flex-wrap items-center gap-2">
                  <span
                    className={`text-xs font-semibold ${
                      session.is_voided ? "line-through text-zinc-400" : "text-zinc-900"
                    }`}
                  >
                    Sesi #{session.session_number}
                  </span>
                  <SessionStatusBadge session={session} />
                  {session.source === "legacy_api" && (
                    <span className="rounded bg-zinc-100 px-1.5 py-0.5 text-[9.5px] font-medium text-zinc-500">
                      Legacy API
                    </span>
                  )}
                  <span className="text-[10.5px] text-zinc-500">
                    {session.summary.length > 0
                      ? session.summary
                          .map((s) => `${s.item_name}: ${s.total_quantity} ${s.unit}`)
                          .join(" · ")
                      : `${session.total_quantity}`}
                  </span>
                </div>
                <ChevronDown
                  className={`h-3.5 w-3.5 shrink-0 text-zinc-400 transition-transform ${
                    isOpen ? "rotate-180" : ""
                  }`}
                />
              </button>

              {isOpen && (
                <div className="border-t border-zinc-100 px-3 py-2.5 space-y-2 text-[11px]">
                  <div className="flex flex-wrap gap-x-4 gap-y-1 text-[10.5px] text-zinc-500">
                    <span className="inline-flex items-center gap-1">
                      <Clock className="h-3 w-3" />
                      Mulai: {formatIsoTime(session.started_at)}
                    </span>
                    {session.ended_at && (
                      <span>Selesai: {formatIsoTime(session.ended_at)}</span>
                    )}
                    {session.opened_by && <span>Dibuka: {session.opened_by.name}</span>}
                    {session.closed_by && <span>Ditutup: {session.closed_by.name}</span>}
                  </div>

                  {session.notes && (
                    <p className="rounded bg-zinc-50 px-2.5 py-1.5 text-[11px] text-zinc-700">
                      {session.notes}
                    </p>
                  )}

                  {session.is_voided && (
                    <div className="flex items-start gap-1.5 rounded-md border border-red-200 bg-red-50/70 px-2.5 py-1.5 text-[10.5px] text-red-700">
                      <AlertCircle className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                      <div>
                        <span className="font-semibold">Dibatalkan</span>
                        {session.voided_by ? ` oleh ${session.voided_by.name}` : ""}
                        {session.void_reason ? `: "${session.void_reason}"` : ""}
                      </div>
                    </div>
                  )}

                  {session.reopen_reason && (
                    <div className="flex items-start gap-1.5 rounded-md border border-amber-200 bg-amber-50/70 px-2.5 py-1.5 text-[10.5px] text-amber-800">
                      <RotateCcw className="h-3.5 w-3.5 shrink-0 mt-0.5" />
                      <div>
                        <span className="font-semibold">Dibuka kembali</span>
                        {session.reopened_by ? ` oleh ${session.reopened_by.name}` : ""}
                        : "{session.reopen_reason}"
                      </div>
                    </div>
                  )}

                  {session.items.length > 0 && (
                    <div className="divide-y divide-zinc-100 rounded-md border border-zinc-100">
                      {session.items.map((item) => {
                        const isVoidedItem = Boolean(item.voided_at);
                        return (
                          <div
                            key={item.id}
                            className={`flex items-center justify-between gap-2 px-2.5 py-1.5 ${
                              isVoidedItem ? "bg-zinc-50/80 text-zinc-400" : "text-zinc-800"
                            }`}
                          >
                            <div className="min-w-0">
                              <p className={`font-medium truncate ${isVoidedItem ? "line-through" : ""}`}>
                                {item.item_name}
                              </p>
                              {item.notes && (
                                <p className="text-[10px] text-zinc-400 truncate">{item.notes}</p>
                              )}
                            </div>
                            <div className="flex items-center gap-1.5 shrink-0">
                              {item.is_modified && (
                                <span className="rounded bg-amber-100 px-1.5 py-0.5 text-[9.5px] font-medium text-amber-800">
                                  diubah
                                </span>
                              )}
                              {isVoidedItem && !item.is_modified && (
                                <span className="rounded bg-red-100 px-1.5 py-0.5 text-[9.5px] font-medium text-red-700">
                                  void
                                </span>
                              )}
                              <span className={`font-semibold ${isVoidedItem ? "line-through" : ""}`}>
                                {item.quantity} {item.unit}
                              </span>
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  )}

                  <PhotoThumbnails photos={session.photos} onOpenLightbox={onOpenLightbox} />
                </div>
              )}
            </div>
          );
        })}

        {legacy && (
          <div className="rounded-lg border border-zinc-200/80 bg-white overflow-hidden">
            <button
              type="button"
              onClick={() => setLegacyOpen((v) => !v)}
              className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left hover:bg-zinc-50/70 transition cursor-pointer"
            >
              <div className="flex items-center gap-2">
                <span className="text-xs font-semibold text-zinc-700">{legacy.label}</span>
                <span className="rounded bg-zinc-100 px-1.5 py-0.5 text-[9.5px] font-medium text-zinc-500">
                  {legacy.items.length} catatan · {legacy.total_quantity}
                </span>
              </div>
              <ChevronDown
                className={`h-3.5 w-3.5 shrink-0 text-zinc-400 transition-transform ${
                  legacyOpen ? "rotate-180" : ""
                }`}
              />
            </button>
            {legacyOpen && (
              <div className="border-t border-zinc-100 px-3 py-2.5 space-y-2 text-[11px]">
                {legacy.items.length > 0 && (
                  <div className="divide-y divide-zinc-100 rounded-md border border-zinc-100">
                    {legacy.items.map((item) => (
                      <div key={item.id} className="flex items-center justify-between gap-2 px-2.5 py-1.5">
                        <span className={item.voided_at ? "line-through text-zinc-400" : "text-zinc-800"}>
                          {item.item_name}
                        </span>
                        <span className={`font-semibold ${item.voided_at ? "line-through text-zinc-400" : "text-zinc-800"}`}>
                          {item.quantity} {item.unit}
                        </span>
                      </div>
                    ))}
                  </div>
                )}
                <PhotoThumbnails photos={legacy.photos} onOpenLightbox={onOpenLightbox} />
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
