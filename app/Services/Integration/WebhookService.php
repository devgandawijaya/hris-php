<?php

namespace App\Services\Integration;

use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class WebhookService
{
    /**
     * Validate webhook URL to prevent SSRF against loopback, private networks, and cloud metadata endpoints.
     */
    public function assertSafeTargetUrl(string $targetUrl): void
    {
        $parsed = parse_url($targetUrl);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new InvalidArgumentException('URL tujuan webhook tidak valid. Gunakan format URL lengkap seperti https://api.perusahaan.id/webhook.');
        }

        $scheme = strtolower($parsed['scheme']);
        if (!in_array($scheme, ['https', 'http'], true)) {
            throw new InvalidArgumentException('URL webhook hanya diperbolehkan menggunakan protokol HTTPS atau HTTP.');
        }

        $host = strtolower(trim($parsed['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('URL webhook tidak diperbolehkan mengarah ke host lokal atau jaringan internal.');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } elseif (!app()->environment('testing')) {
            $ipv4s = @gethostbynamel($host);
            if (is_array($ipv4s)) {
                $ips = array_merge($ips, $ipv4s);
            }
            if (function_exists('dns_get_record')) {
                $aaaa = @dns_get_record($host, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $record) {
                        if (!empty($record['ipv6'])) {
                            $ips[] = $record['ipv6'];
                        }
                    }
                }
            }

            if (empty($ips)) {
                throw new InvalidArgumentException('Host tujuan webhook tidak dapat ditemukan melalui DNS. Periksa kembali alamat URL Anda.');
            }
        }

        foreach ($ips as $ip) {
            if ($this->isDisallowedIp($ip)) {
                throw new InvalidArgumentException('URL webhook ditolak karena mengarah ke alamat IP privat, loopback, atau layanan metadata internal.');
            }
        }
    }

    /**
     * Determine whether an IP address falls within private, loopback, link-local, or reserved ranges.
     */
    protected function isDisallowedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }

        $isPublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        return $isPublic === false;
    }

    /**
     * Register a new webhook target for automated events.
     */
    public function createSubscription(int $tenantId, string $name, string $targetUrl, array $events): WebhookSubscription
    {
        $this->assertSafeTargetUrl($targetUrl);

        $secret = 'whsec_' . Str::random(24);

        return WebhookSubscription::create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'target_url' => $targetUrl,
            'secret' => $secret,
            'events' => $events,
            'is_active' => true,
        ]);
    }

    /**
     * Dispatch an event to all subscribed endpoints and log deliveries.
     */
    public function dispatch(int $tenantId, string $event, array $payload): array
    {
        $subscriptions = WebhookSubscription::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get()
            ->filter(function ($sub) use ($event) {
                return in_array('*', $sub->events ?? [], true) || in_array($event, $sub->events ?? [], true);
            });

        $deliveries = [];

        foreach ($subscriptions as $sub) {
            $bodyData = [
                'tenant_id' => $tenantId,
                'event' => $event,
                'timestamp' => Carbon::now()->toIso8601String(),
                'data' => $payload,
            ];
            $jsonPayload = json_encode($bodyData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $signature = hash_hmac('sha256', $jsonPayload, $sub->secret);

            $status = 200;
            $safeResponseSummary = 'Event diterima (mode pengujian).';

            if (!app()->environment('testing')) {
                try {
                    $this->assertSafeTargetUrl($sub->target_url);

                    $response = Http::connectTimeout(2)
                        ->timeout(3)
                        ->withoutRedirecting()
                        ->withHeaders([
                            'X-RiHRIS-Event' => $event,
                            'X-RiHRIS-Signature' => $signature,
                            'Content-Type' => 'application/json',
                        ])
                        ->withBody($jsonPayload, 'application/json')
                        ->post($sub->target_url);

                    $status = $response->status();
                    $safeResponseSummary = $response->successful()
                        ? "Terkirim (HTTP {$status})."
                        : "Endpoint tujuan merespons dengan status HTTP {$status}.";
                } catch (InvalidArgumentException $e) {
                    $status = 403;
                    $safeResponseSummary = 'Pengiriman diblokir oleh kebijakan keamanan jaringan.';
                    Log::warning('Webhook dispatch blocked by SSRF guard', [
                        'tenant_id' => $tenantId,
                        'subscription_id' => $sub->id,
                        'event' => $event,
                        'reason' => $e->getMessage(),
                    ]);
                } catch (\Throwable $e) {
                    $status = 500;
                    $safeResponseSummary = 'Gagal menghubungi endpoint tujuan (batas waktu atau kendala koneksi).';
                    Log::warning('Webhook delivery failed', [
                        'tenant_id' => $tenantId,
                        'subscription_id' => $sub->id,
                        'event' => $event,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $delivery = WebhookDelivery::create([
                'tenant_id' => $tenantId,
                'webhook_subscription_id' => $sub->id,
                'event' => $event,
                'payload' => $bodyData,
                'response_status' => $status,
                'response_body' => Str::limit($safeResponseSummary, 255),
                'attempt' => 1,
                'delivered_at' => Carbon::now(),
            ]);

            $deliveries[] = $delivery;
        }

        return $deliveries;
    }
}

