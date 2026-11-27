<?php

require_once dirname(__DIR__) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_response(['ok' => false, 'error' => 'Método no permitido. Usá POST.'], 405);
}

try {
    $config = app_config();
    $input = read_json_body();

    $queryValue = $input['query'] ?? '';
    $query = is_scalar($queryValue) ? trim((string) $queryValue) : '';
    $query = Text::truncate($query, 600);
    $contextValue = $input['context'] ?? '';
    $context = is_scalar($contextValue) ? Text::truncate(trim((string) $contextValue), 500) : '';
    $targetPeriodValue = $input['target_period'] ?? '';
    $targetPeriod = is_scalar($targetPeriodValue) ? trim((string) $targetPeriodValue) : '';
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $targetPeriod)) {
        $targetPeriod = date('Y-m');
    }
    $monthValue = $input['month'] ?? (int) substr($targetPeriod, 5, 2);
    $month = is_numeric($monthValue) ? (int) $monthValue : (int) substr($targetPeriod, 5, 2);
    $month = max(1, min(12, $month));
    $targetPeriod = substr($targetPeriod, 0, 5) . str_pad((string) $month, 2, '0', STR_PAD_LEFT);
    $availableValue = $input['available_products'] ?? ($input['cart'] ?? '');
    $cart = parse_cart_input($availableValue);
    $limitValue = $input['limit'] ?? $config['recommendations']['limit'];
    $limit = is_numeric($limitValue) ? (int) $limitValue : (int) $config['recommendations']['limit'];
    $limit = max(1, min(10, $limit));

    $index = IndexStore::load($config);
    $recommender = new Recommender($config, $index);
    $result = $recommender->recommend($query, $month, $cart, $limit, $context);
    $result['target_period'] = $targetPeriod;
    $result['data'] = [
        'catalog' => $index['meta']['catalog_rows'],
        'docs' => $index['meta']['docs_count'],
        'history_files' => $index['meta']['history_files'],
        'history_entries' => $index['meta']['history_entries'],
        'months' => $index['meta']['months'],
    ];

    json_response($result);
} catch (Throwable $error) {
    json_response([
        'ok' => false,
        'error' => 'No se pudo generar la recomendación: ' . $error->getMessage(),
    ], 500);
}
