<?php

require_once __DIR__ . '/lib/bootstrap.php';

$config = app_config();
$currentMonth = (int) date('n');
$trending = [];
$meta = [];
$error = null;

try {
    $index = IndexStore::load($config);
    $recommender = new Recommender($config, $index);
    $trending = $recommender->trending($currentMonth, 8);
    $meta = $index['meta'];
} catch (Throwable $exception) {
    $error = $exception->getMessage();
}

$monthNames = Text::MONTHS;
$monthLabel = ucfirst(Text::monthName($currentMonth));
$currentPeriod = date('Y-m');
$periodLabel = $monthLabel . ' ' . date('Y');
$historyFiles = (int) ($meta['history_files'] ?? 0);
$catalogRows = (int) ($meta['catalog_rows'] ?? 0);
$historyEntries = (int) ($meta['history_entries'] ?? 0);

function trend_position(array $item): string
{
    $bits = [];
    if (!empty($item['appearances'])) {
        $bits[] = $item['appearances'] . ' cortes';
    }
    if (!empty($item['best_rank'])) {
        $bits[] = 'mejor #' . $item['best_rank'];
    }
    if (!empty($item['month_avg_rank'])) {
        $bits[] = 'media #' . $item['month_avg_rank'];
    }
    if (!empty($item['ids'])) {
        $bits[] = 'ID ' . implode('/', array_slice($item['ids'], 0, 2));
    }

    return implode(' · ', $bits);
}

?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>FerreRank · Planificación de compras</title>
    <meta name="description" content="Asistente local para que el dueño de una ferretería priorice compras usando rankings mensuales reales, BM25, RAG y un LLM local.">
    <link rel="icon" type="image/svg+xml" href="assets/favicon.svg">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <div class="page-noise" aria-hidden="true"></div>

    <header class="topbar">
        <a class="brand" href="./" aria-label="FerreRank, inicio">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M13 2 4 14h6l-1 8 9-12h-6l1-8Z"/>
                </svg>
            </span>
            <span class="brand-text">
                <strong>FerreRank</strong>
                <small>Asistente de compras del negocio</small>
            </span>
        </a>
        <div class="status-pill" id="llm-status" title="Estado del backend llama.cpp">
            <span class="status-dot is-loading"></span>
            <span class="status-label">Verificando LLM...</span>
        </div>
    </header>

    <main>
        <section class="hero">
            <div class="hero-copy">
                <span class="eyebrow">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M18.4 5.6l-2.1 2.1M7.7 16.3l-2.1 2.1"/>
                        <circle cx="12" cy="12" r="3.2"/>
                    </svg>
                    RAG local · llama.cpp
                </span>
                <h1>Qué priorizar, <em>para la próxima compra.</em></h1>
                <p class="lede">Una herramienta para que el dueño anticipe qué productos revisar para una compra futura, combinando historial real y contexto del negocio.</p>
                <div class="hero-facts" aria-label="Datos disponibles">
                    <div><strong><?= number_format($historyEntries, 0, ',', '.') ?></strong><span>registros históricos</span></div>
                    <div><strong><?= $historyFiles ?></strong><span>rankings mensuales</span></div>
                    <div><strong><?= number_format($catalogRows, 0, ',', '.') ?></strong><span>productos</span></div>
                </div>
            </div>

            <form class="search-card" id="search-form" autocomplete="off">
                <div class="card-header">
                    <span class="card-kicker">Planificar una compra</span>
                    <span class="card-month" id="form-month-label"><?= html_escape($periodLabel) ?></span>
                </div>

                <label class="field">
                    <span>¿Qué rubro o necesidad querés cubrir?</span>
                    <textarea id="query" name="query" rows="2" maxlength="600" placeholder="Ej: reposición de electricidad y fijaciones"></textarea>
                </label>

                <label class="field field-context">
                    <span>Escenario o contexto previsto <small>opcional: clima, temporada, obra o evento</small></span>
                    <textarea id="context" name="context" rows="2" maxlength="500" placeholder="Ej: diciembre atípicamente caluroso; prever más trabajos de exterior"></textarea>
                </label>

                <div class="field-row">
                    <label class="field field-small">
                        <span>Período a planificar</span>
                        <input type="month" id="month" name="target_period" value="<?= html_escape($currentPeriod) ?>">
                    </label>
                    <label class="field">
                        <span>Productos que ya tenés disponibles <small>opcional, uno por línea</small></span>
                        <textarea id="cart" name="cart" rows="2" maxlength="900" placeholder="Ej: pincel&#10;cinta aisladora 10 mts"></textarea>
                    </label>
                </div>

                <label class="field field-limit">
                    <span>Productos para revisar</span>
                    <select id="result-limit" name="limit">
                        <option value="5">5 productos</option>
                        <option value="8" selected>8 productos</option>
                        <option value="10">10 productos</option>
                    </select>
                </label>

                <div class="form-actions">
                    <button class="btn-primary" type="submit" id="submit-btn">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="6.5"/>
                            <path d="m16 16 4 4"/>
                        </svg>
                        Priorizar productos
                    </button>
                    <button class="btn-ghost" type="button" id="trending-btn">Ver prioridades históricas</button>
                </div>

                <div class="examples">
                    <span>Probá con:</span>
                    <button type="button" data-query="Reposición de pintura y accesorios" data-context="Preparar compras para trabajos de interior este mes">Pintura interior</button>
                    <button type="button" data-query="Reposición de productos de plomería" data-context="Priorizar artículos con presencia sostenida en los rankings mensuales">Plomería</button>
                    <button type="button" data-query="Revisar compra de lámparas, cables y fichas" data-context="Planificación mensual del surtido de electricidad">Electricidad</button>
                    <button type="button" data-query="Reposición de productos de seguridad para taller" data-context="Mantener variedad básica para el próximo período">Seguridad</button>
                    <button type="button" data-query="Reposición para diciembre" data-context="Diciembre atípicamente caluroso; considerar ventilación, riego y artículos para exterior">Calor atípico</button>
                </div>
            </form>
        </section>

        <section class="results" id="results" hidden aria-live="polite">
            <div class="section-head">
                <div>
                    <span class="section-kicker" id="results-kicker">Resultado</span>
                    <h2 id="results-title">Recomendaciones</h2>
                </div>
                <div class="source-badge" id="source-badge" hidden></div>
            </div>
            <div id="results-body"></div>
        </section>

        <section class="trending" id="trending-section">
            <div class="section-head">
                <div>
                    <span class="section-kicker">Demanda histórica</span>
                    <h2>Prioridades históricas · <span id="trending-month"><?= html_escape($periodLabel) ?></span></h2>
                </div>
                <p class="section-note">Señal de prioridad basada en posición histórica, recencia y estacionalidad; no es una cantidad ni una probabilidad.</p>
            </div>

            <?php if ($error !== null): ?>
                <div class="notice notice-error">
                    <strong>No se pudo cargar el índice.</strong>
                    <span><?= html_escape($error) ?></span>
                </div>
            <?php else: ?>
                <div class="trend-grid" id="trending-list">
                    <?php foreach ($trending as $index => $item): ?>
                        <article class="trend-item">
                            <span class="trend-rank"><?= str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) ?></span>
                            <div class="trend-content">
                                <div class="trend-line">
                                    <h3><?= html_escape($item['name']) ?></h3>
                                    <span class="trend-pop"><?= (int) $item['popularity'] ?>%</span>
                                </div>
                                <div class="trend-track"><span style="width: <?= max(4, min(100, (int) $item['popularity'])) ?>%"></span></div>
                                <p class="trend-meta"><?= html_escape(trend_position($item)) ?></p>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <section class="how">
            <div class="how-item">
                <span class="how-index">01</span>
                <h3>Recupera</h3>
                <p>Busca rubros y productos en el catálogo y los rankings mensuales con BM25 y términos relacionados.</p>
            </div>
            <div class="how-item">
                <span class="how-index">02</span>
                <h3>Ordena</h3>
                <p>Combina la consulta, el contexto de compra, la demanda histórica y los productos que el negocio ya tiene.</p>
            </div>
            <div class="how-item">
                <span class="how-index">03</span>
                <h3>Explica</h3>
                <p>El LLM local selecciona candidatos del catálogo y el backend explica sus señales; el dueño decide qué y cuánto comprar.</p>
            </div>
        </section>
    </main>

    <footer class="footer">
        <span>FerreRank · ranking histórico + LLM local</span>
        <span id="footer-model">llama.cpp · <?= html_escape($config['llm']['base_url']) ?></span>
    </footer>

    <script>
        window.FERRE_RANK = {
            currentMonth: <?= $currentMonth ?>,
            currentPeriod: <?= json_encode($currentPeriod) ?>,
            monthNames: <?= json_encode(array_map('ucfirst', $monthNames), JSON_UNESCAPED_UNICODE) ?>
        };
    </script>
    <script src="assets/app.js"></script>
</body>
</html>
