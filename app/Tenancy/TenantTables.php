<?php

namespace App\Tenancy;

/**
 * Daftar tabel milik klien (punya kolom tenant_id). Tes TenantTablesTest
 * memastikan daftar ini sama dengan isi database, jadi tabel baru yang lupa
 * diberi tenant_id langsung ketahuan.
 */
final class TenantTables
{
    public const ALL = [
        'users', 'roles', 'app_settings',
        'products', 'product_groups', 'product_bundle_items', 'product_imports',
        'suppliers', 'supplier_replacements', 'supplier_replacement_items',
        'inbounds', 'inbound_items', 'cartons', 'carton_events', 'stock_transfer_cartons',
        'outbounds', 'outbound_items', 'outbound_bundles',
        'stock_movements', 'stock_adjustments', 'stock_adjustment_items',
        'stock_opnames', 'stock_opname_items',
        'damaged_disposals', 'damaged_disposal_items', 'damaged_disposal_outputs',
        'return_receipts', 'return_receipt_items', 'return_receipt_foreign_items',
        'shipment_orders', 'shipment_order_items',
        'stock_api_sync_records', 'stock_api_allowed_ips',
        'job_positions', 'work_shifts', 'holidays', 'employees',
        'attendance_locations', 'attendance_devices', 'attendance_punches', 'attendance_leaves',
        'employee_payrolls', 'payroll_components', 'employee_payroll_components', 'payroll_tax_brackets',
        'payroll_runs', 'payslips', 'payslip_lines',
        // HRIS: jadwal, pengajuan & persetujuan, cuti, lembur, reimbursement, kasbon
        'shift_patterns', 'work_schedules', 'hr_approvals', 'attendance_corrections', 'shift_change_requests',
        'leave_types', 'leave_balance_adjustments', 'overtime_requests',
        'reimbursement_types', 'reimbursements', 'employee_loans', 'employee_loan_installments',
        'channel_accounts', 'channel_listings', 'channel_orders', 'channel_order_items',
        'channel_stock_syncs', 'channel_sync_runs', 'channel_webhook_events', 'channel_returns',
        'listing_category_maps', 'listing_copy_batches', 'listing_copy_items', 'listing_publications', 'channel_payouts',
        'marketplace_claims', 'marketplace_claim_items', 'marketplace_claim_attachments', 'marketplace_claim_events',
        'channel_price_rules', 'channel_price_overrides', 'channel_price_changes', 'channel_price_pushes',
        'channel_stock_allocations',
        'warehouses', 'warehouse_stocks', 'stock_transfers', 'stock_transfer_items',
        'warehouse_locations', 'location_stocks', 'location_movements', 'location_moves', 'location_move_items',
        'pick_batches', 'pick_batch_orders', 'pick_batch_lines', 'pick_batch_items',
        'stock_lots', 'stock_lot_movements',
        'subscriptions', 'subscription_events', 'invoices', 'invoice_items', 'payments',
        'module_setting_changes',
        // Bahan Baku, Pembelian, Produksi, Akuntansi
        'materials', 'material_stocks', 'material_movements', 'material_adjustments', 'material_adjustment_items',
        'purchase_orders', 'purchase_order_items', 'purchase_receipts', 'purchase_receipt_items',
        'purchase_bills', 'purchase_bill_items', 'purchase_payments',
        'boms', 'bom_items', 'production_orders', 'production_order_outputs', 'production_order_materials',
        'accounts', 'journal_entries', 'journal_lines',
    ];

    /** Tabel global yang sengaja TIDAK dipisah per tenant. */
    public const GLOBAL = [
        'tenants', 'permissions', 'permission_role', 'permission_user', 'mobile_tokens', 'mobile_app_releases',
        'migrations', 'sessions', 'password_reset_tokens', 'cache', 'cache_locks',
        'jobs', 'job_batches', 'failed_jobs',
        'plans', 'billing_sequences',
        'platform_settings', 'platform_setting_changes',
        // Riwayat tindakan admin platform; klien yang dituju di client_tenant_id.
        'platform_audit_logs',
    ];
}
