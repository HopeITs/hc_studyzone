<?php

declare(strict_types=1);

namespace App\Enums;

enum UserPermission: string
{
    case ViewStudents = 'view_students';
    case CreateStudent = 'create_student';
    case EditStudent = 'edit_student';
    case DeleteStudent = 'delete_student';
    case ViewEntries = 'view_entries';
    case CreateEntry = 'create_entry';
    case EditEntry = 'edit_entry';
    case DeleteEntry = 'delete_entry';
    case ViewInvoices = 'view_invoices';
    case CreateInvoice = 'create_invoice';
    case EditInvoice = 'edit_invoice';
    case OpenPointOfSale = 'open_point_of_sale';
    case SaveUnpaidInvoice = 'save_unpaid_invoice';
    case CollectInvoice = 'collect_invoice';
    case CancelInvoice = 'cancel_invoice';
    case PrintInvoice = 'print_invoice';
    case RecordTeamAllocation = 'record_team_allocation';

    // Additional student actions
    case ExportStudents = 'export_students';
    case ViewStudentQr = 'view_student_qr';
    case DownloadStudentQr = 'download_student_qr';

    // Additional visit actions
    case ExportEntries = 'export_entries';
    case AddEntryService = 'add_entry_service';
    case RemoveEntryService = 'remove_entry_service';

    // Qualifications
    case ViewEducations = 'view_educations';
    case CreateEducation = 'create_education';
    case EditEducation = 'edit_education';
    case DeleteEducation = 'delete_education';
    case ViewStudentEducations = 'view_student_educations';
    case AddStudentEducation = 'add_student_education';
    case EditStudentEducation = 'edit_student_education';
    case DeleteStudentEducation = 'delete_student_education';

    // Services
    case ViewServices = 'view_services';
    case CreateService = 'create_service';
    case EditService = 'edit_service';
    case DeleteService = 'delete_service';
    case ToggleServiceActive = 'toggle_service_active';

    // Service categories
    case ViewServiceCategories = 'view_service_categories';
    case CreateServiceCategory = 'create_service_category';
    case EditServiceCategory = 'edit_service_category';
    case DeleteServiceCategory = 'delete_service_category';

    // Service prices
    case ViewServicePrices = 'view_service_prices';
    case CreateServicePrice = 'create_service_price';
    case EditServicePrice = 'edit_service_price';
    case DeleteServicePrice = 'delete_service_price';

    // Cities
    case ViewCities = 'view_cities';
    case CreateCity = 'create_city';
    case EditCity = 'edit_city';
    case DeleteCity = 'delete_city';
    case ManageCityLinks = 'manage_city_links';

    // Centers
    case ViewCenters = 'view_centers';
    case CreateCenter = 'create_center';
    case EditCenter = 'edit_center';
    case DeleteCenter = 'delete_center';

    // Streets
    case ViewStreets = 'view_streets';
    case CreateStreet = 'create_street';
    case EditStreet = 'edit_street';
    case DeleteStreet = 'delete_street';

    // Users
    case ViewUsers = 'view_users';
    case CreateUser = 'create_user';
    case EditUser = 'edit_user';
    case ToggleUserActive = 'toggle_user_active';
    case DeleteUser = 'delete_user';
    case AssignUserLocation = 'assign_user_location';
    case ChangeUserRole = 'change_user_role';

    // Expenses
    case ViewExpenses = 'view_expenses';
    case CreateExpense = 'create_expense';
    case EditExpense = 'edit_expense';
    case DeleteExpense = 'delete_expense';
    case DownloadExpenseReceipt = 'download_expense_receipt';

    // Inventory
    case ViewInventory = 'view_inventory';
    case CreateInventoryItem = 'create_inventory_item';
    case EditInventoryItem = 'edit_inventory_item';
    case DeleteInventoryItem = 'delete_inventory_item';
    case RecordInventoryPurchase = 'record_inventory_purchase';
    case AdjustInventory = 'adjust_inventory';
    case ImportInventory = 'import_inventory';
    case ExportInventory = 'export_inventory';

    // Cash shifts
    case ViewShifts = 'view_shifts';
    case OpenShift = 'open_shift';
    case CloseShift = 'close_shift';
    case PrintShiftReport = 'print_shift_report';
    case OpenBackdatedShift = 'open_backdated_shift';

    // Locked months
    case ViewLockedMonths = 'view_locked_months';
    case LockMonth = 'lock_month';
    case UnlockMonth = 'unlock_month';

    // Reports
    case ViewReports = 'view_reports';
    case ViewFinancialReport = 'view_financial_report';
    case PrintFinancialReport = 'print_financial_report';
    case ExportReportStudents = 'export_report_students';
    case ExportReportEntries = 'export_report_entries';
    case ExportDashboardStats = 'export_dashboard_stats';

    // Audit
    case ViewActivityLog = 'view_activity_log';
    case ViewStudentAudit = 'view_student_audit';
    case ViewEntryAudit = 'view_entry_audit';

    public static function supportsOverrides(int $role): bool
    {
        // General admins always have everything.
        return in_array($role, [Roles::CityAdmin(), Roles::CenterAdmin(), Roles::MealAdmin(), Roles::Observer(), Roles::Cashier()], true);
    }

    /**
     * The extra cards on the permissions page, in display order. Their
     * labels live under general.user_permissions.catalog.<group>.
     *
     * @return array<string, list<self>>
     */
    public static function catalogGroups(): array
    {
        return [
            'students_extra' => [self::ExportStudents, self::ViewStudentQr, self::DownloadStudentQr],
            'visits_extra' => [self::ExportEntries, self::AddEntryService, self::RemoveEntryService],
            'education' => [
                self::ViewEducations, self::CreateEducation, self::EditEducation, self::DeleteEducation,
                self::ViewStudentEducations, self::AddStudentEducation, self::EditStudentEducation, self::DeleteStudentEducation,
            ],
            'services' => [self::ViewServices, self::CreateService, self::EditService, self::DeleteService, self::ToggleServiceActive],
            'service_categories' => [self::ViewServiceCategories, self::CreateServiceCategory, self::EditServiceCategory, self::DeleteServiceCategory],
            'service_prices' => [self::ViewServicePrices, self::CreateServicePrice, self::EditServicePrice, self::DeleteServicePrice],
            'cities' => [self::ViewCities, self::CreateCity, self::EditCity, self::DeleteCity, self::ManageCityLinks],
            'centers' => [self::ViewCenters, self::CreateCenter, self::EditCenter, self::DeleteCenter],
            'streets' => [self::ViewStreets, self::CreateStreet, self::EditStreet, self::DeleteStreet],
            'users' => [
                self::ViewUsers, self::CreateUser, self::EditUser, self::ToggleUserActive,
                self::DeleteUser, self::AssignUserLocation, self::ChangeUserRole,
            ],
            'expenses' => [self::ViewExpenses, self::CreateExpense, self::EditExpense, self::DeleteExpense, self::DownloadExpenseReceipt],
            'inventory' => [
                self::ViewInventory, self::CreateInventoryItem, self::EditInventoryItem, self::DeleteInventoryItem,
                self::RecordInventoryPurchase, self::AdjustInventory, self::ImportInventory, self::ExportInventory,
            ],
            'shifts' => [self::ViewShifts, self::OpenShift, self::CloseShift, self::PrintShiftReport, self::OpenBackdatedShift],
            'months' => [self::ViewLockedMonths, self::LockMonth, self::UnlockMonth],
            'reports' => [
                self::ViewReports, self::ViewFinancialReport, self::PrintFinancialReport,
                self::ExportReportStudents, self::ExportReportEntries, self::ExportDashboardStats,
            ],
            'audit' => [self::ViewActivityLog, self::ViewStudentAudit, self::ViewEntryAudit],
        ];
    }

    /** Financial actions also need FinanceAccess::allowed(). */
    public function requiresFinance(): bool
    {
        return in_array($this, [
            self::ViewInvoices, self::CreateInvoice, self::EditInvoice, self::OpenPointOfSale, self::SaveUnpaidInvoice,
            self::CollectInvoice, self::CancelInvoice, self::PrintInvoice, self::RecordTeamAllocation,
            self::ViewExpenses, self::CreateExpense, self::EditExpense, self::DeleteExpense, self::DownloadExpenseReceipt,
            self::ViewInventory, self::CreateInventoryItem, self::EditInventoryItem, self::DeleteInventoryItem,
            self::RecordInventoryPurchase, self::AdjustInventory, self::ImportInventory, self::ExportInventory,
            self::ViewShifts, self::OpenShift, self::CloseShift, self::PrintShiftReport, self::OpenBackdatedShift,
            self::ViewFinancialReport, self::PrintFinancialReport,
        ], true);
    }

    /**
     * Whether the role has this permission when nothing is overridden. These
     * mirror the role checks the app used before permissions were editable.
     */
    public function defaultFor(int $role): bool
    {
        return in_array($role, array_map(fn (Roles $r): int => $r->value, $this->defaultRoles()), true);
    }

    /** @return list<Roles> */
    private function defaultRoles(): array
    {
        $ga = Roles::GeneralAdmin;
        $city = Roles::CityAdmin;
        $center = Roles::CenterAdmin;
        $meal = Roles::MealAdmin;
        $observer = Roles::Observer;
        $cashier = Roles::Cashier;

        return match ($this) {
            self::ViewStudents, self::ViewEntries, self::ExportStudents, self::ExportEntries,
            self::ViewStudentEducations, self::ViewReports, self::ExportReportStudents,
            self::ExportReportEntries, self::ExportDashboardStats => [$ga, $city, $center, $meal, $observer],

            self::CreateStudent, self::DeleteStudent => [$ga, $center],

            self::EditStudent, self::CreateEntry, self::EditEntry, self::DeleteEntry,
            self::AddEntryService, self::RemoveEntryService,
            self::AddStudentEducation, self::EditStudentEducation, self::DeleteStudentEducation => [$ga, $city, $center],

            self::ViewStudentQr, self::DownloadStudentQr => [$ga, $city, $center, $meal],

            self::EditService, self::ViewServicePrices, self::CreateServicePrice, self::ViewCenters => [$ga, $city],

            // Center admins sell and collect at their own center's point of sale.
            self::ViewInvoices, self::CreateInvoice, self::PrintInvoice => [$ga, $city, $center, $cashier],
            self::OpenPointOfSale, self::SaveUnpaidInvoice, self::CollectInvoice => [$ga, $center, $cashier],

            self::ViewServices, self::ViewFinancialReport, self::PrintFinancialReport => [$ga, $city, $center, $observer],

            self::ViewEducations, self::ViewCities, self::ViewStreets,
            self::ViewActivityLog, self::ViewStudentAudit, self::ViewEntryAudit => [$ga, $observer],

            // City admins see the accounts in their own city (UserResource::scopeForUser()).
            self::ViewUsers => [$ga, $city, $observer],

            self::ViewInventory, self::ExportInventory,
            self::ViewShifts, self::PrintShiftReport => [$ga, $city, $center, $observer, $cashier],

            // Expenses stay off for center admins unless granted on the permissions page.
            self::ViewExpenses, self::DownloadExpenseReceipt => [$ga, $city, $observer, $cashier],
            self::CreateExpense => [$ga, $city, $cashier],

            self::CreateInventoryItem, self::EditInventoryItem,
            self::RecordInventoryPurchase, self::AdjustInventory, self::ImportInventory => [$ga, $center],

            self::OpenShift, self::CloseShift => [$ga, $center, $cashier],

            // Entering a past day's sales is for managers, never a cashier by default.
            self::OpenBackdatedShift => [$ga, $center],

            default => [$ga],
        };
    }
}
