import type { PackingListProgressData } from '@/Components/PackingListProgressCard';

export type LogisticsStage = 'Kapal' | 'Tongkang' | 'Pelabuhan' | 'Site';

export type StageType = 'kapal' | 'tongkang' | 'pelabuhan' | 'site';
export type StageStatus = 'pending' | 'aktif' | 'selesai';

export interface FieldWorker {
    id: string;
    name: string;
    email?: string;
    phone?: string;
    employee_id?: string;
    role_label?: string;
    status_label?: string;
    is_primary?: boolean;
    responsibility_scope?: string;
}

export interface TemplateFieldOption {
    id?: number;
    field_key: string;
    action_key?: string;
    scope?: string;
    movement_type?: string | null;
    label: string;
    field_type: string;
    input_type?: string;
    required: boolean;
    is_required?: boolean;
    options?: string[] | null;
    options_source?: string | null;
    sort_order?: number;
    gate_rule?: string | null;
}

export interface TemplatePhotoSlot {
    id?: number;
    field_key: string;
    action_key?: string;
    scope?: string;
    movement_type?: string | null;
    label: string;
    field_type: 'photo' | string;
    input_type?: string;
    required: boolean;
    is_required?: boolean;
    sort_order?: number;
    gate_rule?: string | null;
    min_photos?: number;
    max_photos?: number | null;
}

export interface ReportActionSnapshot {
    key: string;
    title: string;
    scope: string;
    movement_type?: string | null;
    is_repeatable?: boolean;
    gate_rule?: string | null;
    fields: TemplateFieldOption[];
    photo_slots: TemplatePhotoSlot[];
}

export interface TemplateSnapshot {
    template_id: number;
    template_name: string;
    version?: number;
    actions?: ReportActionSnapshot[];
    fields: TemplateFieldOption[];
    photo_slots: TemplatePhotoSlot[];
    applies_to_report_type?: string;
}

export interface ReportPhotoItem {
    id: string;
    template_field_id?: number | null;
    field_key?: string;
    photo_url: string;
    caption?: string | null;
    taken_at?: string | null;
}

export interface DischargeLogItem {
    id: string;
    quantity: number;
    event_at: string | null;
    notes: string | null;
    user_name: string;
}

export interface MovementReport {
    id: string;
    status: 'draft' | 'in_progress' | 'completed';
    version?: number;
    event_at: string | null;
    latitude: number | null;
    longitude: number | null;
    values: Record<string, any>;
    photos: ReportPhotoItem[];
}

export interface MovementItem {
    id: string;
    movement_name: string;
    movement_type: string;
    parent_movement_id?: string | null;
    parent_name?: string | null;
    sequence: number;
    status: string;
    report_status: 'not_started' | 'draft' | 'in_progress' | 'completed';
    is_completed: boolean;
    allocated_quantity?: number;
    reported_quantity?: number;
    remaining_quantity?: number;
    percentage?: number;
    discharge_logs?: DischargeLogItem[];
    report: MovementReport | null;
}

export interface ParentTongkangOption {
    id: string;
    movement_name: string;
}

export interface SessionStage {
    id: string;
    stage_type: StageType;
    stage_name?: string;
    stage_order: number;
    status: StageStatus;
    can_add_movement?: boolean;
    movement_label?: string;
    completed_movement_count?: number;
    total_movement_count?: number;
    is_ready_to_complete?: boolean;
    template_snapshot?: TemplateSnapshot | null;
    available_parents?: ParentTongkangOption[];
    movements?: MovementItem[];
    packing_list_progress?: PackingListProgressData | null;
    pic_user: FieldWorker | null;
    workers: FieldWorker[];
    notes: string | null;
    started_at: string | null;
    completed_at: string | null;
}

export interface SessionUnit {
    id?: string;
    unit_name: string;
    quantity: number;
    notes?: string | null;
}

export interface WorkSession {
    id: string;
    sessionId: string;
    status?: string;
    customerName?: string | null;
    origin?: string | null;
    destination?: string | null;
    cargoName?: string | null;
    totalQuantity?: number | null;
    cargoUnit?: string | null;
    units: SessionUnit[];
    stages: SessionStage[];
    notes: string | null;
    createdAt?: string;
    finance_triggered_at?: string | null;
    finance_notes?: string | null;
    // Derived fields for backward compat / table display
    unitName?: string;
    currentStage?: LogisticsStage;
    petugas?: string;
}

export const STAGE_LABELS: Record<StageType, string> = {
    kapal: 'Kapal',
    tongkang: 'Tongkang',
    pelabuhan: 'Pelabuhan',
    site: 'Site',
};

export const STAGE_ORDER: StageType[] = ['kapal', 'tongkang', 'pelabuhan', 'site'];
