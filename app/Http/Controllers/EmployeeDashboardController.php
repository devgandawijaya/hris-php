<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\Employee;
use App\Models\AttendanceRecord;
use App\Models\AttendanceCorrection;
use App\Models\CompanyAsset;
use App\Models\EmploymentContract;
use App\Models\KpiGoal;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OnboardingOffboardingChecklist;
use App\Models\OvertimeRequest;
use App\Models\Payroll;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\Reimbursement;
use App\Models\TrainingEnrollment;
use App\Models\CompanyAnnouncement;
use App\Models\EmployeeWarning;
use App\Models\EmployeeGrievance;
use App\Models\HrHelpdeskTicket;
use App\Models\EmployeeMutation;
use App\Models\EmployeeLoan;
use App\Models\EmployeeSurvey;
use App\Models\EmployeeRecognition;
use App\Models\CompanyEvent;
use App\Models\PerformanceFeedback360;
use App\Models\PerformanceImprovementPlan;
use App\Models\EmployeeFamily;
use App\Models\EmployeeEducation;
use App\Models\EmployeeEmploymentHistory;
use App\Models\EmployeeEmergencyContact;
use App\Models\BusinessTripOrder;
use App\Models\TaxForm1721A1Record;
use App\Models\WorkExperienceLetter;
use App\Models\TrainingCertificate;
use App\Models\FwaSchedule;
use App\Services\Travel\BusinessTripService;
use App\Services\Contract\DigitalContractService;
use App\Services\Attendance\FwaService;
use App\Services\Talent\Appraisal360Service;
use App\Services\Attendance\QrAttendanceService;
use App\Services\Finance\EmployeeLoanService;
use App\Services\Engagement\SurveyAndRecognitionService;
use App\Services\Reimbursement\ReimbursementService;
use App\Services\Talent\PerformanceService;
use App\Services\Talent\SkillMatrixService;
use App\Services\EmployeeRelations\GrievanceService;
use App\Services\EmployeeRelations\EngagementService;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;

class EmployeeDashboardController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected ReimbursementService $reimbursementService,
        protected PerformanceService $performanceService,
        protected GrievanceService $grievanceService,
        protected EngagementService $engagementService,
        protected EmployeeLoanService $loanService,
        protected SurveyAndRecognitionService $surveyService,
        protected SkillMatrixService $skillMatrixService,
        protected Appraisal360Service $appraisalService,
        protected QrAttendanceService $qrAttendanceService,
        protected BusinessTripService $travelService,
        protected DigitalContractService $digitalContractService,
        protected FwaService $fwaService
    ) {}

    public function index(): View
    {
        $user = Auth::user();
        $employee = Employee::with(['department', 'position'])->where('user_id', $user->id)->first();

        $today = now()->toDateString();
        $todayRecord = null;
        $attendanceHistory = collect();
        $leaveRequests = collect();
        $overtimeRequests = collect();
        $corrections = collect();
        $leaveTypes = LeaveType::all();
        $recentPayrolls = collect();
        $reimbursements = collect();
        $contracts = collect();
        $kpiGoals = collect();
        $performanceReviews = collect();
        $assignedAssets = collect();
        $myChecklists = collect();
        $myTrainings = collect();
        $activeCycles = collect();

        if ($employee) {
            $todayRecord = AttendanceRecord::where('employee_id', $employee->id)
                ->where('date', $today)
                ->first();

            $attendanceHistory = AttendanceRecord::where('employee_id', $employee->id)
                ->latest('date')
                ->take(7)
                ->get();

            $leaveRequests = LeaveRequest::with('leaveType')
                ->where('employee_id', $employee->id)
                ->latest()
                ->take(5)
                ->get();

            $overtimeRequests = OvertimeRequest::where('employee_id', $employee->id)
                ->latest('date')
                ->take(5)
                ->get();

            $corrections = AttendanceCorrection::where('employee_id', $employee->id)
                ->latest('date')
                ->take(5)
                ->get();

            $recentPayrolls = Payroll::with('payrollPeriod')
                ->where('employee_id', $employee->id)
                ->latest()
                ->take(6)
                ->get();

            $reimbursements = Reimbursement::where('employee_id', $employee->id)
                ->latest('expense_date')
                ->take(10)
                ->get();

            $contracts = EmploymentContract::where('employee_id', $employee->id)
                ->latest('start_date')
                ->take(10)
                ->get();

            $kpiGoals = KpiGoal::where('employee_id', $employee->id)->latest()->take(15)->get();
            $performanceReviews = PerformanceReview::with('performanceCycle')->where('employee_id', $employee->id)->latest()->take(10)->get();
            $assignedAssets = CompanyAsset::where('assigned_employee_id', $employee->id)->latest()->take(15)->get();
            $myChecklists = OnboardingOffboardingChecklist::where('employee_id', $employee->id)->latest()->take(15)->get();
            $myTrainings = TrainingEnrollment::with('trainingCourse')->where('employee_id', $employee->id)->latest()->take(10)->get();
            $activeCycles = PerformanceCycle::where('tenant_id', $employee->tenant_id)->where('status', 'active')->take(10)->get();

            // Phase 6: Relations & Engagement data
            $myWarnings = EmployeeWarning::where('employee_id', $employee->id)->latest('issued_date')->take(10)->get();
            $myGrievances = EmployeeGrievance::where('employee_id', $employee->id)->latest()->take(10)->get();
            $myHelpdeskTickets = HrHelpdeskTicket::where('employee_id', $employee->id)->latest()->take(10)->get();
            $myMutations = EmployeeMutation::with(['fromDepartment', 'toDepartment', 'fromPosition', 'toPosition'])
                ->where('employee_id', $employee->id)
                ->latest('effective_date')
                ->take(10)
                ->get();

            // Phase 8: Financial Well-being & Engagement
            $myLoans = EmployeeLoan::with('installments')->where('employee_id', $employee->id)->latest()->take(10)->get();
            $activeSurveys = EmployeeSurvey::where('tenant_id', $employee->tenant_id)->where('status', 'active')->where('end_date', '>=', now()->toDateString())->take(10)->get();
            $myRecognitions = EmployeeRecognition::with('sender')->where('employee_id', $employee->id)->latest()->take(10)->get();
            $upcomingEvents = CompanyEvent::where('tenant_id', $employee->tenant_id)
                ->where(function ($q) use ($employee) {
                    $q->whereNull('target_department_id')
                      ->orWhere('target_department_id', $employee->department_id);
                })
                ->where('start_time', '>=', now()->subHours(12))
                ->orderBy('start_time')
                ->take(5)
                ->get();

            $announcements = CompanyAnnouncement::where('tenant_id', $employee->tenant_id)
                ->where(function ($q) use ($employee) {
                    $q->whereNull('target_department_id')
                      ->orWhere('target_department_id', $employee->department_id);
                })
                ->where('published_at', '<=', now()->toDateString())
                ->orderBy('is_pinned', 'desc')
                ->latest('published_at')
                ->take(5)
                ->get();

            // Phase 9: Competency and Skill Gap Analysis
            $mySkillAnalysis = $this->skillMatrixService->calculateEmployeeSkillGap($employee);

            // Phase 10: 360 Feedback, PIP, and Extended Profile
            $pending360Requests = PerformanceFeedback360::with('subjectEmployee.position')
                ->where('reviewer_employee_id', $employee->id)
                ->where('status', 'pending')
                ->take(10)
                ->get();
            $myCompletedFeedbacks = PerformanceFeedback360::where('subject_employee_id', $employee->id)
                ->where('status', 'completed')
                ->latest()
                ->take(10)
                ->get();
            $myActivePip = PerformanceImprovementPlan::with('supervisor')
                ->where('employee_id', $employee->id)
                ->where('status', 'in_progress')
                ->first();
            $myFamilies = EmployeeFamily::where('employee_id', $employee->id)->get();
            $myEducations = EmployeeEducation::where('employee_id', $employee->id)->get();
            $myEmploymentHistories = EmployeeEmploymentHistory::where('employee_id', $employee->id)->get();
            $myEmergencyContacts = EmployeeEmergencyContact::where('employee_id', $employee->id)->get();

            // Phase 11: Business Trips (SPPD), Form 1721-A1 Bukti Potong & Paklaring
            $myBusinessTrips = BusinessTripOrder::with(['advances', 'expenses', 'settlement'])
                ->where('employee_id', $employee->id)
                ->latest()
                ->take(10)
                ->get();
            $myTaxForms1721A1 = TaxForm1721A1Record::where('employee_id', $employee->id)
                ->latest('tax_year')
                ->take(10)
                ->get();
            $myPaklaring = WorkExperienceLetter::where('employee_id', $employee->id)->first();

            // Phase 12: Certificates & FWA Schedules
            $myCertificates = TrainingCertificate::whereHas('enrollment', fn($q) => $q->where('employee_id', $employee->id))->latest()->take(10)->get();
            $myFwaSchedules = FwaSchedule::where('employee_id', $employee->id)->latest('date')->take(10)->get();
        } else {
            $myWarnings = collect();
            $myGrievances = collect();
            $myHelpdeskTickets = collect();
            $myMutations = collect();
            $myLoans = collect();
            $activeSurveys = collect();
            $myRecognitions = collect();
            $upcomingEvents = collect();
            $announcements = collect();
            $mySkillAnalysis = [
                'has_requirements' => false,
                'overall_match_percentage' => 0,
                'total_requirements' => 0,
                'met_requirements' => 0,
                'skills' => [],
                'recommended_trainings' => collect(),
            ];
            $pending360Requests = collect();
            $myCompletedFeedbacks = collect();
            $myActivePip = null;
            $myFamilies = collect();
            $myEducations = collect();
            $myEmploymentHistories = collect();
            $myEmergencyContacts = collect();
            $myBusinessTrips = collect();
            $myTaxForms1721A1 = collect();
            $myPaklaring = null;
            $myCertificates = collect();
            $myFwaSchedules = collect();
        }

        return view('employee.dashboard', compact(
            'user',
            'employee',
            'todayRecord',
            'attendanceHistory',
            'leaveRequests',
            'overtimeRequests',
            'corrections',
            'leaveTypes',
            'recentPayrolls',
            'reimbursements',
            'contracts',
            'kpiGoals',
            'performanceReviews',
            'assignedAssets',
            'myChecklists',
            'myTrainings',
            'activeCycles',
            'myWarnings',
            'myGrievances',
            'myHelpdeskTickets',
            'myMutations',
            'myLoans',
            'activeSurveys',
            'myRecognitions',
            'upcomingEvents',
            'announcements',
            'mySkillAnalysis',
            'pending360Requests',
            'myCompletedFeedbacks',
            'myActivePip',
            'myFamilies',
            'myEducations',
            'myEmploymentHistories',
            'myEmergencyContacts',
            'myBusinessTrips',
            'myTaxForms1721A1',
            'myPaklaring',
            'myCertificates',
            'myFwaSchedules'
        ));
    }

    public function clock(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum tertaut dengan akun pengguna ini.');
        }

        if ($employee->status !== 'active') {
            return back()->with('error', 'Presensi tidak dapat dicatat karena status kepegawaian Anda saat ini tidak aktif.');
        }

        $coords = $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);

        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($employee, $coords) {
            $today = now()->toDateString();
            $record = AttendanceRecord::where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('date', $today)
                ->lockForUpdate()
                ->first();

            $currentTime = now()->toTimeString();

            if ($record && $record->clock_in && $record->clock_out) {
                return [
                    'type' => 'warning',
                    'message' => 'Presensi masuk dan pulang Anda hari ini sudah lengkap tercatat.',
                ];
            }

            if (!$record || empty($record->clock_in)) {
                $record = $record ?? new AttendanceRecord([
                    'tenant_id' => $employee->tenant_id,
                    'employee_id' => $employee->id,
                    'date' => $today,
                ]);

                $record->clock_in = $currentTime;
                $record->clock_in_latitude = $coords['latitude'] ?? null;
                $record->clock_in_longitude = $coords['longitude'] ?? null;

                $shiftStart = '08:30:00';
                if ($currentTime > '08:45:00') {
                    $record->status = 'late';
                    $record->late_minutes = (int) round((strtotime($currentTime) - strtotime($shiftStart)) / 60);
                } else {
                    $record->status = 'present';
                    $record->late_minutes = 0;
                }

                $record->save();

                return [
                    'type' => 'success',
                    'message' => "Presensi masuk berhasil dicatat pada pukul {$currentTime}.",
                ];
            }

            // Clock Out with overnight shift handling
            $start = strtotime($record->clock_in);
            $end = strtotime($currentTime);
            if ($end < $start) {
                $end += 86400;
            }
            $diffHours = round(($end - $start) / 3600, 2);

            $record->clock_out = $currentTime;
            $record->clock_out_latitude = $coords['latitude'] ?? null;
            $record->clock_out_longitude = $coords['longitude'] ?? null;
            $record->work_hours = max(0, $diffHours);
            $record->save();

            return [
                'type' => 'success',
                'message' => "Presensi pulang berhasil dicatat pada pukul {$currentTime}. Total jam kerja efektif: {$diffHours} jam.",
            ];
        });

        return back()->with($result['type'], $result['message']);
    }

    public function submitLeave(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum ditemukan.');
        }

        $validated = $request->validate([
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('tenant_id', $employee->tenant_id)],
            'start_date' => 'required|date|after_or_equal:today',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'required|string|max:1000',
        ]);

        $start = strtotime($validated['start_date']);
        $end = strtotime($validated['end_date']);
        $days = (int) round(($end - $start) / (60 * 60 * 24)) + 1;

        LeaveRequest::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'leave_type_id' => $validated['leave_type_id'],
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'total_days' => $days,
            'reason' => $validated['reason'],
            'status' => 'pending',
        ]);

        return back()->with('success', "Pengajuan cuti selama {$days} hari berhasil diajukan dan sedang menunggu persetujuan atasan.");
    }

    public function submitCorrection(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'corrected_clock_in' => 'nullable|date_format:H:i',
            'corrected_clock_out' => 'nullable|date_format:H:i',
            'reason' => 'required|string|max:500',
        ]);

        AttendanceCorrection::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'date' => $validated['date'],
            'corrected_clock_in' => $validated['corrected_clock_in'],
            'corrected_clock_out' => $validated['corrected_clock_out'],
            'reason' => $validated['reason'],
            'status' => 'pending',
        ]);

        return back()->with('success', 'Permohonan koreksi presensi berhasil dikirim ke bagian HR.');
    }

    public function submitOvertime(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'date' => 'required|date',
            'hours' => 'required|numeric|min:0.5|max:12',
            'is_holiday' => 'nullable|boolean',
            'reason' => 'required|string|max:500',
        ]);

        $ot = OvertimeRequest::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'date' => $validated['date'],
            'hours' => $validated['hours'],
            'is_holiday' => $request->boolean('is_holiday'),
            'reason' => $validated['reason'],
            'status' => 'pending',
            'calculated_pay' => 0.00,
        ]);

        try {
            app(\App\Services\Workflow\WorkflowEngineService::class)->initiateApproval($ot, 'overtime');
        } catch (\Throwable $e) {
        }

        return back()->with('success', 'Surat Perintah Lembur (SPL) berhasil diajukan ke atasan.');
    }

    public function submitReimbursement(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'category' => 'required|in:medical,transport,meal,business_trip,operational,other',
            'title' => 'required|string|max:255',
            'amount' => 'required|numeric|min:1000',
            'expense_date' => 'required|date|before_or_equal:today',
            'description' => 'nullable|string|max:1000',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $claim = $this->reimbursementService->submitClaim(
            $employee,
            $validated['category'],
            $validated['title'],
            (float) $validated['amount'],
            $validated['expense_date'],
            $validated['description'] ?? null,
            $request->file('receipt')
        );

        try {
            app(\App\Services\Workflow\WorkflowEngineService::class)->initiateApproval($claim, 'reimbursement');
        } catch (\Throwable $e) {
        }

        return back()->with('success', 'Pengajuan reimbursement berhasil dikirim dan menunggu persetujuan.');
    }

    public function submitSelfAppraisal(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'performance_cycle_id' => 'required|exists:performance_cycles,id',
            'self_rating' => 'required|numeric|min:0|max:100',
            'self_feedback' => 'required|string|max:2000',
        ]);

        $cycle = PerformanceCycle::where('tenant_id', $employee->tenant_id)->findOrFail($validated['performance_cycle_id']);

        $this->performanceService->submitSelfReview(
            $cycle,
            $employee,
            (float) $validated['self_rating'],
            $validated['self_feedback']
        );

        return back()->with('success', 'Evaluasi mandiri (Self-Appraisal) berhasil dikirim.');
    }

    public function updateKpiProgress(Request $request, KpiGoal $goal): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee || $goal->employee_id !== $employee->id) {
            return back()->with('error', 'Akses ditolak.');
        }

        $validated = $request->validate([
            'current_value' => 'required|numeric|min:0',
        ]);

        $this->performanceService->updateGoalProgress($goal, (float) $validated['current_value']);

        return back()->with('success', 'Pencapaian KPI Anda berhasil diperbarui.');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        $validated = $request->validate([
            'phone' => 'nullable|string|max:50',
            'birth_place' => 'nullable|string|max:100',
            'birth_date' => 'nullable|date',
            'marital_status' => 'nullable|in:single,married,widowed,divorced',
            'bank_name' => 'nullable|string|max:50',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_account_holder' => 'nullable|string|max:150',
        ]);

        $sensitiveRequested = [];

        if ($employee) {
            // Only non-payroll personal contact fields may be updated directly by employee
            $safeUpdates = array_intersect_key($validated, array_flip(['phone', 'birth_place', 'birth_date']));
            if (!empty($safeUpdates)) {
                $employee->update($safeUpdates);
            }

            // Route payroll/tax-sensitive fields (bank details & marital status) through HR approval ticket
            $sensitiveFields = ['marital_status', 'bank_name', 'bank_account_number', 'bank_account_holder'];
            foreach ($sensitiveFields as $field) {
                if (array_key_exists($field, $validated) && $validated[$field] !== null && $validated[$field] !== '' && (string) $validated[$field] !== (string) $employee->$field) {
                    $sensitiveRequested[$field] = $validated[$field];
                }
            }

            if (!empty($sensitiveRequested)) {
                HrHelpdeskTicket::create([
                    'tenant_id' => $employee->tenant_id,
                    'employee_id' => $employee->id,
                    'ticket_number' => 'CHG-' . date('Ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(5)),
                    'category' => 'data_update',
                    'subject' => 'Permohonan Perubahan Data Rekening / Status Pernikahan (ESS)',
                    'description' => 'Karyawan mengajukan perubahan data sensitif yang memerlukan verifikasi HR/Payroll: ' . json_encode($sensitiveRequested, JSON_UNESCAPED_UNICODE),
                    'priority' => 'high',
                    'status' => 'open',
                ]);
            }
        }

        if (!empty($validated['phone'])) {
            $user->update(['phone' => $validated['phone']]);
        }

        if (!empty($sensitiveRequested)) {
            return back()->with('success', 'Data kontak profil berhasil diperbarui. Perubahan data rekening bank dan/atau status pernikahan telah dikirim sebagai permohonan verifikasi ke tim HR.');
        }

        return back()->with('success', 'Data profil mandiri Anda berhasil diperbarui.');
    }

    public function submitGrievance(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'category' => 'required|in:workplace_conflict,harassment,compensation,facility,unfair_treatment,other',
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:3000',
            'is_anonymous' => 'nullable|boolean',
        ]);

        $this->grievanceService->submitGrievance($employee, $validated);

        return back()->with('success', 'Laporan keluhan / aspirasi Anda telah terkirim secara aman ke manajemen HR.');
    }

    public function submitHelpdeskTicket(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'category' => 'required|in:work_certificate,bank_reference,data_correction,bpjs_inquiry,general',
            'subject' => 'required|string|max:255',
            'description' => 'required|string|max:2000',
        ]);

        $ticket = $this->engagementService->createTicket($employee, $validated);

        return back()->with('success', "Tiket layanan HR {$ticket->ticket_number} berhasil dibuat. Tim HR akan segera memproses permohonan Anda.");
    }

    public function applyLoan(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'loan_type' => 'required|in:emergency,salary_advance,education,housing,other',
            'amount' => 'required|numeric|min:100000',
            'term_months' => 'required|integer|min:1|max:24',
            'reason' => 'required|string|max:1000',
        ]);

        $loan = $this->loanService->applyLoan($employee, $validated);

        return back()->with('success', "Pengajuan pinjaman/kasbon {$loan->loan_number} berhasil dikirim ke HR/Finance.");
    }

    public function submitSurvey(Request $request, EmployeeSurvey $survey): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();

        $validated = $request->validate([
            'enps_score' => 'nullable|integer|min:0|max:10',
            'satisfaction_rating' => 'nullable|integer|min:1|max:5',
            'feedback' => 'nullable|string|max:2000',
        ]);

        $this->surveyService->submitSurveyResponse($survey, $employee, $validated);

        return back()->with('success', 'Terima kasih! Tanggapan survei Anda telah berhasil tersimpan secara aman.');
    }

    // --- PHASE 10: 360 FEEDBACK, QR CLOCK, EXTENDED ESS PROFILE ---

    public function submit360Feedback(Request $request, PerformanceFeedback360 $feedback): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        if ((int) $feedback->reviewer_employee_id !== (int) $employee->id) {
            abort(403, 'Anda tidak berwenang mengisi penilaian 360 derajat milik karyawan lain.');
        }

        $validated = $request->validate([
            'core_values_score' => 'required|integer|min:1|max:5',
            'leadership_score' => 'required|integer|min:1|max:5',
            'collaboration_score' => 'required|integer|min:1|max:5',
            'execution_score' => 'required|integer|min:1|max:5',
            'strengths' => 'nullable|string|max:1000',
            'areas_for_improvement' => 'nullable|string|max:1000',
        ]);

        $this->appraisalService->submitFeedback($feedback, $validated);

        return back()->with('success', 'Penilaian umpan balik 360 derajat berhasil diserahkan.');
    }

    public function clockWithQr(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan tidak ditemukan.');
        }

        $validated = $request->validate([
            'qr_code' => 'required|string',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $result = $this->qrAttendanceService->recordQrAttendance(
            $employee,
            $validated['qr_code'],
            (float) $validated['latitude'],
            (float) $validated['longitude']
        );

        if (!$result['success']) {
            return back()->with('error', $result['message']);
        }

        return back()->with('success', $result['message']);
    }

    public function addEssFamily(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum terhubung dengan akun Anda.');
        }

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

        $requestedBpjs = $request->boolean('is_bpjs_covered');
        $requestedTax = $request->boolean('is_tax_dependent');

        $validated['tenant_id'] = $employee->tenant_id;
        $validated['employee_id'] = $employee->id;
        // Payroll/BPJS/PTKP coverage flags require HR verification before taking effect
        $validated['is_bpjs_covered'] = false;
        $validated['is_tax_dependent'] = false;

        $family = EmployeeFamily::create($validated);

        if ($requestedBpjs || $requestedTax) {
            HrHelpdeskTicket::create([
                'tenant_id' => $employee->tenant_id,
                'employee_id' => $employee->id,
                'ticket_number' => 'FAM-' . date('Ymd') . '-' . strtoupper(\Illuminate\Support\Str::random(5)),
                'category' => 'data_update',
                'subject' => 'Verifikasi Tanggungan BPJS / PTKP Anggota Keluarga',
                'description' => "Permohonan verifikasi kepesertaan BPJS (" . ($requestedBpjs ? 'Ya' : 'Tidak') . ") dan tanggungan PTKP (" . ($requestedTax ? 'Ya' : 'Tidak') . ") untuk anggota keluarga: {$family->name} ({$family->relationship}).",
                'priority' => 'normal',
                'status' => 'open',
            ]);

            return back()->with('success', 'Data anggota keluarga berhasil ditambahkan. Permohonan kepesertaan BPJS/PTKP telah diteruskan ke tim HR untuk diverifikasi.');
        }

        return back()->with('success', 'Data anggota keluarga berhasil ditambahkan ke profil Anda.');
    }

    public function addEssEducation(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum terhubung dengan akun Anda.');
        }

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

        return back()->with('success', 'Riwayat pendidikan berhasil diperbarui.');
    }

    public function addEssEmploymentHistory(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum terhubung dengan akun Anda.');
        }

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

        return back()->with('success', 'Pengalaman kerja sebelumnya berhasil ditambahkan.');
    }

    public function addEssEmergencyContact(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum terhubung dengan akun Anda.');
        }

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

        return back()->with('success', 'Kontak darurat berhasil disimpan.');
    }

    public function submitEssBusinessTrip(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum terhubung dengan akun Anda.');
        }

        $validated = $request->validate([
            'purpose' => ['required', 'string', 'max:255'],
            'origin_city' => ['required', 'string', 'max:100'],
            'destination_city' => ['required', 'string', 'max:100'],
            'departure_date' => ['required', 'date'],
            'return_date' => ['required', 'date', 'after_or_equal:departure_date'],
            'transport_type' => ['required', 'string'],
            'lodging_needed' => ['boolean'],
            'advance_requested' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $order = $this->travelService->createTripOrder($employee, $validated);

        return back()->with('success', "Permohonan perjalanan dinas (SPPD) {$order->sppd_number} berhasil diajukan.");
    }

    public function addEssBusinessTripExpense(Request $request, BusinessTripOrder $order): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->firstOrFail();

        if ($order->employee_id !== $employee->id) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $validated = $request->validate([
            'expense_category' => ['required', 'string'],
            'amount' => ['required', 'numeric', 'min:1'],
            'expense_date' => ['required', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        $this->travelService->addExpense($order, $validated);

        return back()->with('success', 'Pengeluaran dinas berhasil dicatat.');
    }

    public function viewEssForm1721A1(TaxForm1721A1Record $record): View
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->firstOrFail();

        if ($record->employee_id !== $employee->id) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $record->load(['company', 'employee.department', 'employee.position']);
        return view('company.taxes.form1721a1', compact('record'));
    }

    public function viewEssPaklaring(WorkExperienceLetter $letter): View
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->firstOrFail();

        if ($letter->employee_id !== $employee->id) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $letter->load(['company', 'employee.department', 'employee.position']);
        return view('company.clearance.paklaring', compact('letter'));
    }

    public function signEssContract(Request $request, EmploymentContract $contract): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->firstOrFail();

        if ($contract->employee_id !== $employee->id) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $validated = $request->validate([
            'signature_data' => ['required', 'string'],
        ]);

        $this->digitalContractService->signByEmployee($contract, $validated['signature_data'], $request->ip());

        return back()->with('success', 'Perjanjian kerja berhasil Anda tandatangani secara digital dengan segel hash UU ITE.');
    }

    public function viewEssCertificate(TrainingCertificate $certificate): View
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->firstOrFail();

        if ($certificate->enrollment->employee_id !== $employee->id) {
            abort(403, 'Akses tidak diizinkan.');
        }

        $certificate->load('enrollment.employee.department');
        $company = $employee->company ?? \App\Models\Company::where('tenant_id', $employee->tenant_id)->first();
        abort_if(!$company, 404, 'Data profil perusahaan tidak ditemukan.');
        return view('company.training.certificate', compact('company', 'certificate'));
    }

    public function requestEssFwa(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $employee = Employee::where('user_id', $user->id)->first();
        if (!$employee) {
            return back()->with('error', 'Profil karyawan belum terhubung dengan akun Anda.');
        }

        $validated = $request->validate([
            'date' => ['required', 'date'],
            'work_mode' => ['required', 'in:wfh,wfo'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->fwaService->requestFwa($employee, $validated['date'], $validated['work_mode'], $validated['reason'] ?? null);

        $modeLabel = strtoupper($validated['work_mode']);
        return back()->with('success', "Permohonan jadwal kerja {$modeLabel} berhasil diajukan ke atasan.");
    }
}
