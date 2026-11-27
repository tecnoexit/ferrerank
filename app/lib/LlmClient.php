<?php

require_once __DIR__ . '/Text.php';

final class LlmClient
{
    private array $config;
    private ?string $model = null;
    private bool $modelChecked = false;
    private string $lastError = '';

    public function __construct(array $config)
    {
        $this->config = $config;
        $configured = trim((string) ($config['model'] ?? ''));
        if ($configured !== '') {
            $this->model = $configured;
            $this->modelChecked = true;
        }
    }

    public function model(): ?string
    {
        if ($this->modelChecked) {
            return $this->model;
        }

        $this->modelChecked = true;
        $url = rtrim((string) $this->config['base_url'], '/') . '/models';
        $response = $this->request($url, null, 4, 4);
        if (!$response['ok']) {
            $this->lastError = $response['error'];
            return null;
        }

        $data = json_decode($response['body'], true);
        if (isset($data['data'][0]['id'])) {
            $this->model = (string) $data['data'][0]['id'];
        } elseif (isset($data['models'][0]['name'])) {
            $this->model = (string) $data['models'][0]['name'];
        } elseif (isset($data['data'][0]['name'])) {
            $this->model = (string) $data['data'][0]['name'];
        }

        if ($this->model === null) {
            $this->lastError = 'El servidor LLM no informó ningún modelo.';
        }

        return $this->model;
    }

    public function status(): array
    {
        $model = $this->model();

        return [
            'online' => $model !== null,
            'model' => $model,
            'base_url' => $this->config['base_url'],
            'error' => $model === null ? $this->lastError : null,
        ];
    }

    public function chat(array $messages, array $options = []): array
    {
        $model = $this->model();
        if ($model === null) {
            return [
                'ok' => false,
                'error' => $this->lastError !== '' ? $this->lastError : 'LLM no disponible.',
                'model' => null,
                'content' => null,
            ];
        }

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'temperature' => $options['temperature'] ?? $this->config['temperature'],
            'top_p' => 0.9,
            'max_tokens' => $options['max_tokens'] ?? $this->config['max_tokens'],
            'stream' => false,
        ];

        $url = rtrim((string) $this->config['base_url'], '/') . '/chat/completions';
        $response = $this->request(
            $url,
            $payload,
            (int) $this->config['timeout'],
            (int) $this->config['connect_timeout']
        );

        if (!$response['ok']) {
            return ['ok' => false, 'error' => $response['error'], 'model' => $model, 'content' => null];
        }

        $data = json_decode($response['body'], true);
        $content = $data['choices'][0]['message']['content'] ?? $data['choices'][0]['text'] ?? null;

        if (!is_string($content) || trim($content) === '') {
            return ['ok' => false, 'error' => 'El LLM devolvió una respuesta vacía.', 'model' => $model, 'content' => null];
        }

        return ['ok' => true, 'error' => null, 'model' => $model, 'content' => $content];
    }

    private function request(string $url, ?array $payload, int $timeout, int $connectTimeout): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'body' => '', 'error' => 'La extensión cURL de PHP no está disponible.'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'body' => '', 'error' => 'No se pudo inicializar cURL.'];
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => max(1, $connectTimeout),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        ];

        if ($payload !== null) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                curl_close($ch);
                return ['ok' => false, 'body' => '', 'error' => 'No se pudo codificar la petición al LLM.'];
            }
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $encoded;
        }

        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'body' => '', 'error' => $error !== '' ? $error : 'Error de conexión con el LLM.'];
        }

        if ($status >= 400) {
            $decoded = json_decode($body, true);
            $message = $decoded['error']['message'] ?? $decoded['error'] ?? Text::truncate(strip_tags((string) $body), 220);
            return ['ok' => false, 'body' => $body, 'error' => 'LLM HTTP ' . $status . ': ' . $message];
        }

        return ['ok' => true, 'body' => $body, 'error' => ''];
    }
}
