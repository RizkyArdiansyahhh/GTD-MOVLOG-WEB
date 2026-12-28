import { CheckCircle, XCircle, Info, ShieldCheck } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import type { VerificationDocument } from '../types';

interface DocumentActionsProps {
    document: VerificationDocument | null;
    onApprove: (document: VerificationDocument) => void;
    onReject: (document: VerificationDocument) => void;
    isSubmitting?: boolean;
}

export default function DocumentActions({
    document,
    onApprove,
    onReject,
    isSubmitting = false,
}: DocumentActionsProps) {
    if (!document) return null;

    const isApproved = document.status === 'Approved' || document.status === 'Verified';
    const isRejected = document.status === 'Rejected';
    const isFinalStatus = isApproved || isRejected;

    // Hide action buttons if status is already Verified or Rejected
    if (isFinalStatus) {
        return (
            <div className="pt-3 border-t border-gray-100 shrink-0">
                {isApproved && (
                    <div className="flex items-center gap-2.5 p-3 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-medium">
                        <ShieldCheck size={18} className="text-emerald-600 shrink-0" />
                        <div>
                            <span className="font-semibold block text-emerald-900">Final Status: Verified</span>
                            <span>This document has been verified and marked as final.</span>
                        </div>
                    </div>
                )}

                {isRejected && (
                    <div className="flex items-start gap-2.5 p-3.5 rounded-lg bg-amber-50/90 border border-amber-200 text-amber-900 text-xs leading-relaxed">
                        <Info size={18} className="text-amber-600 shrink-0 mt-0.5" />
                        <div>
                            <span className="font-semibold block text-amber-900 mb-0.5">Final Status: Rejected (Pending Revision)</span>
                            <span>
                                This document was rejected. Re-upload will be handled through the document submission workflow.
                            </span>
                        </div>
                    </div>
                )}
            </div>
        );
    }

    return (
        <div className="flex flex-col-reverse sm:flex-row items-center justify-end gap-3 pt-3 border-t border-gray-100 shrink-0">
            {/* Secondary Action: Reject */}
            <Button
                variant="outline"
                size="lg"
                onClick={() => onReject(document)}
                disabled={isSubmitting}
                className="w-full sm:w-auto border-red-300 text-red-600 hover:bg-red-50 hover:border-red-400 focus-visible:ring-red-400/40"
            >
                <XCircle size={16} />
                <span>Reject</span>
            </Button>

            {/* Primary Action: Verify Document */}
            <Button
                variant="primary"
                size="lg"
                autoFocus
                onClick={() => onApprove(document)}
                loading={isSubmitting}
                className="w-full sm:w-auto bg-[#F6C343] text-[#06283A] hover:bg-[#E5B232] active:bg-[#D4A226] focus-visible:ring-[#F6C343]/50"
            >
                {!isSubmitting && <CheckCircle size={16} />}
                <span>Verify Document</span>
            </Button>
        </div>
    );
}
