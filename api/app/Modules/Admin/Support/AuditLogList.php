<?php

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Models\AdminAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** The admin audit log as the panel lists it, newest first. A global table: no workspace is involved. */
final class AuditLogList
{
    /**
     * @param  array{admin_id?: string|null, action?: string|null, subject_type?: string|null, subject_id?: string|null, from?: string|null, to?: string|null}  $filters
     * @return Builder<AdminAuditLog>
     */
    public function query(array $filters): Builder
    {
        $query = AdminAuditLog::query()->with('admin');

        foreach (['admin_id', 'subject_type', 'subject_id'] as $column) {
            if (($filters[$column] ?? null) !== null) {
                $query->where($column, $filters[$column]);
            }
        }

        $action = $filters['action'] ?? null;
        if ($action !== null) {
            // `impersonation.` stands for every action of that subject.
            str_ends_with($action, '.')
                ? $query->where('action', 'like', addcslashes($action, '\\%_').'%')
                : $query->where('action', $action);
        }

        if (($filters['from'] ?? null) !== null) {
            $query->where('created_at', '>=', Carbon::parse($filters['from'], 'UTC'));
        }
        if (($filters['to'] ?? null) !== null) {
            $to = Carbon::parse($filters['to'], 'UTC');
            // A plain date means the whole of that day.
            self::isDate($filters['to']) ? $query->where('created_at', '<', $to->addDay()) : $query->where('created_at', '<=', $to);
        }

        return $query;
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) === 1;
    }
}
