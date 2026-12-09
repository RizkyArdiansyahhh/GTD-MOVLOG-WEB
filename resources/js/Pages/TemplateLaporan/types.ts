export interface SopFieldItem {
    id: number;
    field_key: string;
    action_key: string;
    scope: 'CHECKPOINT' | 'MOVEMENT' | string;
    movement_type?: string | null;
    label: string;
    field_type: string;
    input_type: string;
    required: boolean;
    is_required?: boolean;
    allow_multiple?: boolean;
    is_repeatable?: boolean;
    options?: string[] | null;
    options_source?: string | null;
    gate_rule?: string | null;
    sort_order: number;
    min_photos?: number;
    max_photos?: number | null;
}

export interface SopActionGroup {
    key: string;
    title: string;
    scope: 'CHECKPOINT' | 'MOVEMENT' | string;
    movement_type?: string | null;
    is_repeatable?: boolean;
    gate_rule?: string | null;
    fields: SopFieldItem[];
    photo_slots: SopFieldItem[];
}

export interface MasterTemplateItem {
    id: number;
    name: string;
    description?: string | null;
    checkpoint_id: number;
    checkpoint_name?: string;
    checkpoint_sequence?: number;
    applies_to_report_type: string;
    actions_count: number;
    fields_count: number;
    photo_slots_count: number;
    total_fields_count: number;
    is_used: boolean;
    is_locked?: boolean;
    actions?: SopActionGroup[];
    fields?: SopFieldItem[];
    photo_slots?: SopFieldItem[];
    created_at?: string;
    updated_at?: string;
}

export interface CheckpointOption {
    id: number;
    name: string;
    sequence: number;
    type?: string;
}
