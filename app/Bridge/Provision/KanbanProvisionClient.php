<?php

namespace App\Bridge\Provision;

use App\Bridge\Support\KanbanHttpClient;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;

/**
 * Thin client for kanban-board's webhook API, scoped to what provisioning
 * needs: board-scoped list/create, delete and secret renewal, plus the
 * Laravel-style {"data": ...} envelope. Throws on non-2xx (the command
 * surfaces it).
 */
final class KanbanProvisionClient
{
    public function __construct(
        private string $baseUrl,
        private string $token,
    ) {}

    private function http(): PendingRequest
    {
        return KanbanHttpClient::configured($this->baseUrl, $this->token);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException when a 2xx answer is not a list of webhooks. Read as an empty list,
     *                          it would have the caller register a second webhook.
     */
    public function listWebhooks(string $scopeId): array
    {
        $response = $this->http()->get("/boards/{$scopeId}/webhooks.json")->throw();
        $data = $response->json('data');
        if (! is_array($data) || ! array_is_list($data) || array_filter($data, is_array(...)) !== $data) {
            throw new RuntimeException("the board answered HTTP {$response->status()} to the request for its webhooks, but the answer is not a list of webhooks, so nothing was changed — check that the API base URL is the board's own API");
        }

        return $data;
    }

    /**
     * @param  ?list<string>  $eventFilter  null/empty = all events
     * @return array<string, mixed>
     */
    public function createWebhook(string $scopeId, string $url, string $secret, ?array $eventFilter): array
    {
        $body = ['url' => $url, 'secret' => $secret, 'active' => true];
        if ($eventFilter !== null && $eventFilter !== []) {
            $body['event_filter'] = $eventFilter;
        }

        $created = $this->http()->post("/boards/{$scopeId}/webhooks.json", $body)->throw()->json('data');

        return is_array($created) ? $created : [];
    }

    /**
     * Give an existing webhook a new secret, switched on and with exactly this filter. Its id and
     * the deliveries kanban holds for it stay.
     *
     * @param  ?list<string>  $eventFilter  null = all events
     */
    public function renewWebhookSecret(int|string $webhookId, string $secret, ?array $eventFilter): void
    {
        $this->http()->patch("/webhooks/{$webhookId}.json", [
            'secret' => $secret,
            'active' => true,
            'event_filter' => $eventFilter,
        ])->throw();
    }

    public function deleteWebhook(int|string $webhookId): void
    {
        $this->http()->delete("/webhooks/{$webhookId}.json")->throw();
    }
}
