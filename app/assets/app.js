(function () {
    'use strict';

    var config = window.FERRE_RANK || {};
    var form = document.getElementById('search-form');
    var queryInput = document.getElementById('query');
    var contextInput = document.getElementById('context');
    var cartInput = document.getElementById('cart');
    var monthSelect = document.getElementById('month');
    var limitSelect = document.getElementById('result-limit');
    var submitButton = document.getElementById('submit-btn');
    var trendingButton = document.getElementById('trending-btn');
    var results = document.getElementById('results');
    var resultsBody = document.getElementById('results-body');
    var resultsTitle = document.getElementById('results-title');
    var resultsKicker = document.getElementById('results-kicker');
    var sourceBadge = document.getElementById('source-badge');
    var statusPill = document.getElementById('llm-status');
    var statusDot = statusPill ? statusPill.querySelector('.status-dot') : null;
    var statusLabel = statusPill ? statusPill.querySelector('.status-label') : null;
    var formMonthLabel = document.getElementById('form-month-label');
    var trendingMonth = document.getElementById('trending-month');
    var trendingList = document.getElementById('trending-list');
    var footerModel = document.getElementById('footer-model');
    var busy = false;
    var lastRequestPayload = null;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = String(text);
        }
        return node;
    }

    function monthName(month) {
        if (!config.monthNames) {
            return '';
        }
        return config.monthNames[String(month)] || '';
    }

    function selectedPeriod() {
        return monthSelect && /^\d{4}-\d{2}$/.test(monthSelect.value)
            ? monthSelect.value
            : (config.currentPeriod || '');
    }

    function periodMonth(period) {
        var parts = String(period || '').split('-');
        return Number(parts[1]) || config.currentMonth;
    }

    function periodLabel(period) {
        var parts = String(period || '').split('-');
        var month = periodMonth(period);
        return monthName(month) + (parts[0] ? ' ' + parts[0] : '');
    }

    function setStatus(llm) {
        if (!statusDot || !statusLabel) {
            return;
        }

        var online = !!(llm && llm.online);
        statusDot.className = 'status-dot ' + (online ? 'is-online' : 'is-offline');
        statusLabel.textContent = online
            ? 'LLM conectado · ' + (llm.model || 'modelo local')
            : 'LLM sin conexión · ranking local';

        if (statusPill) {
            statusPill.title = online
                ? 'llama.cpp: ' + (llm.model || 'modelo local') + ' en ' + (llm.base_url || 'localhost')
                : ((llm && llm.error) ? llm.error : 'No se pudo contactar al backend llama.cpp');
        }

        if (footerModel && online && llm.model) {
            footerModel.textContent = 'llama.cpp · ' + llm.model;
        }
    }

    function checkStatus() {
        fetch('api/status.php', { headers: { Accept: 'application/json' } })
            .then(function (response) {
                return response.json();
            })
            .then(function (data) {
                if (data && data.ok) {
                    setStatus(data.llm);
                } else {
                    setStatus({ online: false, error: data && data.error ? data.error : 'Error de estado.' });
                }
            })
            .catch(function () {
                setStatus({ online: false, error: 'No se pudo consultar el estado del LLM.' });
            });
    }

    function updatePeriodLabels(period) {
        var label = periodLabel(period);
        if (formMonthLabel) {
            formMonthLabel.textContent = label;
        }
        if (trendingMonth) {
            trendingMonth.textContent = label;
        }
    }

    function showLoading() {
        results.hidden = false;
        resultsKicker.textContent = 'Procesando';
        resultsTitle.textContent = 'Buscando recomendaciones...';
        sourceBadge.hidden = true;
        resultsBody.innerHTML = '';

        var box = el('div', 'loading-box');
        box.appendChild(el('div', 'loading-line'));
        box.appendChild(el('div', 'loading-line'));
        box.appendChild(el('div', 'loading-line'));
        resultsBody.appendChild(box);
    }

    function showError(message) {
        results.hidden = false;
        resultsKicker.textContent = 'Error';
        resultsTitle.textContent = 'No se pudo completar la consulta';
        sourceBadge.hidden = true;
        resultsBody.innerHTML = '';

        var notice = el('div', 'notice notice-error');
        notice.appendChild(el('strong', '', 'Ocurrió un problema'));
        notice.appendChild(el('span', '', message || 'Intentá nuevamente en unos segundos.'));
        resultsBody.appendChild(notice);
    }

    function chip(text, className) {
        return el('span', 'rec-chip' + (className ? ' ' + className : ''), text);
    }

    function buildRecommendationCard(item, index, month) {
        var monthLower = month ? month.charAt(0).toLowerCase() + month.slice(1) : '';
        var card = el('article', 'rec-card');
        var head = el('div', 'rec-head');
        var rank = el('span', 'rec-rank', '#' + (index + 1));
        var title = el('div', 'rec-title');
        title.appendChild(el('h3', '', item.name));

        if (item.ids && item.ids.length) {
            title.appendChild(el('div', 'rec-ids', 'ID ' + item.ids.slice(0, 2).join(' / ')));
        }

        var score = Number(item.score || 0);
        head.appendChild(rank);
        head.appendChild(title);
        head.appendChild(el('span', 'rec-score', 'Puntaje ' + score.toFixed(2)));

        var reason = el('p', 'rec-reason', item.reason || '');
        var meta = el('div', 'rec-meta');

        if (item.signals && item.signals.lexical >= 0.3) {
            meta.appendChild(chip('Coincide con el rubro o contexto', 'is-lexical'));
        }
        if (item.signals && item.signals.seasonal >= 0.45) {
            meta.appendChild(chip('Fuerte en ' + monthLower, 'is-season'));
        }
        if (item.appearances) {
            meta.appendChild(chip(item.appearances + ' cortes'));
        }
        if (item.best_rank) {
            meta.appendChild(chip('Mejor puesto #' + item.best_rank));
        }
        if (item.month_avg_rank) {
            meta.appendChild(chip('Media ' + monthLower + ' #' + item.month_avg_rank));
        }

        var track = el('div', 'conf-track');
        var fill = el('span');
        fill.style.width = Math.max(5, Math.min(100, score * 100)) + '%';
        track.appendChild(fill);

        card.appendChild(head);
        card.appendChild(reason);
        card.appendChild(meta);
        track.title = 'Puntaje relativo del ranking; no representa una probabilidad de venta.';
        card.appendChild(track);

        return card;
    }

    function buildAnswerCard(data) {
        var card = el('div', 'answer-card');
        var label = el('div', 'answer-label');
        label.appendChild(el('span', '', data.source === 'llm' ? 'Búsqueda ampliada con el LLM local' : 'Ranking histórico'));
        card.appendChild(label);
        card.appendChild(el('p', '', data.answer || 'Estos productos tienen mayor prioridad según los criterios seleccionados.'));
        if (data.meta && data.meta.llm_terms && data.meta.llm_terms.length) {
            card.appendChild(el('p', 'answer-caveat', 'Palabras clave del LLM: ' + data.meta.llm_terms.join(', ')));
        }
        card.appendChild(el('small', 'answer-caveat', 'El contexto es un escenario, no una señal histórica observada. El puntaje no predice cantidades ni garantiza ventas.'));

        if (data.recommendations && data.recommendations.length && lastRequestPayload) {
            var downloadButton = el('button', 'btn-ghost forecast-download', 'Guardar escenario para comparar con ventas');
            downloadButton.type = 'button';
            downloadButton.addEventListener('click', function () {
                downloadForecast(data);
            });
            card.appendChild(downloadButton);
        }

        if (data.source !== 'llm' && data.llm && data.llm.error) {
            card.appendChild(el('p', 'answer-warning', 'El LLM no aportó palabras clave; se buscó con la consulta original.'));
        }

        return card;
    }

    function downloadForecast(data) {
        var input = lastRequestPayload || {};
        var forecast = {
            format: 'ferrerank-forecast-v1',
            created_at: new Date().toISOString(),
            target_period: data.target_period || input.target_period || selectedPeriod(),
            query: input.query || '',
            context: input.context || '',
            available_products: input.available_products || '',
            requested_limit: input.limit || (data.recommendations || []).length,
            source: data.source,
            llm_online: !!(data.llm && data.llm.online),
            model_used: data.source === 'llm' && data.llm ? data.llm.model : null,
            recommendations: (data.recommendations || []).map(function (item) {
                return {
                    name: item.name,
                    ids: item.ids || [],
                    score: item.score,
                    signals: item.signals || {}
                };
            })
        };
        var blob = new Blob([JSON.stringify(forecast, null, 2)], { type: 'application/json' });
        var url = URL.createObjectURL(blob);
        var anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = 'ferrerank_pronostico_' + forecast.target_period + '.json';
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        URL.revokeObjectURL(url);
    }

    function renderResults(data) {
        results.hidden = false;

        var period = data.target_period || selectedPeriod();
        var label = periodLabel(period);
        var month = monthName(data.month);
        var monthLower = month ? month.charAt(0).toLowerCase() + month.slice(1) : '';
        resultsKicker.textContent = data.meta && data.meta.retrieval_mode === 'trending'
            ? 'Señal de demanda histórica'
            : 'Prioridad de compra';
        resultsTitle.textContent = 'Productos a evaluar para ' + label;

        sourceBadge.hidden = false;
        sourceBadge.textContent = data.source === 'llm' ? 'LLM + histórico' : 'Ranking local';
        sourceBadge.className = 'source-badge' + (data.source === 'llm' ? ' is-llm' : '');

        resultsBody.innerHTML = '';
        resultsBody.appendChild(buildAnswerCard(data));

        if (!data.recommendations || !data.recommendations.length) {
            resultsBody.appendChild(el('div', 'empty-state', 'No encontramos productos para esa consulta. Probá con otras palabras o revisá los productos disponibles.'));
            return;
        }

        var grid = el('div', 'rec-grid');
        data.recommendations.forEach(function (item, index) {
            grid.appendChild(buildRecommendationCard(item, index, month));
        });
        resultsBody.appendChild(grid);
    }

    function renderTrending(items) {
        if (!trendingList) {
            return;
        }

        trendingList.innerHTML = '';

        if (!items || !items.length) {
            trendingList.appendChild(el('div', 'empty-state', 'Sin datos para este mes.'));
            return;
        }

        items.slice(0, 8).forEach(function (item, index) {
            var row = el('article', 'trend-item');
            row.appendChild(el('span', 'trend-rank', String(index + 1).padStart(2, '0')));

            var content = el('div', 'trend-content');
            var line = el('div', 'trend-line');
            line.appendChild(el('h3', '', item.name));
            line.appendChild(el('span', 'trend-pop', (item.popularity || 0) + '%'));

            var track = el('div', 'trend-track');
            var fill = el('span');
            fill.style.width = Math.max(4, Math.min(100, item.popularity || 0)) + '%';
            track.appendChild(fill);

            var metaBits = [];
            if (item.appearances) {
                metaBits.push(item.appearances + ' cortes');
            }
            if (item.best_rank) {
                metaBits.push('mejor #' + item.best_rank);
            }
            if (item.month_avg_rank) {
                metaBits.push('media #' + item.month_avg_rank);
            }
            if (item.ids && item.ids.length) {
                metaBits.push('ID ' + item.ids.slice(0, 2).join('/'));
            }

            content.appendChild(line);
            content.appendChild(track);
            content.appendChild(el('p', 'trend-meta', metaBits.join(' · ')));
            row.appendChild(content);
            trendingList.appendChild(row);
        });
    }

    function requestRecommendation(payload) {
        if (busy) {
            return;
        }

        lastRequestPayload = Object.assign({}, payload);
        busy = true;
        submitButton.disabled = true;
        showLoading();
        results.scrollIntoView({ behavior: 'smooth', block: 'start' });

        fetch('api/recommend.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json'
            },
            body: JSON.stringify(payload)
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok || !data.ok) {
                        throw new Error(data && data.error ? data.error : 'Respuesta inválida del servidor.');
                    }
                    return data;
                });
            })
            .then(function (data) {
                setStatus(data.llm);
                renderResults(data);
            })
            .catch(function (error) {
                showError(error && error.message ? error.message : 'Error inesperado.');
            })
            .finally(function () {
                busy = false;
                submitButton.disabled = false;
            });
    }

    function loadTrending(period, showResults) {
        if (busy) {
            return;
        }

        var month = periodMonth(period);
        var requestedLimit = showResults && limitSelect ? (Number(limitSelect.value) || 8) : 8;
        var payload = { query: '', context: '', available_products: '', month: month, target_period: period, limit: requestedLimit };
        if (showResults) {
            lastRequestPayload = payload;
        }

        busy = true;
        if (showResults) {
            showLoading();
            results.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        fetch('api/recommend.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json'
            },
            body: JSON.stringify(payload)
        })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok || !data.ok) {
                        throw new Error(data && data.error ? data.error : 'No se pudieron cargar las tendencias.');
                    }
                    return data;
                });
            })
            .then(function (data) {
                setStatus(data.llm);
                renderTrending(data.recommendations);
                if (showResults) {
                    renderResults(data);
                }
            })
            .catch(function (error) {
                if (showResults) {
                    showError(error && error.message ? error.message : 'No se pudieron cargar las tendencias.');
                }
            })
            .finally(function () {
                busy = false;
            });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();

        var query = queryInput.value.trim();
        var context = contextInput ? contextInput.value.trim() : '';
        var cart = cartInput.value.trim();
        var period = selectedPeriod();
        var month = periodMonth(period);
        var limit = Number(limitSelect && limitSelect.value) || 8;

        updatePeriodLabels(period);

        if (!query && !context && !cart) {
            loadTrending(period, true);
            return;
        }

        requestRecommendation({
            query: query,
            context: context,
            available_products: cart,
            month: month,
            target_period: period,
            limit: limit
        });
    });

    monthSelect.addEventListener('change', function () {
        var period = selectedPeriod();
        updatePeriodLabels(period);
        loadTrending(period, false);
    });

    if (trendingButton) {
        trendingButton.addEventListener('click', function () {
            loadTrending(selectedPeriod(), true);
        });
    }

    Array.prototype.forEach.call(document.querySelectorAll('.examples button[data-query]'), function (button) {
        button.addEventListener('click', function () {
            if (busy) {
                return;
            }
            queryInput.value = button.getAttribute('data-query') || '';
            if (contextInput) {
                contextInput.value = button.getAttribute('data-context') || '';
            }
            queryInput.focus();
            form.requestSubmit();
        });
    });

    checkStatus();
})();
