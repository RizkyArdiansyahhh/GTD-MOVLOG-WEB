export interface CustomerCompany {
    id: string;
    company_name: string;
    pic_name: string | null;
    email?: string | null;
    phone?: string | null;
}

export interface CustomerStats {
    total_shipments: number;
    active_shipments: number;
    in_transit: number;
    completed_last_7d: number;
    total_cargo_tonnage: number;
    completed_shipments?: number;
}

export interface ShipmentSummary {
    id: string;
    assignment_no: string;
    cargo_name: string;
    origin: string;
    destination: string;
    status: string;
    quantity: number;
    unit: string;
    current_checkpoint: string | null;
    progress_percent: number;
    completed_checkpoints?: number;
    total_checkpoints?: number;
    eta: string;
    updated_at?: string | null;
    units: Array<{ name: string; qty: number }>;
}

export interface CheckpointOverviewGroup {
    id: number;
    name: string;
    sequence: number;
    active_fleets: number;
    shipments: Array<{
        id: string;
        assignment_no: string;
        cargo_name: string;
        total_quantity?: number;
        unit?: string;
        origin?: string | null;
        destination?: string | null;
        status_label?: string;
        progress_percent?: number;
        completed_checkpoints?: number;
        total_checkpoints?: number;
        eta?: string;
        last_updated_at?: string | null;
    }>;
}

export interface CustomerMovementSummary {
    name: string;
    type: string;
    status: string;
}

export interface CustomerPackingListProgressItem {
    item_name: string;
    measure_type: string;
    unit: string;
    total_quantity: number;
    done_quantity: number;
    remaining_quantity: number;
    percentage: number;
    status_label: string;
}

export interface CustomerPackingListProgress {
    stage_name?: string;
    overall: {
        calculation_mode: string;
        total_quantity: number | null;
        done_quantity: number | null;
        remaining_quantity: number | null;
        unit: string | null;
        percentage: number;
        status_label: string;
    };
    items: CustomerPackingListProgressItem[];
}

export interface CustomerDischargeSessionSummary {
    movement_name: string;
    session_number: number;
    status: string;
    started_at: string | null;
    ended_at: string | null;
    total_quantity: number;
    summary: Array<{
        item_name: string;
        unit: string;
        total_quantity: number;
    }>;
}

export interface CustomerDischargeSummary {
    bongkar_status: string;
    status_label: string;
    active_session_count: number;
    total_quantity: number;
    sessions: CustomerDischargeSessionSummary[];
}

export interface OperationalPhoto {
    id: string;
    url: string;
    caption: string | null;
    taken_at: string | null;
    stage_sequence: number;
    stage_label: string;
    checkpoint_name: string;
    movement_name: string | null;
}

export interface ShipmentTimelineItem {
    checkpoint_name: string;
    stage_label?: string;
    sequence: number;
    status: string;
    actual_start: string | null;
    actual_finish: string | null;
    latest_activity_at?: string | null;
    movements_total?: number;
    movements_completed?: number;
    movements?: CustomerMovementSummary[];
    packing_list_progress?: CustomerPackingListProgress | null;
    discharge_summary?: CustomerDischargeSummary | null;
    photos?: OperationalPhoto[];
}

export interface ShipmentDetail {
    id: string;
    assignment_no: string;
    contract_no?: string | null;
    customer_name?: string;
    cargo_name: string;
    cargo_type?: string;
    total_quantity: number;
    total_weight?: string | null;
    unit: string;
    origin: string;
    destination: string;
    status: string;
    created_at: string;
    last_updated_at?: string | null;
    progress_percent: number;
    completed_checkpoints?: number;
    total_checkpoints?: number;
    eta?: string;
    current_checkpoint?: string;
}

export interface CustomerShipmentListItem {
    id: string;
    assignment_no: string;
    contract_no?: string | null;
    customer_name?: string;
    cargo_name: string;
    cargo_type?: string;
    origin: string;
    destination: string;
    status: string;
    quantity: number;
    unit: string;
    current_checkpoint: string;
    progress_percent: number;
    completed_checkpoints?: number;
    total_checkpoints?: number;
    created_at: string;
    last_updated_at?: string | null;
    last_updated_iso?: string | null;
    eta?: string;
    units?: Array<{ name: string; qty: number }>;
}

export interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: Array<{
        url: string | null;
        label: string;
        active: boolean;
    }>;
}

export interface SessionUnitItem {
    unit_name: string;
    quantity: number;
    notes: string | null;
}
