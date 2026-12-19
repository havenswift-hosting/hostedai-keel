<?php

declare(strict_types=1);

namespace Keel\Addons\hostedai;

use App\Domain\Addons\AddonContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class KeelApi
{
    private string $base;
    private string $key;

    public function __construct(AddonContext $context)
    {
        $base       = trim((string) $context->setting('keel_api_url', ''));
        $this->base = rtrim($base !== '' ? $base : rtrim((string) config('app.url'), '/') . '/api/v1', '/');
        $this->key  = trim((string) $context->setting('keel_api_key', ''));
    }

    public function configured(): bool
    {
        return $this->key !== '';
    }

    public function currency(int $clientId): string
    {
        return strtoupper((string) ($this->call('GET', 'clients/' . $clientId)['client']['currency'] ?? ''));
    }

    /** Spendable credit in one currency, in minor units. */
    public function spendable(int $clientId, string $currency): int
    {
        foreach ((array) ($this->call('GET', 'clients/' . $clientId . '/credit')['balances'] ?? []) as $balance) {
            if (strtoupper((string) ($balance['currency'] ?? '')) === strtoupper($currency)) {
                return (int) ($balance['spendable']['minor'] ?? 0);
            }
        }

        return 0;
    }

    /** Issues an invoice and sends it to the customer; returns the invoice as the API shows it. */
    public function invoice(int $clientId, array $lines, string $notes): array
    {
        $answer = $this->call('POST', 'invoices', ['client_id' => $clientId, 'notes' => $notes, 'lines' => $lines, 'send' => true]);

        if (isset($answer['issue_error'])) {
            throw new RuntimeException('Keel did not issue the invoice: ' . $answer['issue_error']);
        }

        return (array) ($answer['invoice'] ?? $answer);
    }

    /** Issues an invoice and spends the customer's credit on it; returns the invoice as the API shows it. */
    public function invoiceFromCredit(int $clientId, array $lines, string $notes): array
    {
        return $this->applyCredit($this->invoice($clientId, $lines, $notes));
    }

    /** Spends the customer's credit on what is owed on an issued invoice; returns the invoice as the API shows it. */
    public function applyCredit(array $invoice): array
    {
        if ((int) ($invoice['outstanding']['minor'] ?? 0) > 0) {
            $applied = $this->call('POST', 'invoices/' . (int) $invoice['id'] . '/apply-credit', [], [422]);
            $invoice = (array) ($applied['invoice'] ?? $invoice);
        }

        return $invoice;
    }

    public function invoiceClient(int $invoiceId): int
    {
        $answer = $this->call('GET', 'invoices/' . $invoiceId);

        return (int) (($answer['invoice'] ?? $answer)['client_id'] ?? 0);
    }

    public function suspend(int $serviceId, string $reason): bool
    {
        return (bool) ($this->call('POST', 'services/' . $serviceId . '/suspend', ['reason' => $reason, 'confirm' => true], [409, 422])['ok'] ?? false);
    }

    public function unsuspend(int $serviceId, string $reason): bool
    {
        return (bool) ($this->call('POST', 'services/' . $serviceId . '/unsuspend', ['reason' => $reason, 'confirm' => true], [409, 422])['ok'] ?? false);
    }

    /** One call to Keel's REST API; statuses in $tolerated are answered rather than thrown. */
    private function call(string $method, string $path, array $body = [], array $tolerated = []): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('The hosted·ai add-on has no Keel API key. Enter one in its settings.');
        }

        try {
            $response = Http::withHeaders(['X-Keel-Key' => $this->key])
                ->acceptJson()
                ->asJson()
                ->timeout(20)
                ->send($method, $this->base . '/' . $path, $body === [] ? [] : ['json' => $body]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Keel\'s API could not be reached: ' . $e->getMessage(), 0, $e);
        }

        $json = (array) ($response->json() ?? []);

        if ($response->successful() || in_array($response->status(), $tolerated, true)) {
            return $json;
        }

        throw new RuntimeException('Keel\'s API answered ' . $response->status() . ' to ' . $method . ' ' . $path . ': ' . (string) ($json['error'] ?? $json['message'] ?? ''));
    }
}
