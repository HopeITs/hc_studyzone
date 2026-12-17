<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Roles;
use App\Enums\UserPermission as P;

/**
 * Lays every UserPermission out as sections → modules → actions for the
 * permissions page. The five standard columns are view, create, edit, delete
 * and export; anything else is an "extra" listed under its module.
 *
 * Every permission appears exactly once (a test guards this).
 */
final class PermissionMatrix
{
    public const COLUMNS = ['view', 'create', 'edit', 'delete', 'export'];

    /** Modules a meal admin may change; their data is scoped to the meal admin's city. */
    private const MEAL_ADMIN_EDITABLE = ['students', 'entries', 'student_educations'];

    /** Modules whose actions change data for the whole system, not one city. */
    private const SENSITIVE = ['cities', 'centers', 'services', 'service_categories', 'educations', 'months', 'audit_log', 'users'];

    /**
     * @return array<string, array<string, array{columns: array<string, P>, extras: list<P>}>>
     */
    public static function sections(): array
    {
        return [
            'daily' => [
                'students' => self::module([P::ViewStudents, P::CreateStudent, P::EditStudent, P::DeleteStudent, P::ExportStudents], [P::ViewStudentQr, P::DownloadStudentQr]),
                'entries' => self::module([P::ViewEntries, P::CreateEntry, P::EditEntry, P::DeleteEntry, P::ExportEntries], [P::AddEntryService, P::RemoveEntryService]),
                'student_educations' => self::module([P::ViewStudentEducations, P::AddStudentEducation, P::EditStudentEducation, P::DeleteStudentEducation]),
            ],
            'finance' => [
                // Invoices are never deleted; cancelling one is the closest action, so it sits in the delete column.
                'invoices' => self::module(['view' => P::ViewInvoices, 'create' => P::CreateInvoice, 'edit' => P::EditInvoice, 'delete' => P::CancelInvoice], [
                    P::OpenPointOfSale, P::SaveUnpaidInvoice, P::CollectInvoice, P::PrintInvoice, P::RecordTeamAllocation,
                ]),
                'expenses' => self::module([P::ViewExpenses, P::CreateExpense, P::EditExpense, P::DeleteExpense], [P::DownloadExpenseReceipt]),
                'inventory' => self::module([P::ViewInventory, P::CreateInventoryItem, P::EditInventoryItem, P::DeleteInventoryItem, P::ExportInventory], [
                    P::RecordInventoryPurchase, P::AdjustInventory, P::ImportInventory,
                ]),
                // A shift is opened (create) and closed (edit); it is never deleted.
                'shifts' => self::module(['view' => P::ViewShifts, 'create' => P::OpenShift, 'edit' => P::CloseShift, 'export' => P::PrintShiftReport], [P::OpenBackdatedShift]),
                // The report is only read; printing it is its export.
                'financial_report' => self::module(['view' => P::ViewFinancialReport, 'export' => P::PrintFinancialReport]),
            ],
            'master' => [
                'cities' => self::module([P::ViewCities, P::CreateCity, P::EditCity, P::DeleteCity], [P::ManageCityLinks]),
                'centers' => self::module([P::ViewCenters, P::CreateCenter, P::EditCenter, P::DeleteCenter]),
                'streets' => self::module([P::ViewStreets, P::CreateStreet, P::EditStreet, P::DeleteStreet]),
                'educations' => self::module([P::ViewEducations, P::CreateEducation, P::EditEducation, P::DeleteEducation]),
                'services' => self::module([P::ViewServices, P::CreateService, P::EditService, P::DeleteService], [P::ToggleServiceActive]),
                'service_categories' => self::module([P::ViewServiceCategories, P::CreateServiceCategory, P::EditServiceCategory, P::DeleteServiceCategory]),
                'service_prices' => self::module([P::ViewServicePrices, P::CreateServicePrice, P::EditServicePrice, P::DeleteServicePrice]),
            ],
            'admin' => [
                'users' => self::module([P::ViewUsers, P::CreateUser, P::EditUser, P::DeleteUser], [P::ToggleUserActive, P::AssignUserLocation, P::ChangeUserRole]),
                'months' => self::module([P::ViewLockedMonths], [P::LockMonth, P::UnlockMonth]),
                'reports' => self::module([P::ViewReports], [P::ExportReportStudents, P::ExportReportEntries, P::ExportDashboardStats]),
                'audit_log' => self::module([P::ViewActivityLog]),
                'student_audit' => self::module([P::ViewStudentAudit]),
                'entry_audit' => self::module([P::ViewEntryAudit]),
            ],
        ];
    }

    /** @return array<string, array{columns: array<string, P>, extras: list<P>}> */
    public static function modules(): array
    {
        return array_merge(...array_values(self::sections()));
    }

    /** @return array<string, string> permission value → module key */
    public static function moduleOf(): array
    {
        return once(function (): array {
            $map = [];
            foreach (self::modules() as $key => $module) {
                foreach ([...array_values($module['columns']), ...$module['extras']] as $permission) {
                    $map[$permission->value] = $key;
                }
            }

            return $map;
        });
    }

    public static function viewOf(string $module): P
    {
        return self::modules()[$module]['columns']['view'];
    }

    /**
     * Permissions that must be on for this one to do anything. The module's
     * view permission is always among them.
     *
     * @return list<P>
     */
    public static function requires(P $permission): array
    {
        $view = self::viewOf(self::moduleOf()[$permission->value]);
        $requires = $view === $permission ? [] : [$view];

        return [...$requires, ...match ($permission) {
            P::CreateEntry => [P::ViewStudents],
            P::DownloadStudentQr => [P::ViewStudentQr],
            P::ManageCityLinks => [P::EditCity],
            P::OpenBackdatedShift => [P::OpenShift],
            default => [],
        }];
    }

    /** @return list<P> permissions that stop working when this one is off */
    public static function dependents(P $permission): array
    {
        return array_values(array_filter(P::cases(), fn (P $other): bool => in_array($permission, self::requires($other), true)));
    }

    public static function label(P $permission): string
    {
        foreach (P::catalogGroups() as $group => $permissions) {
            $index = array_search($permission, $permissions, true);
            if ($index !== false) {
                return __("general.user_permissions.catalog.{$group}.actions")[$index] ?? $permission->value;
            }
        }

        return __('general.user_permissions.'.$permission->value);
    }

    public static function isSensitive(string $module): bool
    {
        return in_array($module, self::SENSITIVE, true);
    }

    /** Actions that only read data: they never change a record. */
    public static function isReadOnly(P $permission): bool
    {
        $module = self::modules()[self::moduleOf()[$permission->value]];

        return in_array($permission, [$module['columns']['view'], $module['columns']['export'] ?? null], true)
            || in_array($permission, [
                P::ViewStudentQr, P::DownloadStudentQr, P::DownloadExpenseReceipt, P::PrintInvoice,
                P::PrintShiftReport, P::PrintFinancialReport,
                P::ExportReportStudents, P::ExportReportEntries, P::ExportDashboardStats,
            ], true);
    }

    /** Why the permission cannot apply to the role, or null when it can. */
    public static function unavailableReason(P $permission, ?int $role): ?string
    {
        $module = self::moduleOf()[$permission->value];
        $reason = match (true) {
            // Mirrors FinanceAccess::allowed(): only these roles reach finance screens.
            $permission->requiresFinance() && ! in_array($role, [Roles::GeneralAdmin(), Roles::CityAdmin(), Roles::CenterAdmin(), Roles::Cashier()], true) => 'finance_unavailable',
            // Cashiers only work the finance screens of their center; nothing else is scoped for them.
            $role === Roles::Cashier() && ! $permission->requiresFinance() => 'cashier_finance_only',
            // Observers are read-only by design.
            $role === Roles::Observer() && ! self::isReadOnly($permission) => 'observer_read_only',
            // Only city admins and observers look at accounts; center admins are data-entry volunteers.
            $module === 'users' && in_array($role, [Roles::CenterAdmin(), Roles::MealAdmin()], true) => 'users_unavailable',
            // Creating, editing and removing accounts stays with the general admin (UserResource::userCan()).
            $module === 'users' && $permission !== P::ViewUsers => 'users_admin_only',
            // Only daily work is scoped to a meal admin's city; elsewhere they may only read.
            $role === Roles::MealAdmin() && ! in_array($module, self::MEAL_ADMIN_EDITABLE, true) && ! self::isReadOnly($permission) => 'meal_admin_read_only',
            default => null,
        };

        return $reason === null ? null : __('general.user_permissions.matrix.'.$reason);
    }

    /**
     * @param  list<P>|array<string, P>  $columns  in COLUMNS order with missing ones trailing,
     *                                             or keyed by column (view first) to skip some
     */
    private static function module(array $columns, array $extras = []): array
    {
        if (array_is_list($columns)) {
            $columns = array_combine(array_slice(self::COLUMNS, 0, count($columns)), $columns);
        }

        return ['columns' => $columns, 'extras' => $extras];
    }
}
