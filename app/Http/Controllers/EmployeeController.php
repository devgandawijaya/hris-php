<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\Department;
use App\Models\Position;
use App\Models\User;
use App\Models\Role;
use App\Models\EmployeeDocument;
use App\Models\EmployeeMutation;
use App\Models\EmployeeFamily;
use App\Models\EmployeeEducation;
use App\Models\EmployeeEmploymentHistory;
use App\Models\EmployeeEmergencyContact;
use App\Models\Tenant;
use App\Services\Subscription\PlanGatingService;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected PlanGatingService $planGatingService
    ) {}

    public function index(Request $request): View
    {
        $query = Employee::with(['department', 'position', 'company']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('employee_number', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('department_id')) {
            $query->where('department_id', $request->department_id);
        }

        if ($request->filled('employment_status')) {
            $query->where('employment_status', $request->employment_status);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $employees = $query->latest('join_date')->paginate(12)->withQueryString();
        $departments = Department::all();

        return view('company.employees.index', compact('employees', 'departments'));
    }

    public function create(): View|RedirectResponse
    {
        $tenant = $this->tenantManager->getTenant();
        if (!$tenant && ($tenantId = session('active_tenant_id'))) {
            $tenant = Tenant::find($tenantId);
        }
        if ($tenant && !$this->planGatingService->canAddEmployee($tenant)) {
            $usage = $this->planGatingService->getEmployeeUsage($tenant);
            return redirect()->route('company.employees.index')->with(
                'error',
                "Batas kuota karyawan ({$usage['max']} orang) pada paket langganan Anda ({$usage['plan_name']}) telah tercapai. Harap upgrade paket untuk menambah karyawan baru."
            );
        }

        $departments = Department::with('positions')->get();
        $positions = Position::all();
        $ptkpList = array_keys(config('compliance.ptkp', []));

        return view('company.employees.create', compact('departments', 'positions', 'ptkpList'));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $this->tenantManager->getTenant();
        if (!$tenant && ($tenantId = session('active_tenant_id'))) {
            $tenant = Tenant::find($tenantId);
        }
        if ($tenant && !$this->planGatingService->canAddEmployee($tenant)) {
            return back()->withInput()->with('error', "Gagal menambah karyawan: Kuota paket langganan aktif telah mencapai batas maksimal.");
        }
        $tenantId = $this->tenantManager->getActiveTenantId() ?? $tenant?->id;
        $company = $this->tenantManager->getCompany();

        $validated = $request->validate([
            'employee_number' => 'required|string|max:50',
            'nik_ktp' => 'nullable|string|max:20',
            'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:50',
            'gender' => 'required|in:male,female',
            'birth_place' => 'nullable|string|max:100',
            'birth_date' => 'nullable|date',
            'marital_status' => 'required|in:single,married,widowed,divorced',
            'tax_ptkp_status' => 'required|string|max:10',
            'npwp' => 'nullable|string|max:30',
            'bpjs_tk_number' => 'nullable|string|max:30',
            'bpjs_kes_number' => 'nullable|string|max:30',
            'department_id' => ['nullable', \Illuminate\Validation\Rule::exists('departments', 'id')->where('tenant_id', $tenantId)],
            'position_id' => ['nullable', \Illuminate\Validation\Rule::exists('positions', 'id')->where('tenant_id', $tenantId)],
            'employment_status' => 'required|in:pkwtt,pkwt,probation,internship',
            'join_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:join_date',
            'bank_name' => 'nullable|string|max:50',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_account_holder' => 'nullable|string|max:150',
            'basic_salary' => 'required|numeric|min:0',
            'create_user_account' => 'nullable|boolean',
        ]);

        // Prevent hijacking existing Super Admin or unrelated tenant user accounts
        if ($request->boolean('create_user_account')) {
            $existingUser = User::where('email', $validated['email'])->first();
            if ($existingUser) {
                $belongsToThisTenant = $existingUser->tenants()->where('tenants.id', $tenantId)->exists();
                if ($existingUser->is_super_admin || !$belongsToThisTenant) {
                    return back()->withInput()->with('error', 'Email tersebut sudah terdaftar pada akun lain di sistem. Gunakan alamat email perusahaan yang berbeda untuk membuat akun ESS.');
                }
            }
        }

        $generatedPassword = null;
        $employee = DB::transaction(function () use ($validated, $tenantId, $company, $request, &$generatedPassword) {
            $userId = null;

            // Optionally create login account for Employee with a secure random initial password
            if ($request->boolean('create_user_account')) {
                $initialPassword = \Illuminate\Support\Str::password(16);
                $user = User::where('email', $validated['email'])->first();
                if (!$user) {
                    $user = User::create([
                        'name' => trim(($validated['first_name'] ?? '') . ' ' . ($validated['last_name'] ?? '')),
                        'phone' => $validated['phone'] ?? null,
                        'email' => $validated['email'],
                        'password' => Hash::make($initialPassword),
                        'active_tenant_id' => $tenantId,
                        'email_verified_at' => now(),
                        'is_active' => true,
                    ]);
                    $generatedPassword = $initialPassword;
                }

                $employeeRole = Role::where('slug', 'employee')->first();
                $user->tenants()->syncWithoutDetaching([$tenantId => ['is_owner' => false, 'role_id' => $employeeRole?->id]]);
                if ($employeeRole) {
                    $user->assignRole($employeeRole, $tenantId);
                }
                $userId = $user->id;
            }

            $company = $this->tenantManager->requireCompany($tenantId);
            $validated['tenant_id'] = $tenantId;
            $validated['company_id'] = $company->id;
            $validated['user_id'] = $userId;
            $validated['status'] = 'active';

            return Employee::create($validated);
        });

        try {
            app(\App\Services\Integration\WebhookService::class)->dispatch($employee->tenant_id, 'employee.created', [
                'employee_id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'full_name' => $employee->full_name,
                'email' => $employee->email,
            ]);
        } catch (\Throwable $e) {
        }

        $message = "Karyawan {$employee->full_name} ({$employee->employee_number}) berhasil didaftarkan ke sistem.";
        if ($generatedPassword !== null) {
            $message .= " Akun ESS dibuat dengan sandi awal sementara: {$generatedPassword} (harap segera sampaikan ke karyawan untuk diganti).";
        }

        return redirect()->route('company.employees.show', $employee->id)
            ->with('success', $message)
            ->with('ess_initial_password', $generatedPassword);
    }

    public function show(int $id): View
    {
        $employee = Employee::with([
            'department',
            'position',
            'reportsTo',
            'subordinates',
            'documents',
            'families',
            'educations',
            'employmentHistories',
            'emergencyContacts',
            'mutations.fromDepartment',
            'mutations.toDepartment',
            'mutations.fromPosition',
            'mutations.toPosition',
            'attendanceRecords' => fn($q) => $q->latest('date')->take(10),
            'leaveRequests.leaveType',
        ])->findOrFail($id);

        $departments = Department::all();
        $positions = Position::all();
        $allEmployees = Employee::where('tenant_id', $employee->tenant_id)->where('id', '!=', $employee->id)->get();

        return view('company.employees.show', compact('employee', 'departments', 'positions', 'allEmployees'));
    }

    public function edit(int $id): View
    {
        $employee = Employee::findOrFail($id);
        $departments = Department::all();
        $positions = Position::all();
        $ptkpList = array_keys(config('compliance.ptkp', []));

        return view('company.employees.edit', compact('employee', 'departments', 'positions', 'ptkpList'));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'employee_number' => 'required|string|max:50',
            'nik_ktp' => 'nullable|string|max:20',
            'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:50',
            'gender' => 'required|in:male,female',
            'birth_place' => 'nullable|string|max:100',
            'birth_date' => 'nullable|date',
            'marital_status' => 'required|in:single,married,widowed,divorced',
            'tax_ptkp_status' => 'required|string|max:10',
            'npwp' => 'nullable|string|max:30',
            'bpjs_tk_number' => 'nullable|string|max:30',
            'bpjs_kes_number' => 'nullable|string|max:30',
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('tenant_id', $employee->tenant_id)],
            'position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->where('tenant_id', $employee->tenant_id)],
            'employment_status' => 'required|in:pkwtt,pkwt,probation,internship',
            'join_date' => 'required|date',
            'end_date' => 'nullable|date',
            'bank_name' => 'nullable|string|max:50',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_account_holder' => 'nullable|string|max:150',
            'basic_salary' => 'required|numeric|min:0',
            'status' => 'required|in:active,suspended,resigned,terminated',
        ]);

        $oldAudit = [
            'basic_salary' => $employee->basic_salary,
            'tax_ptkp_status' => $employee->tax_ptkp_status,
            'bank_name' => $employee->bank_name,
            'bank_account_last4' => $employee->bank_account_number ? substr($employee->bank_account_number, -4) : null,
            'status' => $employee->status,
        ];

        $employee->update($validated);

        if (in_array($employee->status, ['terminated', 'resigned'], true)) {
            $this->revokeEmployeeUserAccess($employee);
        }

        try {
            app(\App\Services\Integration\WebhookService::class)->dispatch($employee->tenant_id, 'employee.updated', [
                'employee_id' => $employee->id,
                'employee_number' => $employee->employee_number,
                'status' => $employee->status,
            ]);
        } catch (\Throwable $e) {
        }

        app(\App\Services\Security\AuditService::class)->log(
            $employee->tenant_id,
            auth()->id(),
            'employee_updated',
            Employee::class,
            $employee->id,
            $oldAudit,
            [
                'basic_salary' => $employee->basic_salary,
                'tax_ptkp_status' => $employee->tax_ptkp_status,
                'bank_name' => $employee->bank_name,
                'bank_account_last4' => $employee->bank_account_number ? substr($employee->bank_account_number, -4) : null,
                'status' => $employee->status,
            ]
        );

        return redirect()->route('company.employees.show', $employee->id)
            ->with('success', 'Data profil karyawan berhasil diperbarui.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);
        $previousStatus = $employee->status;
        $employee->update(['status' => 'terminated']);
        $this->revokeEmployeeUserAccess($employee);

        app(\App\Services\Security\AuditService::class)->log(
            $employee->tenant_id,
            auth()->id(),
            'employee_terminated',
            Employee::class,
            $employee->id,
            ['status' => $previousStatus],
            ['status' => 'terminated']
        );

        return redirect()->route('company.employees.index')
            ->with('success', "Status karyawan {$employee->full_name} berhasil dinonaktifkan / terminasi.");
    }

    protected function revokeEmployeeUserAccess(Employee $employee): void
    {
        if (!$employee->user_id) {
            return;
        }

        $user = User::find($employee->user_id);
        if (!$user || $user->is_super_admin) {
            return;
        }

        $isOwner = $user->tenants()
            ->where('tenants.id', $employee->tenant_id)
            ->wherePivot('is_owner', true)
            ->exists();

        if (!$isOwner) {
            $user->tenants()->detach($employee->tenant_id);
            if ($user->tenants()->count() === 0) {
                $user->update(['is_active' => false, 'active_tenant_id' => null]);
            }
        }
    }

    public function uploadDocument(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'document_type' => 'required|in:ktp,npwp,cv,contract,degree,certificate,other',
            'title' => 'required|string|max:150',
            'file' => 'required|file|max:5120|mimes:pdf,jpg,jpeg,png',
        ]);

        $file = $request->file('file');
        $fileSize = max(1, (int) round($file->getSize() / 1024));
        $filePath = $file->store("tenants/{$employee->tenant_id}/documents", 'local');

        EmployeeDocument::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'document_type' => $validated['document_type'],
            'title' => $validated['title'],
            'file_path' => $filePath,
            'file_size_kb' => $fileSize,
        ]);

        return back()->with('success', 'Dokumen karyawan berhasil diunggah.');
    }

    public function downloadDocument(int $id, int $documentId): StreamedResponse|RedirectResponse
    {
        $employee = Employee::findOrFail($id);
        $document = EmployeeDocument::where('employee_id', $employee->id)->findOrFail($documentId);

        if (!$document->file_path || !Storage::disk('local')->exists($document->file_path)) {
            return back()->with('error', 'Berkas dokumen tidak ditemukan di penyimpanan server.');
        }

        $ext = pathinfo($document->file_path, PATHINFO_EXTENSION) ?: 'pdf';
        $safeName = \Illuminate\Support\Str::slug($document->title) . '.' . $ext;

        return Storage::disk('local')->download($document->file_path, $safeName);
    }

    public function recordMutation(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'type' => 'required|in:promotion,demotion,transfer,status_change',
            'to_department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('tenant_id', $employee->tenant_id)],
            'to_position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->where('tenant_id', $employee->tenant_id)],
            'to_salary' => 'nullable|numeric|min:0',
            'effective_date' => 'required|date',
            'notes' => 'nullable|string|max:1000',
        ]);

        $oldMutationAudit = [
            'department_id' => $employee->department_id,
            'position_id' => $employee->position_id,
            'basic_salary' => $employee->basic_salary,
        ];

        DB::transaction(function () use ($employee, $validated) {
            EmployeeMutation::create([
                'tenant_id' => $employee->tenant_id,
                'employee_id' => $employee->id,
                'type' => $validated['type'],
                'from_department_id' => $employee->department_id,
                'to_department_id' => $validated['to_department_id'] ?? $employee->department_id,
                'from_position_id' => $employee->position_id,
                'to_position_id' => $validated['to_position_id'] ?? $employee->position_id,
                'from_salary' => $employee->basic_salary,
                'to_salary' => $validated['to_salary'] ?? $employee->basic_salary,
                'effective_date' => $validated['effective_date'],
                'notes' => $validated['notes'],
                'created_by' => auth()->id(),
            ]);

            // Update current employee state
            $employee->update([
                'department_id' => $validated['to_department_id'] ?? $employee->department_id,
                'position_id' => $validated['to_position_id'] ?? $employee->position_id,
                'basic_salary' => $validated['to_salary'] ?? $employee->basic_salary,
            ]);
        });

        app(\App\Services\Security\AuditService::class)->log(
            $employee->tenant_id,
            auth()->id(),
            'employee_mutated',
            Employee::class,
            $employee->id,
            $oldMutationAudit,
            [
                'type' => $validated['type'],
                'department_id' => $employee->department_id,
                'position_id' => $employee->position_id,
                'basic_salary' => $employee->basic_salary,
            ]
        );

        return back()->with('success', 'Mutasi / Promosi karier karyawan berhasil dicatat dan diterapkan.');
    }

    // --- PHASE 10: EXTENDED PROFILE METHODS ---

    public function addFamilyMember(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'relationship' => 'required|in:spouse,child,parent,sibling',
            'gender' => 'required|in:male,female',
            'birth_date' => 'nullable|date',
            'nik' => 'nullable|string|max:30',
            'education_level' => 'nullable|string|max:50',
            'is_bpjs_covered' => 'nullable|boolean',
            'is_tax_dependent' => 'nullable|boolean',
            'contact_number' => 'nullable|string|max:50',
        ]);

        $validated['tenant_id'] = $employee->tenant_id;
        $validated['employee_id'] = $employee->id;
        $validated['is_bpjs_covered'] = $request->boolean('is_bpjs_covered');
        $validated['is_tax_dependent'] = $request->boolean('is_tax_dependent');

        EmployeeFamily::create($validated);

        return back()->with('success', 'Data anggota keluarga berhasil ditambahkan.');
    }

    public function deleteFamilyMember(int $id, int $familyId): RedirectResponse
    {
        $family = EmployeeFamily::where('employee_id', $id)->findOrFail($familyId);
        $family->delete();

        return back()->with('success', 'Data anggota keluarga berhasil dihapus.');
    }

    public function addEducation(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'degree_level' => 'required|string|max:50',
            'institution_name' => 'required|string|max:150',
            'major' => 'nullable|string|max:150',
            'graduation_year' => 'required|integer|min:1970|max:2050',
            'gpa' => 'nullable|numeric|between:0,4.00',
            'certificate_number' => 'nullable|string|max:100',
        ]);

        $validated['tenant_id'] = $employee->tenant_id;
        $validated['employee_id'] = $employee->id;

        EmployeeEducation::create($validated);

        return back()->with('success', 'Riwayat pendidikan berhasil ditambahkan.');
    }

    public function deleteEducation(int $id, int $eduId): RedirectResponse
    {
        $edu = EmployeeEducation::where('employee_id', $id)->findOrFail($eduId);
        $edu->delete();

        return back()->with('success', 'Riwayat pendidikan berhasil dihapus.');
    }

    public function addEmploymentHistory(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'company_name' => 'required|string|max:150',
            'position_title' => 'required|string|max:150',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'last_salary' => 'nullable|numeric|min:0',
            'leaving_reason' => 'nullable|string',
        ]);

        $validated['tenant_id'] = $employee->tenant_id;
        $validated['employee_id'] = $employee->id;

        EmployeeEmploymentHistory::create($validated);

        return back()->with('success', 'Pengalaman kerja terdahulu berhasil ditambahkan.');
    }

    public function deleteEmploymentHistory(int $id, int $historyId): RedirectResponse
    {
        $hist = EmployeeEmploymentHistory::where('employee_id', $id)->findOrFail($historyId);
        $hist->delete();

        return back()->with('success', 'Riwayat pengalaman kerja berhasil dihapus.');
    }

    public function addEmergencyContact(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'contact_name' => 'required|string|max:150',
            'relationship' => 'required|string|max:50',
            'phone' => 'required|string|max:50',
            'address' => 'nullable|string',
            'is_primary' => 'nullable|boolean',
        ]);

        $validated['tenant_id'] = $employee->tenant_id;
        $validated['employee_id'] = $employee->id;
        $validated['is_primary'] = $request->boolean('is_primary', true);

        EmployeeEmergencyContact::create($validated);

        return back()->with('success', 'Kontak darurat berhasil ditambahkan.');
    }

    public function deleteEmergencyContact(int $id, int $contactId): RedirectResponse
    {
        $contact = EmployeeEmergencyContact::where('employee_id', $id)->findOrFail($contactId);
        $contact->delete();

        return back()->with('success', 'Kontak darurat berhasil dihapus.');
    }

    public function assignSupervisor(Request $request, int $id): RedirectResponse
    {
        $employee = Employee::findOrFail($id);
        $tenantId = $this->tenantManager->getActiveTenantId();

        $validated = $request->validate([
            'reports_to_id' => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::exists('employees', 'id')->where('tenant_id', $tenantId),
            ],
        ]);

        $supervisorId = $validated['reports_to_id'] ?? null;

        if ($supervisorId !== null) {
            if ((int) $supervisorId === $employee->id) {
                return back()->with('error', 'Karyawan tidak dapat ditetapkan sebagai atasan bagi dirinya sendiri.');
            }

            // Prevent circular reporting hierarchy (A -> B -> A)
            $cursor = Employee::find($supervisorId);
            $hops = 0;
            while ($cursor && $hops < 50) {
                if ($cursor->id === $employee->id) {
                    return back()->with('error', 'Penetapan atasan ditolak karena karyawan yang dipilih berada di bawah jalur pelaporan karyawan ini.');
                }
                $cursor = $cursor->reports_to_id ? Employee::find($cursor->reports_to_id) : null;
                $hops++;
            }
        }

        $employee->update([
            'reports_to_id' => $supervisorId,
        ]);

        return back()->with('success', 'Atasan langsung (Supervisor) berhasil diperbarui.');
    }
}

