import { useState, useMemo, useRef } from 'react';
import { Head, usePage, router } from '@inertiajs/react';
import {
    ArrowLeft,
    Ship,
    CheckCircle2,
    Clock,
    XCircle,
    FileCheck2,
    AlertCircle,
    FileText,
    ClipboardList,
} from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import {
    PageScrollJumpWrapper,
    ScrollablePanelJumpControls,
} from '@/Components/ScrollJumpControls';
import { Button } from '@/Components/ui/button';
import type { PageProps } from '@/types';
import type { VerificationDocument, VerificationStatus } from './types';
import { groupDocumentsByShipment, detectFieldMismatches } from './utils/shipmentUtils';
import DocumentListItem from './components/DocumentListItem';
import DocumentPagination from './components/DocumentPagination';
import DocumentPreview from './components/DocumentPreview';
import StructuredDocumentPreview from './components/StructuredDocumentPreview';
import DocumentMetadata from './components/DocumentMetadata';
import DocumentActions from './components/DocumentActions';
import DocumentStatusModal from './components/DocumentStatusModal';
import MismatchWarnings from './components/MismatchWarnings';

const ITEMS_PER_PAGE = 5;

type MobilePreviewTab = 'pdf' | 'data';

interface ShowProps extends PageProps {
    contractNumber: string;
    documents?: VerificationDocument[];
}

export default function VerifikasiBerkasShow({ contractNumber, documents = [] }: ShowProps) {
    const { auth } = usePage<ShowProps>().props;

    // ── Supervisor Role Check ──
    const isSupervisor = useMemo(() => {
        if (!auth?.user) return true;
        const userRoles = (auth.user.roles || []).map((r) => r.toLowerCase());
        return userRoles.includes('supervisor') || userRoles.includes('super-admin');
    }, [auth]);

    // ── Shipment Group ──
    const shipmentGroup = useMemo(() => {
        const groups = groupDocumentsByShipment(documents);
        return groups.find((g) => g.contractNumber === contractNumber) || groups[0] || null;
    }, [documents, contractNumber]);

    const shipmentDocuments = shipmentGroup?.documents || documents;

    // ── Selected document ──
    const [selectedDocId, setSelectedDocId] = useState<string | null>(() => {
        const pendingDoc = shipmentDocuments.find((d) => d.status === 'Pending');
        return pendingDoc?.id || shipmentDocuments[0]?.id || null;
    });
    const dataPanelRef = useRef<HTMLDivElement | null>(null);
    const dataPanelTopRef = useRef<HTMLSpanElement | null>(null);
    const dataPanelBottomRef = useRef<HTMLSpanElement | null>(null);

    // ── Responsive Tab State (below lg) ──
    const [mobileTab, setMobileTab] = useState<MobilePreviewTab>('pdf');

    // ── Pagination ──
    const [currentPage, setCurrentPage] = useState(1);
    const totalPages = Math.max(1, Math.ceil(shipmentDocuments.length / ITEMS_PER_PAGE));
    const paginatedDocuments = useMemo(() => {
        const start = (currentPage - 1) * ITEMS_PER_PAGE;
        return shipmentDocuments.slice(start, start + ITEMS_PER_PAGE);
    }, [shipmentDocuments, currentPage]);

    const selectedDocument = useMemo(() => {
        return shipmentDocuments.find((d) => d.id === selectedDocId) || paginatedDocuments[0] || null;
    }, [shipmentDocuments, selectedDocId, paginatedDocuments]);

    // ── Modal ──
    const [modalDoc, setModalDoc] = useState<VerificationDocument | null>(null);
    const [targetStatus, setTargetStatus] = useState<VerificationStatus | null>(null);
    const [isSubmitting, setIsSubmitting] = useState(false);

    // ── Mismatch warnings for selected document ──
    const mismatchWarnings = useMemo(() => {
        if (!selectedDocument) return [];
        const approvedDocs = shipmentDocuments.filter(
            (d) => (d.status === 'Approved' || d.status === 'Verified') && d.id !== selectedDocument.id
        );
        if (approvedDocs.length === 0) return [];
        return detectFieldMismatches(selectedDocument, approvedDocs);
    }, [selectedDocument, shipmentDocuments]);

    // ── Progress stats ──
    const approvedCount = shipmentGroup?.approvedCount ?? 0;
    const pendingCount = shipmentGroup?.pendingCount ?? 0;
    const rejectedCount = shipmentGroup?.rejectedCount ?? 0;
    const totalCount = shipmentGroup?.totalDocuments ?? shipmentDocuments.length;

    let progressTextColor = 'text-slate-500';
    if (approvedCount === totalCount && totalCount > 0) {
        progressTextColor = 'text-emerald-600';
    } else if (rejectedCount > 0) {
        progressTextColor = 'text-rose-600';
    } else if (pendingCount > 0) {
        progressTextColor = 'text-amber-600';
    }

    // ── Handlers ──
    const handleSelectDocument = (doc: VerificationDocument) => {
        setSelectedDocId(doc.id);
    };

    const handleOpenApproveModal = (doc: VerificationDocument) => {
        setModalDoc(doc);
        setTargetStatus('Approved');
    };

    const handleOpenRejectModal = (doc: VerificationDocument) => {
        setModalDoc(doc);
        setTargetStatus('Rejected');
    };

    const handleConfirmStatusChange = (
        doc: VerificationDocument,
        status: VerificationStatus,
        notes: string
    ) => {
        setIsSubmitting(true);
        const isApproval = status === 'Approved' || status === 'Verified';
        const endpoint = isApproval
            ? `/verifikasi-berkas/${doc.id}/verify`
            : `/verifikasi-berkas/${doc.id}/reject`;

        router.post(
            endpoint,
            { notes },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setIsSubmitting(false);
                    setModalDoc(null);
                    setTargetStatus(null);
                },
                onError: () => {
                    setIsSubmitting(false);
                },
            }
        );
    };

    // ── Back navigation ──
    const handleBack = () => {
        router.visit('/verifikasi-berkas');
    };

    if (!isSupervisor) {
        return (
            <DashboardLayout>
                <Head title="Document Verification — Global Trans Djaya" />
                <div className="bg-white rounded-2xl border border-red-100 shadow-sm p-8 text-center my-8">
                    <div
                        className="flex items-center justify-center rounded-full mx-auto mb-4"
                        style={{ width: 56, height: 56, backgroundColor: '#fef2f2' }}
                    >
                        <AlertCircle size={28} className="text-red-500" strokeWidth={1.8} />
                    </div>
                    <h2 className="text-lg font-bold text-gray-900 mb-1">Access Denied</h2>
                    <p className="text-sm text-gray-500 max-w-md mx-auto">
                        The <strong>Document Verification</strong> page is restricted to users with the <strong>Supervisor</strong> role.
                    </p>
                </div>
            </DashboardLayout>
        );
    }

    if (!shipmentGroup || shipmentDocuments.length === 0) {
        return (
            <DashboardLayout>
                <Head title="Shipment Not Found — Global Trans Djaya" />
                <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-8 text-center my-8">
                    <div
                        className="flex items-center justify-center rounded-full mx-auto mb-4 bg-gray-100 text-gray-400"
                        style={{ width: 56, height: 56 }}
                    >
                        <Ship size={28} strokeWidth={1.8} />
                    </div>
                    <h2 className="text-lg font-bold text-gray-900 mb-1">Shipment Not Found</h2>
                    <p className="text-sm text-gray-500 max-w-md mx-auto mb-4">
                        Contract / Assignment <strong>{contractNumber}</strong> could not be found in the system.
                    </p>
                    <Button variant="primary" onClick={handleBack}>
                        <ArrowLeft />
                        Back to Queue
                    </Button>
                </div>
            </DashboardLayout>
        );
    }

    const polShort = shipmentGroup.portOfLoading.split(',')[0];
    const podShort = shipmentGroup.portOfDischarge.split(',')[0];

    return (
        <DashboardLayout>
            <Head title={`${contractNumber} — Document Verification`} />

            {/* Verification Status Confirmation Modal */}
            <DocumentStatusModal
                isOpen={modalDoc !== null}
                document={modalDoc}
                targetStatus={targetStatus}
                onClose={() => {
                    setModalDoc(null);
                    setTargetStatus(null);
                }}
                onConfirm={handleConfirmStatusChange}
                isSubmitting={isSubmitting}
            />

            <PageScrollJumpWrapper className="space-y-5">
                {/* ──────── HEADER ──────── */}
                <PageHeader
                    title={contractNumber}
                    subtitle={`${polShort} → ${podShort} • ${shipmentGroup.customerName}`}
                    breadcrumbs={[
                        { label: 'Document Verification', href: '/verifikasi-berkas' },
                        { label: contractNumber },
                    ]}
                    badge={
                        <span
                            className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold ${progressTextColor} bg-slate-100 border border-slate-200`}
                        >
                            {approvedCount}/{totalCount} verified
                        </span>
                    }
                />

                {/* ──────── SHIPMENT DOCUMENTS SELECTOR ──────── */}
                <section className="bg-white rounded-[12px] border border-[#E2E8F0] shadow-sm p-4">
                    <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                        <div className="flex items-center gap-2">
                            <FileCheck2 size={16} className="text-slate-600" strokeWidth={2} />
                            <h2 className="text-sm font-semibold text-[#06283A]">
                                Shipment Documents
                            </h2>
                        </div>

                        <div className="flex items-center gap-3.5 text-xs">
                            {pendingCount > 0 && (
                                <span className="inline-flex items-center gap-1 text-slate-500">
                                    <Clock size={12} className="text-amber-500" />
                                    <span>{pendingCount} pending</span>
                                </span>
                            )}
                            {approvedCount > 0 && (
                                <span className="inline-flex items-center gap-1 text-emerald-600 font-medium">
                                    <CheckCircle2 size={12} className="text-emerald-500" />
                                    <span>{approvedCount} verified</span>
                                </span>
                            )}
                            {rejectedCount > 0 && (
                                <span className="inline-flex items-center gap-1 text-rose-600 font-medium">
                                    <XCircle size={12} className="text-rose-500" />
                                    <span>{rejectedCount} rejected</span>
                                </span>
                            )}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-2.5">
                        {paginatedDocuments.map((doc) => (
                            <DocumentListItem
                                key={doc.id}
                                document={doc}
                                isSelected={selectedDocument?.id === doc.id}
                                onSelect={handleSelectDocument}
                            />
                        ))}
                    </div>

                    {totalPages > 1 && (
                        <div className="mt-3">
                            <DocumentPagination
                                currentPage={currentPage}
                                totalPages={totalPages}
                                totalItems={shipmentDocuments.length}
                                onPageChange={(p) => setCurrentPage(p)}
                            />
                        </div>
                    )}
                </section>

                {/* ──────── SELECTED DOCUMENT DUAL PREVIEW WORKSPACE ──────── */}
                <section className="bg-white rounded-[12px] border border-[#E2E8F0] shadow-sm p-4 sm:p-5 space-y-4">
                    {/* Selected Document Header */}
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 pb-3 border-b border-slate-100">
                        <div className="min-w-0">
                            <div className="flex items-center gap-2 flex-wrap">
                                <span className="text-xs font-mono font-medium px-2 py-0.5 rounded bg-slate-100 text-slate-700 border border-slate-200">
                                    {selectedDocument?.documentNumber || 'No Document Selected'}
                                </span>
                                {selectedDocument && (
                                    <span className="text-xs text-slate-500 font-medium">
                                        {selectedDocument.documentType}
                                    </span>
                                )}
                            </div>
                            <h3 className="text-base font-semibold text-[#06283A] mt-1.5 truncate">
                                {selectedDocument ? selectedDocument.title : 'Document Preview'}
                            </h3>
                        </div>

                        {/* Mobile / Tablet Switcher Tabs (visible below lg) */}
                        <div
                            className="inline-flex lg:hidden rounded-lg border border-slate-200 bg-slate-50 p-1 self-start sm:self-auto"
                            role="tablist"
                            aria-label="Document preview view"
                        >
                            <button
                                type="button"
                                role="tab"
                                aria-selected={mobileTab === 'pdf'}
                                onClick={() => setMobileTab('pdf')}
                                className={[
                                    'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-semibold transition-colors cursor-pointer',
                                    mobileTab === 'pdf'
                                        ? 'bg-white text-[#06283A] shadow-sm border border-slate-200'
                                        : 'text-slate-500 hover:text-slate-800 border border-transparent',
                                ].join(' ')}
                            >
                                <FileText size={13} />
                                <span>Original PDF</span>
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={mobileTab === 'data'}
                                onClick={() => setMobileTab('data')}
                                className={[
                                    'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-semibold transition-colors cursor-pointer',
                                    mobileTab === 'data'
                                        ? 'bg-white text-[#06283A] shadow-sm border border-slate-200'
                                        : 'text-slate-500 hover:text-slate-800 border border-transparent',
                                ].join(' ')}
                            >
                                <ClipboardList size={13} />
                                <span>Submitted Data</span>
                            </button>
                        </div>
                    </div>

                    {/* Side-by-Side Comparison Panels (stacked/tabbed below lg) */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 items-stretch">
                        {/* Left Panel: Original PDF */}
                        <div
                            className={[
                                'min-w-0 flex flex-col rounded-xl border border-slate-200 bg-white overflow-hidden lg:h-[740px]',
                                mobileTab === 'pdf' ? 'flex' : 'hidden lg:flex',
                            ].join(' ')}
                        >
                            <div className="flex items-center justify-between gap-2 px-4 py-2.5 bg-slate-50 border-b border-slate-200 shrink-0">
                                <div className="flex items-center gap-2 min-w-0">
                                    <FileText size={15} className="text-[#06283A] shrink-0" />
                                    <h4 className="text-xs font-semibold uppercase tracking-wider text-[#06283A] truncate">
                                        Original PDF
                                    </h4>
                                </div>
                                <span className="text-[11px] text-slate-500 shrink-0">
                                    Uploaded file
                                </span>
                            </div>

                            <div className="flex-1 min-h-0 p-3 flex flex-col overflow-y-auto">
                                <DocumentPreview document={selectedDocument} fillHeight />
                            </div>
                        </div>

                        {/* Right Panel: Submitted Data (Read-Only) */}
                        <div
                            className={[
                                'min-w-0 flex flex-col rounded-xl border border-slate-200 bg-white overflow-hidden lg:h-[740px]',
                                mobileTab === 'data' ? 'flex' : 'hidden lg:flex',
                            ].join(' ')}
                        >
                            <div className="flex items-center justify-between gap-2 px-4 py-2.5 bg-slate-50 border-b border-slate-200 shrink-0">
                                <div className="flex items-center gap-2 min-w-0">
                                    <ClipboardList size={15} className="text-[#06283A] shrink-0" />
                                    <h4 className="text-xs font-semibold uppercase tracking-wider text-[#06283A] truncate">
                                        Submitted Data
                                    </h4>
                                </div>
                                <span className="text-[11px] text-slate-500 shrink-0">
                                    Read-only
                                </span>
                            </div>

                            <div
                                ref={dataPanelRef}
                                tabIndex={-1}
                                className="scroll-jump-container flex-1 min-h-0 p-4 pb-12 bg-slate-50/40 outline-none"
                            >
                                <span
                                    ref={dataPanelTopRef}
                                    aria-hidden="true"
                                    className="scroll-jump-sentinel"
                                />
                                <StructuredDocumentPreview document={selectedDocument} />
                                <span
                                    ref={dataPanelBottomRef}
                                    aria-hidden="true"
                                    className="scroll-jump-sentinel"
                                />
                                <ScrollablePanelJumpControls
                                    containerRef={dataPanelRef}
                                    topSentinelRef={dataPanelTopRef}
                                    bottomSentinelRef={dataPanelBottomRef}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Mismatch Warnings */}
                    <MismatchWarnings warnings={mismatchWarnings} />

                    {/* Metadata Section */}
                    <DocumentMetadata document={selectedDocument} />

                    {/* Action Buttons */}
                    <DocumentActions
                        document={selectedDocument}
                        onApprove={handleOpenApproveModal}
                        onReject={handleOpenRejectModal}
                        isSubmitting={isSubmitting}
                    />
                </section>
            </PageScrollJumpWrapper>
        </DashboardLayout>
    );
}
