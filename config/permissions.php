<?php

use App\Filament\Design\Widgets\ArtworkPipelineWidget;
use App\Filament\Design\Widgets\DesignCompletionRateWidget;
use App\Filament\Design\Widgets\DesignQueueWidget;
use App\Filament\Design\Widgets\DesignSLAStats;
use App\Filament\Finance\Widgets\CashflowActivityWidget;
use App\Filament\Finance\Widgets\FinancePanelStats;
use App\Filament\Finance\Widgets\InvoiceCollectionRateWidget;
use App\Filament\Finance\Widgets\ReceivablesRiskWidget;
use App\Filament\Hr\Widgets\AttendanceActivityWidget;
use App\Filament\Hr\Widgets\HrPanelStats;
use App\Filament\Hr\Widgets\LeaveApprovalRateWidget;
use App\Filament\Hr\Widgets\WorkforceMixWidget;
use App\Filament\Operations\Widgets\JobPipelineMixWidget;
use App\Filament\Operations\Widgets\OperationsPanelStats;
use App\Filament\Operations\Widgets\PriorityJobValueWidget;
use App\Filament\Production\Widgets\FloorEfficiencyStats;
use App\Filament\Production\Widgets\MachineLoadMixWidget;
use App\Filament\Production\Widgets\MachineOutputPaceWidget;
use App\Filament\Production\Widgets\ProductionCompletionWidget;
use App\Filament\Retail\Widgets\CounterDemandWidget;
use App\Filament\Retail\Widgets\RefillPressureWidget;
use App\Filament\Retail\Widgets\RetailCounterStats;
use App\Filament\Sales\Widgets\SalesCompletionRateWidget;
use App\Filament\Sales\Widgets\SalesMomentumWidget;
use App\Filament\Sales\Widgets\SalesPanelStats;
use App\Filament\Sales\Widgets\SalesStageMixWidget;
use App\Filament\Warehouse\Widgets\LogisticsActivityWidget;
use App\Filament\Warehouse\Widgets\PendingPickListTable;
use App\Filament\Warehouse\Widgets\StockMovementPulseWidget;
use App\Filament\Warehouse\Widgets\WarehouseHealthStats;
use App\Filament\Warehouse\Widgets\WipAvailabilityWidget;
use App\Filament\Widgets\AdminHealthStats;
use App\Filament\Widgets\BankBalanceMixWidget;
use App\Filament\Widgets\ExecutivePulseWidget;
use App\Filament\Widgets\OperationalBottlenecksWidget;
use App\Models\Account;
use App\Models\AccountingExport;
use App\Models\Artwork;
use App\Models\AttendanceSegment;
use App\Models\Bank;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\Bid;
use App\Models\Bond;
use App\Models\CashDeposit;
use App\Models\CostEstimate;
use App\Models\Dieline;
use App\Models\Dispatch;
use App\Models\EmailLog;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\ExpenseTrackingItem;
use App\Models\GoodsReceipt;
use App\Models\Holiday;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Machine;
use App\Models\MaintenanceStoreEntry;
use App\Models\MaterialIssueApproval;
use App\Models\MaterialRequest;
use App\Models\OvertimeRule;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PayPolicy;
use App\Models\PayrollOvertimeEntry;
use App\Models\PayrollRun;
use App\Models\ProductionPlan;
use App\Models\ProductionReport;
use App\Models\Proforma;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SalesOrder;
use App\Models\Shift;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\TextFile;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkSchedule;
use Spatie\Activitylog\Models\Activity;

return [
    'models' => [
        AccountingExport::class => 'accounting-exports',
        Account::class => 'accounts',
        Activity::class => 'activity-logs',
        Artwork::class => 'artworks',
        AttendanceSegment::class => 'attendance-segments',
        BankTransaction::class => 'bank-transactions',
        BankTransfer::class => 'bank-transfers',
        Bank::class => 'banks',
        Bid::class => 'bids',
        Bond::class => 'bonds',
        CashDeposit::class => 'cash-deposits',
        CostEstimate::class => 'cost-estimates',
        Dieline::class => 'dielines',
        Dispatch::class => 'dispatches',
        EmailLog::class => 'email-logs',
        EmployeeLoan::class => 'employee-loans',
        Employee::class => 'employees',
        ExpenseTrackingItem::class => 'expense-tracking-items',
        GoodsReceipt::class => 'goods-receipts',
        Holiday::class => 'holidays',
        InventoryItem::class => 'inventory-items',
        Invoice::class => 'invoices',
        JobOrder::class => 'job-orders',
        JournalEntry::class => 'journal-entries',
        LeaveRequest::class => 'leave-requests',
        LeaveType::class => 'leave-types',
        Machine::class => 'machines',
        MaintenanceStoreEntry::class => 'maintenance-store',
        MaterialIssueApproval::class => 'material-issue-approvals',
        MaterialRequest::class => 'material-requests',
        OvertimeRule::class => 'overtime-rules',
        Partner::class => 'partners',
        PayPolicy::class => 'pay-policies',
        Payment::class => 'payments',
        PayrollOvertimeEntry::class => 'payroll-overtime-entries',
        PayrollRun::class => 'payroll-runs',
        ProductionPlan::class => 'production-plans',
        ProductionReport::class => 'production-reports',
        Proforma::class => 'proformas',
        PurchaseOrderItem::class => 'purchase-order-items',
        PurchaseOrder::class => 'purchase-orders',
        SalesOrder::class => 'sales-orders',
        Shift::class => 'shifts',
        StockAdjustment::class => 'stock-adjustments',
        StockMovement::class => 'stock-movements',
        StockTransfer::class => 'stock-transfers',
        TextFile::class => 'text-files',
        User::class => 'users',
        Warehouse::class => 'warehouses',
        WorkSchedule::class => 'work-schedules',
    ],
    'groups' => [
        'account-statement-report' => [
            'label' => 'Account statement report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'accounting-exports' => [
            'label' => 'Accounting exports',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'download' => 'Download',
                'retry' => 'Retry',
                'generate' => 'Generate',
            ],
        ],
        'accounts' => [
            'label' => 'Accounts',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'deleteAny' => 'Bulk delete records',
                'mapAccountingAccounts' => 'Map accounting accounts',
            ],
        ],
        'activity-logs' => [
            'label' => 'Activity logs',
            'roles' => [],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'back' => 'Back',
            ],
        ],
        'artworks' => [
            'label' => 'Artworks',
            'roles' => ['design', 'operations'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'approve' => 'Approve',
                'download' => 'Download',
                'sendEmail' => 'Send email',
                'deleteAny' => 'Bulk delete records',
                'uploadToJob' => 'Upload artwork to jobs',
            ],
        ],
        'attendance-device' => [
            'label' => 'Attendance device',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'Open attendance device',
            ],
        ],
        'attendance-segments' => [
            'label' => 'Attendance segments',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'update' => 'Edit records',
                'unmatchedNumbers' => 'Unmatched numbers',
                'syncNow' => 'Sync now',
                'create' => 'Create records',
                'export' => 'Export records',
                'importAttendanceCsv' => 'Import attendance csv',
            ],
        ],
        'balance-sheet-report' => [
            'label' => 'Balance sheet report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'bank-transactions' => [
            'label' => 'Bank transactions',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'deposit_cash' => 'Deposit cash',
                'import' => 'Import records',
                'export' => 'Export records',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'bank-transfers' => [
            'label' => 'Bank transfers',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'complete' => 'Mark as completed',
                'cancel' => 'Cancel',
                'delete' => 'Delete records',
            ],
        ],
        'banks' => [
            'label' => 'Banks',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'recalculate_balance' => 'Recalculate balance',
                'delete' => 'Delete records',
                'deposit_cash' => 'Deposit cash',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'bids' => [
            'label' => 'Bids',
            'roles' => ['finance', 'operations'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'submit' => 'Submit',
                'award' => 'Award',
                'mark_lost' => 'Mark lost',
                'send_bond' => 'Send bond',
                'return_bond' => 'Return bond',
                'send_performance_bond' => 'Send performance bond',
                'return_performance_bond' => 'Return performance bond',
                'bidBonds_create' => 'Bid bonds - Create records',
                'bidBonds_issue' => 'Bid bonds - Issue',
                'bidBonds_recover' => 'Bid bonds - Recover',
                'bidBonds_forfeit' => 'Bid bonds - Forfeit',
                'bidBonds_createOption' => 'Bid bonds - Create related options',
                'createOption' => 'Create related options',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'bonds' => [
            'label' => 'Bonds',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'return_bond' => 'Return bond',
            ],
        ],
        'cash-deposits' => [
            'label' => 'Cash deposits',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'post' => 'Post',
                'reverse' => 'Reverse',
                'reconcile_cash' => 'Reconcile cash',
                'delete' => 'Delete records',
                'reconcile' => 'Reconcile cash',
            ],
        ],
        'cost-estimates' => [
            'label' => 'Cost estimates',
            'roles' => ['finance', 'operations', 'sales'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'finalize' => 'Finalize',
                'create_proforma' => 'Create proforma',
                'delete' => 'Delete records',
                'addFinish' => 'Add finish',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'dashboard' => [
            'label' => 'Dashboard',
            'roles' => [],
            'abilities' => [
                'admin' => 'Admin dashboard widgets',
                'design' => 'Design dashboard widgets',
                'finance' => 'Finance dashboard widgets',
                'hr' => 'HR dashboard widgets',
                'operations' => 'Operations dashboard widgets',
                'production' => 'Production dashboard widgets',
                'retail' => 'Retail dashboard widgets',
                'sales' => 'Sales dashboard widgets',
                'warehouse' => 'Warehouse dashboard widgets',
            ],
        ],
        'data-visibility' => [
            'label' => 'Sensitive fields',
            'roles' => [],
            'abilities' => [
                'money' => 'See financial values',
                'finance' => 'See finance fields and sections',
                'warehouse' => 'See warehouse fields and sections',
            ],
        ],
        'dielines' => [
            'label' => 'Dielines',
            'roles' => ['design'],
            'abilities' => [
                'viewAny' => 'See the list',
                'update' => 'Edit records',
                'duplicate' => 'Duplicate',
                'createDieline' => 'Create dieline',
                'deleteAny' => 'Bulk delete records',
                'download_formats' => 'Download saved dieline files',
                'instant_formats' => 'Download generated dieline files',
                'save_download_formats' => 'Save and download dieline files',
                'impose' => 'Generate sheet imposition',
                'download_imposition' => 'Download sheet imposition',
            ],
        ],
        'dispatches' => [
            'label' => 'Dispatches',
            'roles' => ['operations', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'complete_dispatch' => 'Complete dispatch',
                'cancel_dispatch' => 'Cancel dispatch',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'email-logs' => [
            'label' => 'Email logs',
            'roles' => ['design', 'operations'],
            'abilities' => [
                'viewAny' => 'See the list',
            ],
        ],
        'employee-loans' => [
            'label' => 'Employee loans',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'approve' => 'Approve',
                'disburse' => 'Disburse',
                'confirmLegacyFunding' => 'Confirm legacy funding',
                'repay' => 'Repay',
                'create' => 'Create records',
            ],
        ],
        'employees' => [
            'label' => 'Employees',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'reviseSalary' => 'Revise salary',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'attendanceSegments_create' => 'Attendance segments - Create records',
                'attendanceSegments_update' => 'Attendance segments - Edit records',
                'shiftOverrides_create' => 'Shift overrides - Create records',
                'shiftOverrides_update' => 'Shift overrides - Edit records',
                'workAssignments_create' => 'Work assignments - Create records',
                'workAssignments_update' => 'Work assignments - Edit records',
                'workAssignments_endAssignment' => 'Work assignments - End assignment',
                'assignShift' => 'Assign shift',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'expense-tracking-items' => [
            'label' => 'Expense tracking items',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
                'create' => 'Create records',
            ],
        ],
        'expenses' => [
            'label' => 'Expenses',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
            ],
        ],
        'general-ledger-report' => [
            'label' => 'General ledger report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'goods-receipts' => [
            'label' => 'Goods receipts',
            'roles' => ['finance', 'operations', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'viewReceipt' => 'View receipt',
                'matchSupplierBill' => 'Match supplier bill',
                'unmatchSupplierBill' => 'Unmatch supplier bill',
                'reverseDirectReceipt' => 'Reverse direct receipt',
                'directReceipt' => 'Direct receipt',
            ],
        ],
        'holidays' => [
            'label' => 'Holidays',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
            ],
        ],
        'income-statement-report' => [
            'label' => 'Income statement report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'inventory-items' => [
            'label' => 'Inventory items',
            'roles' => ['operations', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'deleteAny' => 'Bulk delete records',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'invoices' => [
            'label' => 'Invoices',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'save' => 'Save',
                'cancel' => 'Cancel',
                'mark_sent' => 'Mark sent',
                'cancel_invoice' => 'Cancel invoice',
                'download' => 'Download',
                'email' => 'Email',
            ],
        ],
        'job-orders' => [
            'label' => 'Job orders',
            'roles' => ['design', 'finance', 'operations', 'production', 'typist', 'warehouse'],
            'default_roles' => [
                'create' => ['operations'],
                'update' => ['operations'],
                'delete' => ['operations'],
                'deleteAny' => ['operations'],
                'forceDelete' => ['operations'],
                'restore' => ['operations'],
                'activate' => ['operations'],
                'complete' => ['operations'],
                'cancel_job_order' => ['operations'],
                'assign_designer' => ['operations'],
                'assign_typist' => ['operations'],
                'send_to_production' => ['operations'],
                'reorder' => ['operations'],
                'exportBulk' => ['operations'],
                'generate_po' => ['operations'],
                'log_production' => ['operations', 'production'],
                'request_materials' => ['operations', 'production'],
                'editCostWorksheet' => ['operations', 'finance'],
                'link_cost_estimate' => ['operations', 'finance'],
                'record_estimated_costs' => ['operations', 'finance'],
                'record_actual_costs' => ['operations', 'finance'],
                'reviewProductionCost' => ['finance'],
                'approve_production_estimate' => ['finance'],
                'receive_finished_stock' => ['finance'],
                'set_product_sales_tax' => ['finance'],
                'recordPayment' => ['operations', 'finance'],
                'invoice' => ['operations', 'finance'],
                'pay' => ['finance'],
                'manageMaterials' => ['operations', 'warehouse'],
                'issue_materials' => ['operations', 'warehouse'],
                'returnMaterials' => ['operations', 'warehouse'],
                'return_materials' => ['operations', 'warehouse'],
                'review_files' => ['design', 'operations', 'typist'],
                'create_dispatch' => ['warehouse'],
            ],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'reorder' => 'Duplicate job order',
                'print_job_order' => 'Print job order',
                'activate' => 'Start job order',
                'complete' => 'Mark as completed',
                'cancel_job_order' => 'Cancel job order',
                'invoice' => 'Invoice',
                'download' => 'Download',
                'pay' => 'Pay',
                'issue_materials' => 'Issue materials',
                'return_materials' => 'Return materials',
                'generate_po' => 'Generate po',
                'delete' => 'Delete records',
                'link_cost_estimate' => 'Link cost estimate',
                'approve_production_estimate' => 'Approve production estimate',
                'receive_finished_stock' => 'Receive finished stock',
                'set_product_sales_tax' => 'Set product sales tax',
                'assign_designer' => 'Assign designer',
                'assign_typist' => 'Assign typist',
                'send_to_production' => 'Send to production',
                'log_production' => 'Log production',
                'request_materials' => 'Request materials',
                'import' => 'Import records',
                'export' => 'Export records',
                'review_files' => 'Review files',
                'create_dispatch' => 'Create dispatch',
                'artworks_create' => 'Artworks - Create records',
                'artworks_update' => 'Artworks - Edit records',
                'artworks_approve' => 'Artworks - Approve',
                'artworks_delete' => 'Artworks - Delete records',
                'artworks_deleteAny' => 'Artworks - Bulk delete records',
                'materialRequests_create' => 'Material requests - Create records',
                'materialRequests_update' => 'Material requests - Edit records',
                'materialRequests_delete' => 'Material requests - Delete records',
                'materialRequests_issue' => 'Material requests - Issue',
                'materialRequests_deleteAny' => 'Material requests - Bulk delete records',
                'payments_create' => 'Payments - Create records',
                'textFiles_create' => 'Text files - Create records',
                'textFiles_update' => 'Text files - Edit records',
                'textFiles_approve' => 'Text files - Approve',
                'textFiles_download' => 'Text files - Download',
                'textFiles_delete' => 'Text files - Delete records',
                'createOption' => 'Create related options',
                'exportBulk' => 'Export selected records',
                'record_estimated_costs' => 'Record estimated costs',
                'record_actual_costs' => 'Record actual costs',
                'editCostWorksheet' => 'Edit cost worksheet',
                'reviewProductionCost' => 'Review production costs',
                'recordPayment' => 'Record job payments',
                'manageMaterials' => 'Manage job materials',
                'returnMaterials' => 'Return job materials',
            ],
        ],
        'journal-entries' => [
            'label' => 'Journal entries',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'leave-requests' => [
            'label' => 'Leave requests',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'approve' => 'Approve',
                'reject' => 'Reject',
                'createOption' => 'Create related options',
                'create' => 'Create records',
            ],
        ],
        'leave-types' => [
            'label' => 'Leave types',
            'roles' => ['hr'],
            'abilities' => [
                'create' => 'Create leave types',
            ],
        ],
        'machines' => [
            'label' => 'Machines',
            'roles' => ['production'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'maintenance-store' => [
            'label' => 'Maintenance store entries',
            'roles' => ['warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'checkoutTool' => 'Checkout tool',
                'issueSparePart' => 'Issue spare part',
                'returnTool' => 'Return tool',
                'reportToolDisposition' => 'Report tool disposition',
            ],
        ],
        'material-issue-approvals' => [
            'label' => 'Material issue approvals',
            'roles' => ['operations'],
            'abilities' => [
                'viewAny' => 'See the list',
                'approve' => 'Approve',
                'reject' => 'Reject',
            ],
        ],
        'material-requests' => [
            'label' => 'Material requests',
            'roles' => ['operations', 'production', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'issue' => 'Issue',
                'deleteAny' => 'Bulk delete records',
                'create' => 'Create records',
            ],
        ],
        'overtime-rules' => [
            'label' => 'Overtime rules',
            'roles' => [],
            'abilities' => [
                'viewAny' => 'See the list',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
                'create' => 'Create records',
            ],
        ],
        'partners' => [
            'label' => 'Partners',
            'roles' => ['design', 'finance', 'operations'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'viewPartner' => 'View partner',
                'statement' => 'Statement',
                'jobOrders_create' => 'Job orders - Create records',
                'jobOrders_associate' => 'Job orders - Associate',
                'jobOrders_update' => 'Job orders - Edit records',
                'jobOrders_dissociate' => 'Job orders - Dissociate',
                'jobOrders_delete' => 'Job orders - Delete records',
                'jobOrders_dissociateBulk' => 'Job orders - Dissociate bulk',
                'jobOrders_deleteAny' => 'Job orders - Bulk delete records',
                'deleteAny' => 'Bulk delete records',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'pay-policies' => [
            'label' => 'Pay policies',
            'roles' => ['finance', 'hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Save payroll policy',
            ],
        ],
        'payables-aging-report' => [
            'label' => 'Payables aging report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'payments' => [
            'label' => 'Payments',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'void' => 'Void payment',
                'import' => 'Import records',
                'export' => 'Export records',
                'createOption' => 'Create related options',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'payroll-overtime-entries' => [
            'label' => 'Payroll overtime entries',
            'roles' => ['finance', 'hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'generate' => 'Generate',
                'approveSelected' => 'Approve selected',
                'approve' => 'Approve',
                'reject' => 'Reject',
            ],
        ],
        'payroll-settings' => [
            'label' => 'Payroll settings',
            'roles' => ['finance'],
            'abilities' => ['viewAny' => 'Open payroll settings'],
        ],
        'payroll-runs' => [
            'label' => 'Payroll runs',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'setupPayroll' => 'Setup payroll',
                'reviewAttendance' => 'Review attendance',
                'approve' => 'Approve',
                'generatePayments' => 'Generate payments',
                'reviewOvertime' => 'Review overtime',
                'addEmployee' => 'Add employee',
                'removePayrollEmployee' => 'Remove an employee from payroll',
                'editPayrollDetails' => 'Edit payroll detail lines',
                'approveOvertimeEntry' => 'Approve overtime on a payroll run',
                'rejectOvertimeEntry' => 'Reject overtime on a payroll run',
                'payslip' => 'Download payslip',
                'downloadBankAdvice' => 'Download bank advice',
                'exportRegister' => 'Export register',
                'createPayroll' => 'Create payroll',
                'recordRemittance' => 'Record remittance',
                'correctPayroll' => 'Correct payroll',
                'exportRemittances' => 'Export remittances',
                'downloadHistoricalAdvice' => 'Download historical advice',
                'payrollRunEmployees_payslip' => 'Payroll run employees - Payslip',
                'payrollRunEmployees_details' => 'Payroll run employees - Details',
                'batch_submitted' => 'Mark payment batch submitted',
                'batch_settled' => 'Mark payment batch settled',
                'batch_failed' => 'Mark payment batch failed',
            ],
        ],
        'production-plans' => [
            'label' => 'Production plans',
            'roles' => ['operations', 'production'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'approve' => 'Approve',
                'delete' => 'Delete records',
                'report_week' => 'Report week',
                'add_task' => 'Add task',
                'add_machine' => 'Add machine',
            ],
        ],
        'production-reports' => [
            'label' => 'Production reports',
            'roles' => ['operations', 'production'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'update' => 'Edit records',
                'submit' => 'Submit',
                'delete' => 'Delete records',
            ],
        ],
        'profit-loss-statement-report' => [
            'label' => 'Profit loss statement report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'profile' => [
            'label' => 'Profile',
            'roles' => ['admin', 'design', 'finance', 'hr', 'operations', 'production', 'retail', 'sales', 'staff', 'warehouse'],
            'abilities' => [
                'save' => 'Save profile',
            ],
        ],
        'proformas' => [
            'label' => 'Proformas',
            'roles' => ['finance', 'operations'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'view_job_orders' => 'View job orders',
                'download' => 'Download',
                'email' => 'Email',
                'approve' => 'Approve',
                'create_job_order' => 'Create job order',
                'delete' => 'Delete records',
                'add_paper' => 'Add paper',
                'add_deliverable' => 'Add deliverable',
                'add_task' => 'Add task',
                'createOption' => 'Create related options',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'purchase-order-items' => [
            'label' => 'Purchase order items',
            'roles' => ['finance', 'operations'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'deleteAny' => 'Bulk delete records',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'purchase-orders' => [
            'label' => 'Purchase orders',
            'roles' => ['finance', 'operations', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'approve' => 'Approve',
                'receive' => 'Receive',
                'mark_received' => 'Mark received',
                'cancel' => 'Cancel',
                'pay' => 'Pay',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'payments_create' => 'Payments - Create records',
                'add_item' => 'Add item',
                'createOption' => 'Create related options',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'receivables-aging-report' => [
            'label' => 'Receivables aging report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'sales-orders' => [
            'label' => 'Sales orders',
            'roles' => ['finance', 'retail', 'sales'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'complete' => 'Mark as completed',
                'submit_items' => 'Submit items',
                'pay' => 'Pay',
                'invoice' => 'Invoice',
                'download' => 'Download',
                'void' => 'Void',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'payments_create' => 'Payments - Create records',
                'edit' => 'Open edit form',
                'import_items' => 'Import items',
                'add_item' => 'Add item',
                'createOption' => 'Create related options',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'settings' => [
            'label' => 'Settings',
            'roles' => [],
            'abilities' => [
                'save' => 'Save settings',
                'create' => 'Create user roles',
                'update' => 'Edit user roles',
                'delete' => 'Delete user roles',
                'configureAttendanceDevice' => 'Configure attendance device',
                'testAttendanceDevice' => 'Test attendance device',
                'configure_peachtree_desktop' => 'Configure Peachtree Desktop integration',
                'configure_xero' => 'Configure Xero integration',
                'configure_quickbooks' => 'Configure QuickBooks integration',
                'configure_sage_cloud' => 'Configure Sage Cloud integration',
                'configure_sql' => 'Configure SQL export integration',
            ],
        ],
        'shifts' => [
            'label' => 'Shifts',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'duplicate' => 'Duplicate',
                'delete' => 'Delete records',
            ],
        ],
        'stock-adjustments' => [
            'label' => 'Stock adjustments',
            'roles' => ['warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'post' => 'Post',
                'delete' => 'Delete records',
                'import' => 'Import records',
                'export' => 'Export records',
                'import_items' => 'Import items',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'stock-movements' => [
            'label' => 'Stock movements',
            'roles' => ['finance', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'import' => 'Import records',
                'export' => 'Export records',
                'exportBulk' => 'Export selected records',
            ],
        ],
        'stock-overview' => [
            'label' => 'Stock overview',
            'roles' => ['warehouse'],
            'abilities' => [
                'viewAny' => 'Open stock overview',
                'export' => 'Export stock balances',
            ],
        ],
        'stock-transfers' => [
            'label' => 'Stock transfers',
            'roles' => ['warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'complete' => 'Mark as completed',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'text-files' => [
            'label' => 'Text files',
            'roles' => ['typist'],
            'abilities' => [
                'viewAny' => 'See the list',
                'create' => 'Create records',
                'update' => 'Edit records',
                'approve' => 'Approve',
                'download' => 'Download',
                'deleteAny' => 'Bulk delete records',
                'uploadToJob' => 'Upload text files to jobs',
            ],
        ],
        'trial-balance-report' => [
            'label' => 'Trial balance report',
            'roles' => ['finance'],
            'abilities' => [
                'viewAny' => 'Open report',
                'export' => 'Export report',
            ],
        ],
        'user-roles' => [
            'label' => 'User roles',
            'roles' => [],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'users' => [
            'label' => 'Users',
            'roles' => [],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
                'changePassword' => 'Change password',
            ],
        ],
        'warehouses' => [
            'label' => 'Warehouses',
            'roles' => ['operations', 'warehouse'],
            'abilities' => [
                'viewAny' => 'See the list',
                'view' => 'View records',
                'create' => 'Create records',
                'update' => 'Edit records',
                'delete' => 'Delete records',
                'deleteAny' => 'Bulk delete records',
            ],
        ],
        'work-schedules' => [
            'label' => 'Work schedules',
            'roles' => ['hr'],
            'abilities' => [
                'viewAny' => 'See the list',
            ],
        ],
    ],
    // Existing action restrictions that differ from the resource's default access.
    // The role editor uses these to preselect radios and keeps unchanged entries implicit.
    'role_editor_defaults' => [
        'artworks' => ['approve' => ['operations']],
        'bids' => [
            'create' => ['operations'],
            'update' => ['operations'],
            'delete' => ['operations'],
            'deleteAny' => ['operations'],
            'submit' => ['operations'],
            'award' => ['operations'],
            'mark_lost' => ['operations'],
            'send_bond' => [],
            'return_bond' => [],
            'send_performance_bond' => [],
            'return_performance_bond' => [],
        ],
        'cash-deposits' => ['reconcile_cash' => [], 'reconcile' => []],
        'cost-estimates' => ['*' => ['finance', 'operations']],
        'data-visibility' => [
            'money' => ['finance', 'operations'],
            'finance' => ['finance'],
            'warehouse' => ['warehouse'],
        ],
        'dispatches' => ['*' => ['warehouse']],
        'goods-receipts' => [
            'directReceipt' => ['operations', 'warehouse'],
            'matchSupplierBill' => ['finance'],
            'unmatchSupplierBill' => ['finance'],
            'reverseDirectReceipt' => ['operations'],
        ],
        'invoices' => ['create' => []],
        'job-orders' => [
            'artworks_create' => ['design', 'operations'],
            'artworks_update' => ['design', 'operations'],
            'artworks_approve' => ['operations'],
            'artworks_delete' => ['design', 'operations'],
            'artworks_deleteAny' => ['design', 'operations'],
            'materialRequests_issue' => ['operations', 'warehouse'],
            'payments_create' => ['finance'],
            'textFiles_create' => ['operations', 'typist'],
            'textFiles_update' => ['operations', 'typist'],
            'textFiles_approve' => ['operations'],
            'textFiles_delete' => ['operations', 'typist'],
        ],
        'material-requests' => ['issue' => ['warehouse']],
        'partners' => [
            'create' => ['operations'],
            'update' => ['operations'],
            'deleteAny' => ['operations'],
            'exportBulk' => ['operations'],
        ],
        'pay-policies' => ['create' => ['finance']],
        'purchase-order-items' => [
            'update' => ['operations'],
            'delete' => ['operations'],
            'deleteAny' => ['operations'],
        ],
        'purchase-orders' => [
            'create' => ['operations'],
            'update' => ['operations'],
            'approve' => ['operations'],
            'receive' => ['warehouse'],
            'mark_received' => ['operations'],
            'cancel' => ['operations'],
            'pay' => ['finance'],
            'delete' => ['operations'],
            'payments_create' => ['finance'],
            'exportBulk' => ['operations'],
        ],
        'sales-orders' => [
            'pay' => ['finance'],
            'invoice' => ['finance'],
            'payments_create' => ['finance'],
        ],
        'text-files' => ['approve' => []],
        'warehouses' => [
            'create' => ['operations'],
            'update' => ['operations'],
            'delete' => ['operations'],
            'deleteAny' => ['operations'],
        ],
    ],
    'dashboard_widgets' => [
        'admin' => [
            AdminHealthStats::class,
            ExecutivePulseWidget::class,
            OperationalBottlenecksWidget::class,
            BankBalanceMixWidget::class,
        ],
        'design' => [
            DesignSLAStats::class,
            ArtworkPipelineWidget::class,
            DesignQueueWidget::class,
            DesignCompletionRateWidget::class,
        ],
        'finance' => [
            FinancePanelStats::class,
            BankBalanceMixWidget::class,
            ReceivablesRiskWidget::class,
            InvoiceCollectionRateWidget::class,
            CashflowActivityWidget::class,
        ],
        'hr' => [
            HrPanelStats::class,
            WorkforceMixWidget::class,
            AttendanceActivityWidget::class,
            LeaveApprovalRateWidget::class,
        ],
        'operations' => [
            OperationsPanelStats::class,
            JobPipelineMixWidget::class,
            PriorityJobValueWidget::class,
        ],
        'production' => [
            FloorEfficiencyStats::class,
            MachineOutputPaceWidget::class,
            MachineLoadMixWidget::class,
            ProductionCompletionWidget::class,
        ],
        'retail' => [
            RetailCounterStats::class,
            CounterDemandWidget::class,
            RefillPressureWidget::class,
        ],
        'sales' => [
            SalesPanelStats::class,
            SalesMomentumWidget::class,
            SalesStageMixWidget::class,
            SalesCompletionRateWidget::class,
        ],
        'warehouse' => [
            WarehouseHealthStats::class,
            LogisticsActivityWidget::class,
            WipAvailabilityWidget::class,
            PendingPickListTable::class,
            StockMovementPulseWidget::class,
        ],
    ],
];
