<?php
declare(strict_types=1);

namespace KramKit\Core\Model;

use KramKit\AiAssistant\Api\ChatConnectionInterface;
use KramKit\AiAssistant\Model\OfflineCentral;

class Central implements ChatConnectionInterface
{
    private const TICKET_TYPES = [
        'support', 'bug_report', 'feature_request', 'configuration_help', 'custom_development',
        'magento_diagnostics', 'service_request',
    ];
    private const TROUBLE_REPORT_TYPES = ['support', 'bug_report', 'configuration_help', 'magento_diagnostics'];

    public function __construct(
        private readonly Connection $connection,
        private readonly CatalogSynchronizer $catalog,
        private readonly OfflineCentral $offline
    ) {
    }

    public function connected(): bool
    {
        return $this->connection->status()['status'] === 'connected';
    }

    public function catalog(): array
    {
        return $this->catalog->catalog();
    }

    public function sync(): array
    {
        return $this->catalog->sync();
    }

    public function inventory(): array
    {
        return $this->offline->inventory();
    }

    public function request(string $operation, #[\SensitiveParameter] array $payload = []): array
    {
        return $this->requestOperation($operation, $payload);
    }

    public function supportsTicketDiagnostics(): bool
    {
        return true;
    }

    public function chatScope(): ?string
    {
        return $this->connection->chatScope();
    }

    public function requestChat(#[\SensitiveParameter] array $payload, string $conversationScope): array
    {
        return $this->requestOperation('chat', $payload, $conversationScope);
    }

    private function requestOperation(
        string $operation,
        #[\SensitiveParameter] array $payload,
        ?string $conversationScope = null
    ): array {
        if (!isset(Protocol::OPERATIONS[$operation])) {
            return Protocol::result('invalid');
        }
        $payload = $this->payload($operation, $payload);
        if ($payload === null) {
            return Protocol::result('invalid');
        }

        $result = $this->connection->authorized($operation, $payload, $conversationScope);
        if ($result['status'] !== 'ok') {
            return $result;
        }
        $data = $this->reply($operation, $result['data'], $payload);
        return $data === null ? Protocol::result('invalid') : Protocol::result('ok', $data);
    }

    private function payload(string $operation, array $payload): ?array
    {
        if ($operation === 'inventory.sync') {
            return ['modules' => (object)$this->inventory()];
        }
        if ($operation === 'chat') {
            return $this->chat($payload);
        }
        if (!Protocol::id($payload['actor'] ?? null)) {
            return null;
        }
        $data = ['actor' => $payload['actor']];
        if ($operation === 'ticket.read' || $operation === 'ticket.reply') {
            if (!Protocol::id($payload['id'] ?? null)) {
                return null;
            }
            $data['id'] = $payload['id'];
        }
        if ($operation === 'ticket.create' || $operation === 'ticket.reply') {
            if (!Protocol::text($payload['body'] ?? null, 16384) || !Protocol::id($payload['request_id'] ?? null)) {
                return null;
            }
            $data += ['body' => $payload['body'], 'request_id' => $payload['request_id']];
        }
        if ($operation === 'ticket.create') {
            if (!in_array($payload['type'] ?? null, self::TICKET_TYPES, true)
                || !Protocol::text($payload['subject'] ?? null, 512)
                || !is_array($payload['context'] ?? null)
            ) {
                return null;
            }
            if (array_key_exists('share_need', $payload)) {
                if ($payload['type'] !== 'feature_request' || !is_bool($payload['share_need'])) {
                    return null;
                }
                if ($payload['share_need']) {
                    $data['share_need'] = true;
                }
            }
            $context = $payload['context'];
            if ((isset($context['module']) && !Protocol::module($context['module']))
                || (isset($context['version']) && !Protocol::text($context['version'], 64))
                || (isset($context['magento']) && !Protocol::text($context['magento'], 64))
            ) {
                return null;
            }

            $ticketContext = array_intersect_key($context, array_flip(['module', 'version', 'magento']));
            if (in_array($payload['type'], self::TROUBLE_REPORT_TYPES, true)) {
                foreach (['steps' => 1200, 'expected' => 800] as $field => $limit) {
                    if (array_key_exists($field, $payload)) {
                        $value = $payload[$field];
                        if (!Protocol::text($value, $limit * 4)
                            || preg_match('/^.{1,' . $limit . '}$/Dsu', $value) !== 1
                        ) {
                            return null;
                        }
                        $data[$field] = $value;
                    }
                }
                if (array_key_exists('diagnostics', $context)) {
                    $diagnostics = TicketDiagnostics::object($context['diagnostics']);
                    $module = $ticketContext['module'] ?? null;
                    if ($diagnostics === null || (isset($diagnostics->settings) && !$module)
                        || ($module && (!property_exists($diagnostics->modules, $module)
                            || $diagnostics->modules->$module !== ($ticketContext['version'] ?? null)))
                    ) {
                        return null;
                    }
                    $ticketContext['diagnostics'] = $diagnostics;
                }
            }

            $data += [
                'type' => $payload['type'],
                'subject' => $payload['subject'],
                'context' => (object)$ticketContext,
            ];
        }

        return $data;
    }

    private function chat(array $payload): ?array
    {
        $messages = $payload['messages'] ?? null;
        if (!is_array($messages) || !array_is_list($messages) || $messages === [] || count($messages) > 32) {
            return null;
        }
        $data = ['messages' => []];
        foreach ($messages as $message) {
            if (!is_array($message) || !in_array($message['role'] ?? null, ['system', 'user', 'assistant'], true)
                || !Protocol::text($message['content'] ?? null, 32768)
            ) {
                return null;
            }
            $data['messages'][] = ['role' => $message['role'], 'content' => $message['content']];
        }

        if (isset($payload['schema'])) {
            if (!is_array($payload['schema']) || array_is_list($payload['schema'])) {
                return null;
            }
            $data['schema'] = $payload['schema'];
        }
        if (isset($payload['locale'])) {
            if (!is_string($payload['locale']) || preg_match('/^[a-z]{2,3}([_-][A-Z]{2})?$/D', $payload['locale']) !== 1) {
                return null;
            }
            $data['locale'] = $payload['locale'];
        }
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 32);
        return is_string($encoded) && strlen($encoded) <= 131072 ? $data : null;
    }

    private function reply(string $operation, array $data, array $payload): ?array
    {
        return match ($operation) {
            'chat' => (Protocol::text($data['text'] ?? null, 65536) ? ['text' => $data['text']] : null),
            'ticket.create' => (Protocol::id($data['id'] ?? null) ? ['id' => $data['id']] : null),
            'ticket.reply' => (($data['id'] ?? null) === $payload['id'] ? ['id' => $data['id']] : null),
            'ticket.list' => $this->rows('tickets', $data, ['id' => 'id', 'subject' => 'subject', 'unread' => 'boolean']),
            'ticket.read' => $this->ticket($data, $payload['id']),
            'notifications' => $this->rows('notifications', $data, ['id' => 'id', 'ticket_id' => 'id', 'unread' => 'boolean']),
            'inventory.sync' => [],
        };
    }

    private function ticket(array $data, string $id): ?array
    {
        if (($data['id'] ?? null) !== $id || !Protocol::text($data['subject'] ?? null, 512)
            || !Protocol::url($data['url'] ?? null)
        ) {
            return null;
        }
        $messages = $this->rows('messages', $data, ['body' => 'body', 'author' => 'author']);

        return $messages === null ? null : [
            'id' => $id,
            'subject' => $data['subject'],
            'messages' => $messages['messages'],
            'url' => $data['url'],
        ];
    }

    private function rows(string $field, array $data, array $fields): ?array
    {
        $items = $data[$field] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) > 200) {
            return null;
        }
        $rows = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                return null;
            }
            $row = [];
            foreach ($fields as $name => $type) {
                $value = $item[$name] ?? null;
                $valid = match ($type) {
                    'id' => Protocol::id($value),
                    'boolean' => is_bool($value),
                    'subject' => Protocol::text($value, 512),
                    'body' => Protocol::text($value, 16384),
                    'author' => Protocol::text($value, 256),
                };
                if (!$valid) {
                    return null;
                }
                $row[$name] = $value;
            }
            $rows[] = $row;
        }
        return [$field => $rows];
    }
}
