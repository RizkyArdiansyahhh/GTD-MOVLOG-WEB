import { FileText } from 'lucide-react';
import type { VerificationDocument } from '../types';
import BillOfLadingPreview from '../documents/BillOfLadingPreview';
import CommercialInvoicePreview from '../documents/CommercialInvoicePreview';
import PackingListPreview from '../documents/PackingListPreview';
import CertificateOfOriginPreview from '../documents/CertificateOfOriginPreview';
import InsurancePreview from '../documents/InsurancePreview';
import {
    PreviewHeader,
    LegacyFieldsSection,
    getDocumentData,
    collectExtraEntries,
} from '../documents/shared';

interface StructuredDocumentPreviewProps {
    document: VerificationDocument | null;
}

export default function StructuredDocumentPreview({ document }: StructuredDocumentPreviewProps) {
    if (!document) {
        return (
            <div className="w-full h-full flex flex-col items-center justify-center p-8 bg-slate-50/50 rounded-xl border border-dashed border-slate-200 text-center min-h-[360px]">
                <div className="flex items-center justify-center rounded-full mb-3 bg-slate-100 text-slate-400 w-14 h-14">
                    <FileText size={26} strokeWidth={1.5} />
                </div>
                <h3 className="text-sm font-semibold text-slate-700">No document selected</h3>
                <p className="text-xs text-slate-400 mt-1 max-w-xs">
                    Select a document to inspect its submitted form data.
                </p>
            </div>
        );
    }

    const docType = (document.documentType || '').toLowerCase();

    if (docType.includes('bill of lading')) {
        return <BillOfLadingPreview document={document} />;
    }

    if (docType.includes('commercial invoice')) {
        return <CommercialInvoicePreview document={document} />;
    }

    if (docType.includes('packing list')) {
        return <PackingListPreview document={document} />;
    }

    if (docType.includes('certificate of origin') || docType.includes('coo')) {
        return <CertificateOfOriginPreview document={document} />;
    }

    if (docType.includes('insurance')) {
        return <InsurancePreview document={document} />;
    }

    const rawData = getDocumentData(document);
    const entries = collectExtraEntries(rawData, new Set());

    return (
        <div className="space-y-4 text-slate-800 font-sans">
            <PreviewHeader
                icon={<FileText size={16} />}
                title={document.documentType || 'Document'}
                documentNumber={document.documentNumber}
                date={document.uploadDate}
            />
            {entries.length > 0 ? (
                <LegacyFieldsSection
                    note="Showing all recorded fields from submitted data."
                    entries={entries}
                />
            ) : (
                <div className="rounded-lg border border-dashed border-slate-200 p-6 text-center text-xs text-slate-400">
                    No structured data available for this document.
                </div>
            )}
        </div>
    );
}
