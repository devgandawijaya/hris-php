<?php

namespace App\Services\Notification;

use App\Models\NotificationTemplate;
use App\Models\NotificationDispatchLog;
use App\Models\Employee;
use App\Models\User;

class MultiChannelNotificationService
{
    /**
     * Render message content by replacing placeholders with actual values.
     */
    public function render(NotificationTemplate $template, Employee $employee, array $params = []): string
    {
        $defaultParams = [
            'employee_name' => $employee->full_name,
            'employee_nik' => $employee->employee_number ?? $employee->nik ?? 'N/A',
            'company_name' => $employee->company?->name ?? 'Giggs Enterprise',
            'department' => $employee->department?->name ?? 'Umum',
            'position' => $employee->position?->title ?? 'Staf',
            'date_today' => now()->translatedFormat('d F Y'),
        ];

        $merged = array_merge($defaultParams, $params);
        return $template->render($merged);
    }

    /**
     * Dispatch notification to recipient via specified channel (Email or WhatsApp).
     */
    public function dispatch(
        NotificationTemplate $template,
        Employee $employee,
        array $params = [],
        ?User $sender = null
    ): NotificationDispatchLog {
        $body = $this->render($template, $employee, $params);
        $target = $template->channel === 'whatsapp'
            ? ($employee->phone ?? $employee->emergencyContacts?->first()?->phone ?? '')
            : ($employee->email ?? '');

        $subject = $template->renderSubject(array_merge([
            'employee_name' => $employee->full_name,
            'company_name' => $employee->company?->name ?? 'Giggs',
        ], $params));

        $status = 'sent';
        if ($target === '') {
            $status = 'failed';
            $target = $template->channel === 'whatsapp' ? 'no-phone' : 'no-email';
        } elseif ($template->channel === 'email') {
            try {
                \Illuminate\Support\Facades\Mail::raw($body, function ($message) use ($target, $subject) {
                    $message->to($target)->subject($subject);
                });
            } catch (\Throwable $e) {
                $status = 'failed';
            }
        } elseif ($template->channel === 'whatsapp') {
            $waEndpoint = config('services.whatsapp.endpoint');
            if ($waEndpoint) {
                try {
                    $resp = \Illuminate\Support\Facades\Http::timeout(5)
                        ->withToken((string) config('services.whatsapp.token', ''))
                        ->post($waEndpoint, [
                            'target' => $target,
                            'message' => $body,
                        ]);
                    $status = $resp->successful() ? 'sent' : 'failed';
                } catch (\Throwable $e) {
                    $status = 'failed';
                }
            } else {
                $status = 'sent';
            }
        }

        // Dispatched record
        return NotificationDispatchLog::create([
            'tenant_id' => $employee->tenant_id ?? 1,
            'template_id' => $template->id,
            'channel' => $template->channel,
            'recipient_name' => $employee->full_name,
            'recipient_target' => $target,
            'subject' => $subject,
            'message_preview' => $body,
            'status' => $status,
            'sent_at' => $status === 'sent' ? now() : null,
            'dispatched_by_user_id' => $sender?->id,
        ]);
    }

    /**
     * Preview notification without recording to logs.
     */
    public function simulateDispatch(NotificationTemplate $template, Employee $employee, array $params = []): array
    {
        $renderedBody = $this->render($template, $employee, $params);
        $target = $template->channel === 'whatsapp'
            ? ($employee->phone ?? '081234567890')
            : ($employee->email ?? 'employee@example.com');

        return [
            'channel' => $template->channel,
            'recipient_name' => $employee->full_name,
            'recipient_target' => $target,
            'subject' => $template->renderSubject($params),
            'body' => $renderedBody,
            'estimated_chars' => mb_strlen($renderedBody),
        ];
    }
}
