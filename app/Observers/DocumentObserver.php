<?php

declare(strict_types=1);

namespace App\Observers;

use App\Enums\DocumentStatus;
use App\Events\DocumentVerified;
use App\Models\Document;
use App\Notifications\DocumentVerifiedNotification;
use App\Services\InternalNotificationService;
use Illuminate\Support\Facades\Notification;

class DocumentObserver
{
    public function updated(Document $document): void
    {
        if ($document->wasChanged('status')) {
            $statusVal = is_object($document->status) ? ($document->status->value ?? (string) $document->status) : (string) $document->status;
            $statusUpper = strtoupper((string) $statusVal);

            if (in_array($statusUpper, ['VERIFIED', 'APPROVED'], true)) {
                $document->loadMissing(['documentType', 'shippingSession.customer.users', 'customer.users']);

                $session = $document->shippingSession;
                $customerId = (string) ($document->customer_id ?? $session?->customer_id ?? '');
                $assignmentNo = (string) ($document->assignment_no_ref ?? $session?->assignment_no ?? '');

                if (! empty($customerId)) {
                    broadcast(new DocumentVerified($document, $customerId, $assignmentNo));
                }

                // Send notification to all customer company users
                $users = $session?->customer?->users ?? $document->customer?->users;
                if ($session && $users && $users->isNotEmpty()) {
                    Notification::send($users, new DocumentVerifiedNotification($document, $session));
                }
            }

            if ($statusUpper === DocumentStatus::REJECTED->value) {
                // Internal only: tell the submitter + verifier peers that
                // rework is needed. Customers are never notified of rejections.
                app(InternalNotificationService::class)->notifyDocumentRejected($document);
            }

            if ($statusUpper === DocumentStatus::PENDING->value
                && in_array($this->originalStatusUpper($document), [DocumentStatus::DRAFT->value, DocumentStatus::REJECTED->value], true)) {
                // Internal only: single-model transition into the verification
                // queue. (Bulk submit via submitFinal() uses a mass update that
                // bypasses observers — that path notifies explicitly from
                // SubmitBerkasController::finalize.)
                $assignmentNoRef = (string) ($document->assignment_no_ref ?? '');
                $pendingCount = Document::query()
                    ->where('assignment_no_ref', $assignmentNoRef)
                    ->where('status', DocumentStatus::PENDING->value)
                    ->count();

                app(InternalNotificationService::class)->notifyDocumentSubmitted($assignmentNoRef, $pendingCount);
            }
        }
    }

    private function originalStatusUpper(Document $document): string
    {
        $original = $document->getOriginal('status');
        $statusVal = is_object($original) ? ($original->value ?? (string) $original) : (string) $original;

        return strtoupper($statusVal);
    }
}
