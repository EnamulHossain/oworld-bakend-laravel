<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\{BulkUpload, BulkUploadSheet};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule, ValidationException};
use Throwable;

class AdminBulkUploadController extends Controller
{
    public function index(Request $request)
    {
        $schemas = [];
        foreach (BulkUpload::schemas() as $type => $schema) {
            if ($this->canUpload($request, $type)) $schemas[] = ['type' => $type, ...$schema];
        }
        return response()->json(['types' => $schemas, 'max_rows' => BulkUploadSheet::MAX_ROWS, 'max_file_mb' => 5]);
    }

    public function template(Request $request)
    {
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(BulkUpload::schemas()))]]);
        abort_unless($this->canUpload($request, $data['type']), 403, 'Your staff role does not allow this upload type.');
        return response()->download(resource_path('bulk-upload/'.$data['type'].'.xlsx'), $data['type'].'-upload-template.xlsx');
    }

    public function store(Request $request, BulkUploadSheet $reader, BulkUpload $importer)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(BulkUpload::schemas()))],
            'file' => ['required', 'file', 'max:5120', 'extensions:xlsx,csv'],
        ]);
        abort_unless($this->canUpload($request, $data['type']), 403, 'Your staff role does not allow this upload type.');
        $rows = $reader->read($request->file('file'), BulkUpload::schemas()[$data['type']]['columns']);
        $results = [];
        foreach ($rows as $row) {
            // Imports also synchronize filters across existing stores. Give each
            // row its own bounded budget instead of sharing PHP's 30s default.
            set_time_limit(300);
            $label = $row['data']['name'] ?? $row['data']['organization_name'] ?? '';
            try {
                $result = DB::transaction(fn () => $importer->create($data['type'], $row['data'], $request));
            } catch (ValidationException $exception) {
                $result = ['status' => 'failed', 'message' => implode(' ', array_merge(...array_values($exception->errors()))), 'errors' => $exception->errors()];
            } catch (Throwable $exception) {
                report($exception);
                $result = ['status' => 'failed', 'message' => 'Could not save this row. No changes were saved for this row. Check for duplicate values or contact an administrator.'];
            }
            $results[] = ['row' => $row['row'], 'name' => $label, ...$result];
        }
        return response()->json([
            'success' => true, 'type' => $data['type'],
            'summary' => [
                'total' => count($results),
                'created' => count(array_filter($results, fn ($r) => $r['status'] === 'created')),
                'skipped' => count(array_filter($results, fn ($r) => $r['status'] === 'skipped')),
                'failed' => count(array_filter($results, fn ($r) => $r['status'] === 'failed')),
            ],
            'results' => $results,
        ]);
    }

    private function canUpload(Request $request, string $type): bool
    {
        $user = $request->user();
        if ($user->role === 'superAdmin') return true;
        $custom = $user->roles->filter(fn ($role) => !in_array($role->name, RoleManagementController::BUILTIN, true));
        if ($custom->isEmpty()) return true;
        $permissions = $custom->flatMap(fn ($role) => $role->permissions->pluck('name'));
        $section = BulkUpload::schemas()[$type]['section'];
        return $permissions->contains("staff.$section.manage")
            && ($type !== 'organization' || $permissions->contains('staff.store-onboardings.manage'));
    }
}
