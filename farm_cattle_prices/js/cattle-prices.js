/**
 * @file
 * Farm Cattle Prices — dashboard chart and refresh logic.
 *
 * Reads chart data from drupalSettings.farmCattlePrices injected by the
 * CattlePricesController and renders a Chart.js line or bar chart.
 */

(function ($, Drupal, drupalSettings, once) {
  'use strict';

  Drupal.behaviors.farmCattlePrices = {
    attach: function (context, settings) {
      const chartEl = once('fcp-chart', '#fcp-price-chart', context);
      if (chartEl.length === 0) return;

      const cfg = drupalSettings.farmCattlePrices || {};
      const chartData = cfg.chartData || { labels: [], datasets: [] };
      const chartType = cfg.chartType || 'line';

      // ── Build Chart.js config ──────────────────────────────────────
      const chartConfig = {
        type: chartType,
        data: chartData,
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: {
            mode: 'index',
            intersect: false,
          },
          plugins: {
            legend: {
              position: 'top',
              labels: { usePointStyle: true, padding: 16 },
            },
            tooltip: {
              callbacks: {
                label: function (ctx) {
                  const val = ctx.raw;
                  if (val === null || val === undefined) return null;
                  const label = ctx.dataset.label || '';
                  return label + ': $' + val.toFixed(2);
                },
              },
            },
          },
          scales: {
            x: {
              grid: { display: false },
              ticks: {
                maxTicksLimit: 13,
                maxRotation: 45,
              },
            },
            y: {
              beginAtZero: false,
              ticks: {
                callback: function (val) {
                  return '$' + val.toFixed(0);
                },
              },
              grid: { color: 'rgba(0,0,0,0.06)' },
            },
          },
        },
      };

      const canvas = chartEl[0];
      const chart = new Chart(canvas, chartConfig);

      // Store reference so refresh can update it.
      canvas._fcpChart = chart;

      // ── Build data table from chart data ──────────────────────────
      buildDataTable(chartData);

      // ── Refresh button ─────────────────────────────────────────────
      const refreshBtn = once('fcp-refresh-btn', '#fcp-refresh-btn', context);
      if (refreshBtn.length) {
        refreshBtn[0].addEventListener('click', function () {
          const btn = this;
          btn.disabled = true;
          btn.textContent = Drupal.t('Refreshing…');

          const statusEl = document.getElementById('fcp-refresh-status');
          if (statusEl) {
            statusEl.textContent = '';
            statusEl.style.display = 'none';
          }

          // Fetch CSRF token then POST to the refresh endpoint.
          // Uses plain fetch() — Drupal.ajax() expects command arrays and
          // times out on long-running operations like barn discovery.
          fetch('/session/token')
            .then(function (r) { return r.text(); })
            .then(function (token) {
              return fetch(Drupal.url('farm/cattle-prices/refresh'), {
                method: 'POST',
                headers: {
                  'Content-Type': 'application/json',
                  'X-Csrf-Token': token,
                },
                body: '{}',
              });
            })
            .then(function (r) {
              if (!r.ok) throw new Error('HTTP ' + r.status);
              return r.json();
            })
            .then(function (data) {
              btn.disabled = false;
              btn.textContent = Drupal.t('↻ Refresh Data');
              if (statusEl) {
                statusEl.textContent = Drupal.t(
                  'Refresh started — processing in the background. You can navigate away. Reload this page in a few minutes to see updated prices.'
                );
                statusEl.className = 'fcp-refresh-status fcp-refresh-status--success';
                statusEl.style.display = 'block';
              }
            })
            .catch(function () {
              btn.disabled = false;
              btn.textContent = Drupal.t('↻ Refresh Data');
              if (statusEl) {
                statusEl.textContent = Drupal.t('Refresh failed. Please try again or check the settings.');
                statusEl.className = 'fcp-refresh-status fcp-refresh-status--error';
                statusEl.style.display = 'block';
              }
            });
        });
      }

      /**
       * Builds a sortable HTML data table from Chart.js data.
       */
      function buildDataTable(data) {
        const placeholder = document.getElementById('fcp-data-table-placeholder');
        if (!placeholder || !data.labels || !data.datasets.length) return;

        const table = document.createElement('table');
        table.className = 'fcp-weekly-table views-table';

        // Header row.
        const thead = document.createElement('thead');
        const hrow = document.createElement('tr');
        hrow.innerHTML = '<th>' + Drupal.t('Week') + '</th>';
        data.datasets.forEach(function (ds) {
          hrow.innerHTML += '<th>' + ds.label + '</th>';
        });
        thead.appendChild(hrow);
        table.appendChild(thead);

        // Body rows — most recent first.
        const tbody = document.createElement('tbody');
        const labels = data.labels;

        for (let i = labels.length - 1; i >= 0; i--) {
          const row = document.createElement('tr');
          let hasValue = false;
          let cells = '<td>' + labels[i] + '</td>';
          data.datasets.forEach(function (ds) {
            const val = ds.data[i];
            if (val !== null && val !== undefined) hasValue = true;
            cells += '<td>' + (val !== null && val !== undefined ? '$' + val.toFixed(2) : '—') + '</td>';
          });
          if (!hasValue) continue; // Skip empty weeks.
          row.innerHTML = cells;
          tbody.appendChild(row);
        }

        table.appendChild(tbody);
        placeholder.innerHTML = '';
        placeholder.appendChild(table);
      }
    },
  };

})(jQuery, Drupal, drupalSettings, once);
