<?php

declare(strict_types=1);

namespace Keel\Extensions\hostedai;

use App\Domain\Provisioning\Server;
use Illuminate\Support\Facades\Http;

final class HostedAiApi
{
    public function __construct(private readonly Server $server)
    {
    }

    /** Sends one request; the body comes back decoded, or null when it is not JSON. */
    public function send(string $method, string $path, ?array $body = null): array
    {
        $port    = $this->server->port;
        $address = 'https://' . $this->server->urlHost() . ($port !== null ? ':' . $port : '') . '/api/' . ltrim($path, '/');

        $response = Http::withHeaders(['x-api-key' => $this->server->requireToken()])
            ->withOptions($this->server->curlOptions($port ?? 443) + ['allow_redirects' => false])
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(30)
            ->send($method, $address, $body === null ? [] : ['json' => $body]);

        return ['status' => $response->status(), 'body' => json_decode($response->body(), true)];
    }

    public function get(string $path): array
    {
        return $this->send('GET', $path);
    }

    public function post(string $path, ?array $body = null): array
    {
        return $this->send('POST', $path, $body);
    }

    public static function ok(array $answer): bool
    {
        return $answer['status'] === 200 || $answer['status'] === 201;
    }

    public static function message(array $answer, string $otherwise): string
    {
        $body = $answer['body'];

        if (is_array($body) && is_string($body['message'] ?? null) && $body['message'] !== '') {
            return $body['message'];
        }

        return $otherwise . ' (HTTP ' . $answer['status'] . ')';
    }

    /** Every member of a team across its pages, or null when the first page cannot be read. */
    public function members(string $teamId, int $perPage = 50, int $maxPages = 40): ?array
    {
        $all  = [];
        $seen = [];

        for ($page = 0; $page < $maxPages; $page++) {
            $answer = $this->get('team/' . rawurlencode($teamId) . '/members?page=' . $page . '&itemsPerPage=' . $perPage);

            if ($answer['status'] !== 200) {
                return $page === 0 ? null : $all;
            }

            $members = is_array($answer['body']['members'] ?? null) ? $answer['body']['members'] : [];
            $added   = 0;

            foreach ($members as $member) {
                if (! is_array($member)) {
                    continue;
                }

                $key = ($member['user_id'] ?? '') . '|' . strtolower((string) ($member['user']['email'] ?? ''));

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $all[]      = $member;
                $added++;
            }

            if (count($members) < $perPage || $added === 0) {
                break;
            }
        }

        return $all;
    }
}
