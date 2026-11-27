<?php

require_once dirname(__DIR__) . '/lib/bootstrap.php';

$config = app_config();
$started = hrtime(true);
$index = IndexStore::rebuild($config);
$buildMs = (hrtime(true) - $started) / 1_000_000;

echo "Índice construido\n";
echo 'Productos de catálogo: ' . $index['meta']['catalog_rows'] . "\n";
echo 'Documentos indexados: ' . $index['meta']['docs_count'] . "\n";
echo 'Cortes históricos: ' . $index['meta']['history_files'] . "\n";
echo 'Registros históricos: ' . $index['meta']['history_entries'] . "\n";
echo 'Tiempo de construcción: ' . number_format($buildMs, 1, ',', '.') . " ms\n";
echo 'Meses: ' . implode(', ', $index['meta']['months']) . "\n";
echo 'Archivo: ' . $config['paths']['index'] . "\n";
