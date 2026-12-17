<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Support\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payroll extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'company_id',
        'payroll_period_id',
        'employee_id',
        'basic_salary',
        'allowances_total',
        'overtime_pay',
        'reimbursement_pay',
        'gross_salary',
        'deductions_total',
        'bpjs_tk_employee',
        'bpjs_tk_employer',
        'bpjs_kes_employee',
        'bpjs_kes_employer',
        'pph21_tax',
        'take_home_pay',
        'breakdown',
        'payment_method',
        'status',
        'paid_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'basic_salary' => 'decimal:2',
            'allowances_total' => 'decimal:2',
            'overtime_pay' => 'decimal:2',
            'reimbursement_pay' => 'decimal:2',
            'gross_salary' => 'decimal:2',
            'deductions_total' => 'decimal:2',
            'bpjs_tk_employee' => 'decimal:2',
            'bpjs_tk_employer' => 'decimal:2',
            'bpjs_kes_employee' => 'decimal:2',
            'bpjs_kes_employer' => 'decimal:2',
            'pph21_tax' => 'decimal:2',
            'take_home_pay' => 'decimal:2',
            'breakdown' => 'array',
            'paid_at' => 'datetime',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function payrollPeriod(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function getNetSalaryAttribute(): float
    {
        return (float) $this->take_home_pay;
    }

    public function getPph21AmountAttribute(): float
    {
        return (float) $this->pph21_tax;
    }

    public function getBpjsCompanyTotalAttribute(): float
    {
        return (float) ($this->bpjs_tk_employer + $this->bpjs_kes_employer);
    }

    public function getBpjsEmployeeTotalAttribute(): float
    {
        return (float) ($this->bpjs_tk_employee + $this->bpjs_kes_employee);
    }

    public function getFixedAllowanceTotalAttribute(): float
    {
        return (float) ($this->breakdown['earnings']['fixed_allowances'] ?? $this->allowances_total ?? 0.0);
    }

    public function getOvertimeAmountAttribute(): float
    {
        return (float) $this->overtime_pay;
    }

    public function getOtherDeductionsTotalAttribute(): float
    {
        $bpjsEmp = (float) ($this->bpjs_tk_employee + $this->bpjs_kes_employee);
        return max(0.0, round((float) $this->deductions_total - $bpjsEmp, 2));
    }

    protected static function booted(): void
    {
        static::creating(function (Payroll $p) {
            if (empty($p->company_id) && !empty($p->tenant_id)) {
                $p->company_id = Company::withoutGlobalScopes()->where('tenant_id', $p->tenant_id)->value('id');
            }
        });
    }

    public function reimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class);
    }
}
