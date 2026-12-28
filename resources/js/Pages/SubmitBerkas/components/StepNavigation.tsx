import React from 'react';
import { ArrowLeft, ArrowRight } from 'lucide-react';
import { Button } from '@/Components/ui/button';

interface StepNavigationProps {
  onBack: () => void;
  onSaveContinue: () => void;
  isSaving?: boolean;
  saveLabel?: string;
  showBack?: boolean;
  readOnly?: boolean;
}

export function StepNavigation({
  onBack,
  onSaveContinue,
  isSaving = false,
  saveLabel,
  showBack = true,
  readOnly = false,
}: StepNavigationProps) {
  const displayLabel = saveLabel ?? (readOnly ? 'Next' : 'Save & Continue');

  return (
    <div
      style={{
        display: 'flex',
        justifyContent: showBack ? 'space-between' : 'flex-end',
        alignItems: 'center',
        paddingTop: 8,
      }}
    >
      {showBack && (
        <Button
          variant="outline"
          size="lg"
          onClick={onBack}
          disabled={isSaving}
        >
          <ArrowLeft size={15} />
          Kembali
        </Button>
      )}

      <Button
        variant="primary"
        size="lg"
        onClick={onSaveContinue}
        loading={isSaving}
      >
        {isSaving ? 'Menyimpan...' : displayLabel}
        {!isSaving && <ArrowRight size={15} />}
      </Button>
    </div>
  );
}