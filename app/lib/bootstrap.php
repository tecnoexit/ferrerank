<?php

require_once __DIR__ . '/Text.php';
require_once __DIR__ . '/IndexBuilder.php';
require_once __DIR__ . '/IndexStore.php';
require_once __DIR__ . '/Retriever.php';
require_once __DIR__ . '/LlmClient.php';
require_once __DIR__ . '/Recommender.php';

function app_config(): array
{
    static $config = null;
    if ($config === null) {
        $config = require dirname(__DIR__) . '/config.php';
        if (!empty($config['timezone'])) {
            date_default_timezone_set($config['timezone']);
        }
    }

    return $config;
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : $_POST;
}

function parse_cart_input(mixed $value): array
{
    if (is_array($value)) {
        $items = array_values(array_filter($value, 'is_scalar'));
    } else {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if ($text === '') {
            return [];
        }
        $items = preg_split('/\r\n|\r|\n|\|/', $text) ?: [];
        if (count($items) === 1 && str_contains($text, ';')) {
            $items = explode(';', $text);
        }
    }

    $items = array_map(static fn ($item) => Text::truncate(trim((string) $item), 110), $items);
    $items = array_values(array_filter($items, static fn ($item) => $item !== ''));

    return array_slice($items, 0, 8);
}

function html_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
