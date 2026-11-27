<?php

require_once dirname(__DIR__) . '/lib/bootstrap.php';

try {
    $config = app_config();
    $llm = new LlmClient($config['llm']);
    $index = IndexStore::load($config);

    json_response([
        'ok' => true,
        'llm' => $llm->status(),
        'data' => [
            'catalog' => $index['meta']['catalog_rows'],
            'docs' => $index['meta']['docs_count'],
            'history_files' => $index['meta']['history_files'],
            'history_entries' => $index['meta']['history_entries'],
            'last_month' => end($index['meta']['months']) ?: null,
            'built_at' => $index['meta']['built_at'],
        ],
    ]);
} catch (Throwable $error) {
    json_response(['ok' => false, 'error' => $error->getMessage()], 500);
}
