<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\Reimbursement;
use App\Services\Reimbursement\ReimbursementService;
use App\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ReimbursementController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected ReimbursementService $reimbursementService
    ) {}

    public function index(Request $request): View
    {
        $tenant = $this->tenantManager->getTenant();
        $status = $request->query('status');
        $category = $request->query('category');

        $query = Reimbursement::with(['employee.department', 'employee.position', 'managerReviewer', 'financeReviewer'])
            ->where('tenant_id', $tenant->id)
            ->latest('expense_date');

        if (!empty($status)) {
            $query->where('status', $status);
        }

        if (!empty($category)) {
            $query->where('category', $category);
        }

        $reimbursements = $query->paginate(15);
        $employees = Employee::where('tenant_id', $tenant->id)->where('status', 'active')->get();

        $stats = [
            'pending_total' => Reimbursement::where('tenant_id', $tenant->id)->whereIn('status', ['pending', 'approved_manager'])->sum('amount'),
            'approved_finance_total' => Reimbursement::where('tenant_id', $tenant->id)->where('status', 'approved_finance')->sum('amount'),
            'paid_total' => Reimbursement::where('tenant_id', $tenant->id)->where('status', 'paid')->sum('amount'),
        ];

        return view('company.reimbursement.index', compact('reimbursements', 'employees', 'stats'));
    }

    public function store(Request $request): RedirectResponse
    {
        $tenant = $this->tenantManager->getTenant();

        $validated = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'category' => 'required|in:medical,transport,meal,business_trip,operational,other',
            'title' => 'required|string|max:255',
            'amount' => 'required|numeric|min:1000',
            'expense_date' => 'required|date|before_or_equal:today',
            'description' => 'nullable|string|max:1000',
            'receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $employee = Employee::where('tenant_id', $tenant->id)->findOrFail($validated['employee_id']);

        $this->reimbursementService->submitClaim(
            $employee,
            $validated['category'],
            $validated['title'],
            (float) $validated['amount'],
            $validated['expense_date'],
            $validated['description'] ?? null,
            $request->file('receipt')
        );

        return back()->with('success', 'Klaim reimbursement berhasil diajukan.');
    }

    public function approveManager(Reimbursement $reimbursement): RedirectResponse
    {
        try {
            $this->reimbursementService->approveByManager($reimbursement, Auth::user());
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan reimbursement telah disetujui Manajer dan diteruskan ke Keuangan.');
    }

    public function approveFinance(Reimbursement $reimbursement): RedirectResponse
    {
        try {
            $this->reimbursementService->approveByFinance($reimbursement, Auth::user());
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan reimbursement telah disetujui Keuangan dan siap dicairkan atau digabung ke penggajian.');
    }

    public function reject(Request $request, Reimbursement $reimbursement): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        try {
            $this->reimbursementService->reject($reimbursement, Auth::user(), $validated['reason']);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pengajuan reimbursement telah ditolak.');
    }

    public function pay(Reimbursement $reimbursement): RedirectResponse
    {
        try {
            $this->reimbursementService->markAsPaid($reimbursement);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Reimbursement telah ditandai lunas dan dibayarkan secara langsung.');
    }

    public function downloadReceipt(Reimbursement $reimbursement)
    {
        if (!$reimbursement->receipt_path) {
            abort(404, 'Bukti kuitansi reimbursement belum tersedia.');
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('local')->exists($reimbursement->receipt_path)
            ? 'local'
            : 'public';

        if (!\Illuminate\Support\Facades\Storage::disk($disk)->exists($reimbursement->receipt_path)) {
            abort(404, 'Berkas bukti kuitansi tidak ditemukan di penyimpanan.');
        }

        return \Illuminate\Support\Facades\Storage::disk($disk)->download($reimbursement->receipt_path);
    }
}

