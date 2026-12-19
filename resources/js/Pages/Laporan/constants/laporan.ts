import type { DateRangePreset } from '../types/laporan';

export const DATE_RANGE_PRESETS: { key: DateRangePreset; label: string }[] = [
    { key: '7days', label: 'Last 7 Days' },
    { key: 'thisMonth', label: 'This Month' },
    { key: 'lastQuarter', label: 'Last Quarter' },
];
