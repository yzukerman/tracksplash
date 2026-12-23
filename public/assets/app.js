'use strict';

(function () {
    const numberFmt = new Intl.NumberFormat('en-US');

    function formatNumber(val) {
        return numberFmt.format(Math.round(Number(val) || 0));
    }

    function formatRate(val) {
        return (Number(val) || 0).toFixed(2) + '%';
    }

    function formatVelocity(val) {
        return (Number(val) || 0).toFixed(1);
    }

    // Copy-to-clipboard buttons (used in Admin Users reset banners)
    document.addEventListener('click', function (event) {
        const btn = event.target.closest('[data-copy-target]');
        if (!btn) {
            return;
        }
        const targetId = btn.getAttribute('data-copy-target');
        const el = targetId ? document.getElementById(targetId) : null;
        if (!el) {
            return;
        }
        const text = (el.value !== undefined && el.value !== '') ? el.value : (el.textContent || '').trim();
        if (!text || !navigator.clipboard) {
            return;
        }
        navigator.clipboard.writeText(text).then(function () {
            const orig = btn.textContent;
            btn.textContent = 'Copied!';
            setTimeout(function () {
                btn.textContent = orig;
            }, 1800);
        });
    });

    // Photo Detail interactive charts (dual-axis trend + cohort launch curve)
    function initPhotoDetailCharts() {
        const root = document.getElementById('photo-trend-app');
        if (!root || typeof Chart === 'undefined') {
            return;
        }

        const photoId = root.getAttribute('data-photo-id') || '';
        let currentDays = root.getAttribute('data-initial-days') || '30';
        let currentMode = 'daily'; // 'daily' | 'cumulative'
        let cachedData = null;
        let trendChart = null;
        let collectionsChart = null;
        let cohortChart = null;

        const trendCanvas = document.getElementById('photo-trend-canvas');
        const trendEmpty = document.getElementById('photo-trend-empty');
        const trendLoading = document.getElementById('photo-trend-loading');
        const collectionsSection = document.getElementById('collections-trend-section');
        const collectionsCanvas = document.getElementById('collections-trend-canvas');

        const metricPeriodViews = document.getElementById('metric-period-views');
        const metricPeriodDownloads = document.getElementById('metric-period-downloads');
        const metricPeriodRate = document.getElementById('metric-period-rate');
        const metricDailyVelocity = document.getElementById('metric-daily-velocity');
        const metricPeriodCollections = document.getElementById('metric-period-collections');
        const metricWindowLabel = document.getElementById('metric-window-label');

        const windowLabels = {
            '7': 'Last 7 Days',
            '30': 'Last 30 Days',
            '90': 'Last 90 Days',
            'all': 'All Data Available'
        };

        function updateActiveButtons() {
            root.querySelectorAll('[data-trend-days]').forEach(function (btn) {
                if (btn.disabled) {
                    return;
                }
                const isActive = btn.getAttribute('data-trend-days') === currentDays;
                btn.classList.toggle('bg-emerald-500', isActive);
                btn.classList.toggle('text-slate-950', isActive);
                btn.classList.toggle('font-semibold', isActive);
                btn.classList.toggle('bg-slate-800/80', !isActive);
                btn.classList.toggle('text-slate-300', !isActive);
            });

            root.querySelectorAll('[data-trend-mode]').forEach(function (btn) {
                const isActive = btn.getAttribute('data-trend-mode') === currentMode;
                btn.classList.toggle('bg-slate-700', isActive);
                btn.classList.toggle('text-white', isActive);
                btn.classList.toggle('text-slate-400', !isActive);
            });
        }

        function renderTrendChart(data) {
            if (!trendCanvas) {
                return;
            }

            const dates = Array.isArray(data.dates) ? data.dates : [];
            if (dates.length === 0) {
                if (trendChart) {
                    trendChart.destroy();
                    trendChart = null;
                }
                if (trendEmpty) {
                    trendEmpty.classList.remove('hidden');
                }
                return;
            }

            if (trendEmpty) {
                trendEmpty.classList.add('hidden');
            }

            const isDaily = currentMode === 'daily';
            const viewsSeries = isDaily ? data.views_delta : data.views_total;
            const downloadsSeries = isDaily ? data.downloads_delta : data.downloads_total;

            const datasets = isDaily
                ? [
                    {
                        type: 'bar',
                        label: 'Daily Views',
                        data: viewsSeries,
                        yAxisID: 'yViews',
                        backgroundColor: 'rgba(52, 211, 153, 0.55)',
                        borderColor: 'rgba(52, 211, 153, 0.95)',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2
                    },
                    {
                        type: 'line',
                        label: 'Daily Downloads',
                        data: downloadsSeries,
                        yAxisID: 'yDownloads',
                        borderColor: '#38bdf8',
                        backgroundColor: 'rgba(56, 189, 248, 0.15)',
                        borderWidth: 2,
                        pointRadius: dates.length > 45 ? 1.5 : 3,
                        pointHoverRadius: 5,
                        tension: 0.25,
                        order: 1
                    }
                ]
                : [
                    {
                        type: 'line',
                        label: 'Cumulative Views',
                        data: viewsSeries,
                        yAxisID: 'yViews',
                        borderColor: '#34d399',
                        backgroundColor: 'rgba(52, 211, 153, 0.14)',
                        fill: true,
                        borderWidth: 2.5,
                        pointRadius: dates.length > 45 ? 1.5 : 3,
                        tension: 0.2,
                        order: 2
                    },
                    {
                        type: 'line',
                        label: 'Cumulative Downloads',
                        data: downloadsSeries,
                        yAxisID: 'yDownloads',
                        borderColor: '#38bdf8',
                        backgroundColor: 'rgba(56, 189, 248, 0.1)',
                        borderWidth: 2,
                        pointRadius: dates.length > 45 ? 1.5 : 3,
                        tension: 0.2,
                        order: 1
                    }
                ];

            if (trendChart) {
                trendChart.destroy();
            }

            trendChart = new Chart(trendCanvas, {
                data: {
                    labels: dates,
                    datasets: datasets
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        mode: 'index',
                        intersect: false
                    },
                    plugins: {
                        legend: {
                            labels: {
                                color: '#cbd5e1',
                                boxWidth: 12,
                                usePointStyle: true
                            }
                        },
                        tooltip: {
                            backgroundColor: '#0f172a',
                            borderColor: '#334155',
                            borderWidth: 1,
                            titleColor: '#f8fafc',
                            bodyColor: '#cbd5e1',
                            padding: 10
                        }
                    },
                    scales: {
                        x: {
                            ticks: {
                                color: '#94a3b8',
                                maxTicksLimit: 10
                            },
                            grid: {
                                color: 'rgba(51, 65, 85, 0.35)'
                            }
                        },
                        yViews: {
                            type: 'linear',
                            position: 'left',
                            beginAtZero: true,
                            ticks: {
                                color: '#34d399'
                            },
                            grid: {
                                color: 'rgba(51, 65, 85, 0.35)'
                            },
                            title: {
                                display: true,
                                text: isDaily ? 'Daily Views' : 'Cumulative Views',
                                color: '#34d399'
                            }
                        },
                        yDownloads: {
                            type: 'linear',
                            position: 'right',
                            beginAtZero: true,
                            ticks: {
                                color: '#38bdf8'
                            },
                            grid: {
                                drawOnChartArea: false
                            },
                            title: {
                                display: true,
                                text: isDaily ? 'Daily Downloads' : 'Cumulative Downloads',
                                color: '#38bdf8'
                            }
                        }
                    }
                }
            });
        }

        function updateSummaryCards(data) {
            if (!data || !data.summary) {
                return;
            }
            if (metricPeriodViews) {
                metricPeriodViews.textContent = formatNumber(data.summary.period_views);
            }
            if (metricPeriodDownloads) {
                metricPeriodDownloads.textContent = formatNumber(data.summary.period_downloads);
            }
            if (metricPeriodRate) {
                metricPeriodRate.textContent = formatRate(data.summary.period_download_rate);
            }
            if (metricDailyVelocity) {
                metricDailyVelocity.textContent = formatVelocity(data.summary.daily_velocity) + ' / day';
            }
            if (metricPeriodCollections) {
                const pColl = Number(data.summary.period_collections) || 0;
                metricPeriodCollections.textContent = (pColl > 0 ? '+' : '') + formatNumber(pColl);
                metricPeriodCollections.classList.remove('text-emerald-300', 'text-rose-300', 'text-white');
                metricPeriodCollections.classList.add(
                    pColl > 0 ? 'text-emerald-300' : (pColl < 0 ? 'text-rose-300' : 'text-white')
                );
            }
            if (metricWindowLabel) {
                metricWindowLabel.textContent = windowLabels[data.window] || 'Selected Window';
            }
        }

        function renderCollectionsChart(data) {
            if (!collectionsSection || !collectionsCanvas) {
                return;
            }

            const dates = Array.isArray(data.dates) ? data.dates : [];
            const totals = Array.isArray(data.collections_total) ? data.collections_total : [];
            const deltas = Array.isArray(data.collections_delta) ? data.collections_delta : [];
            const hasCollections = totals.some(function (v) { return v !== null; });

            if (dates.length === 0 || !hasCollections) {
                if (collectionsChart) {
                    collectionsChart.destroy();
                    collectionsChart = null;
                }
                collectionsSection.classList.add('hidden');
                return;
            }

            collectionsSection.classList.remove('hidden');
            const isDaily = currentMode === 'daily';

            if (collectionsChart) {
                collectionsChart.destroy();
            }

            const dataset = isDaily
                ? {
                    type: 'bar',
                    label: 'Daily Net Collections',
                    data: deltas,
                    backgroundColor: deltas.map(function (v) {
                        return v < 0 ? 'rgba(251, 113, 133, 0.6)' : 'rgba(167, 139, 250, 0.65)';
                    }),
                    borderColor: deltas.map(function (v) {
                        return v < 0 ? 'rgba(251, 113, 133, 0.95)' : 'rgba(167, 139, 250, 0.95)';
                    }),
                    borderWidth: 1,
                    borderRadius: 4
                }
                : {
                    type: 'line',
                    label: 'Total Collections',
                    data: totals,
                    borderColor: '#a78bfa',
                    backgroundColor: 'rgba(167, 139, 250, 0.14)',
                    fill: true,
                    borderWidth: 2.5,
                    pointRadius: dates.length > 45 ? 1.5 : 3,
                    spanGaps: true,
                    tension: 0.2
                };

            collectionsChart = new Chart(collectionsCanvas, {
                data: {
                    labels: dates,
                    datasets: [dataset]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: {
                        mode: 'index',
                        intersect: false
                    },
                    plugins: {
                        legend: {
                            labels: {
                                color: '#cbd5e1',
                                boxWidth: 12,
                                usePointStyle: true
                            }
                        },
                        tooltip: {
                            backgroundColor: '#0f172a',
                            borderColor: '#334155',
                            borderWidth: 1,
                            titleColor: '#f8fafc',
                            bodyColor: '#cbd5e1',
                            padding: 10
                        }
                    },
                    scales: {
                        x: {
                            ticks: {
                                color: '#94a3b8',
                                maxTicksLimit: 10
                            },
                            grid: {
                                color: 'rgba(51, 65, 85, 0.35)'
                            }
                        },
                        y: {
                            beginAtZero: !isDaily,
                            ticks: {
                                color: '#a78bfa',
                                precision: 0
                            },
                            grid: {
                                color: 'rgba(51, 65, 85, 0.35)'
                            },
                            title: {
                                display: true,
                                text: isDaily ? 'Net Change' : 'Collections',
                                color: '#a78bfa'
                            }
                        }
                    }
                }
            });
        }

        function loadTrend(days) {
            currentDays = days;
            updateActiveButtons();
            if (trendLoading) {
                trendLoading.classList.remove('hidden');
            }

            const url = '/api/photo-trend?id=' + encodeURIComponent(photoId) + '&days=' + encodeURIComponent(days);
            fetch(url, { credentials: 'same-origin' })
                .then(function (resp) {
                    if (!resp.ok) {
                        throw new Error('HTTP ' + resp.status);
                    }
                    return resp.json();
                })
                .then(function (data) {
                    cachedData = data;
                    updateSummaryCards(data);
                    renderTrendChart(data);
                    renderCollectionsChart(data);
                })
                .catch(function () {
                    if (trendEmpty) {
                        trendEmpty.textContent = 'Unable to load trend data.';
                        trendEmpty.classList.remove('hidden');
                    }
                })
                .finally(function () {
                    if (trendLoading) {
                        trendLoading.classList.add('hidden');
                    }
                });
        }

        function loadCohortCurve() {
            const cohortSection = document.getElementById('cohort-curve-section');
            const cohortCanvas = document.getElementById('cohort-curve-canvas');
            const cohortNote = document.getElementById('cohort-curve-note');
            if (!cohortSection || !cohortCanvas) {
                return;
            }

            const url = '/api/cohort-curve?id=' + encodeURIComponent(photoId);
            fetch(url, { credentials: 'same-origin' })
                .then(function (resp) {
                    if (!resp.ok) {
                        throw new Error('HTTP ' + resp.status);
                    }
                    return resp.json();
                })
                .then(function (data) {
                    const hasPhotoCurve = Array.isArray(data.photo_views)
                        && data.photo_views.some(function (v) { return v !== null; });

                    if (!hasPhotoCurve) {
                        cohortSection.classList.add('hidden');
                        return;
                    }

                    cohortSection.classList.remove('hidden');
                    const labels = (data.days || []).map(function (d) { return 'Day ' + d; });
                    const hasMedian = Array.isArray(data.median_views)
                        && data.median_views.some(function (v) { return v !== null; });

                    if (cohortNote) {
                        if (data.is_baseline_building || !hasMedian) {
                            cohortNote.textContent = 'Portfolio median baseline is still building (requires 14+ tracked days and 3+ cohort photos).';
                            cohortNote.classList.remove('hidden');
                        } else {
                            cohortNote.classList.add('hidden');
                        }
                    }

                    const datasets = [
                        {
                            label: 'This Photo (Cumulative Views)',
                            data: data.photo_views,
                            borderColor: '#34d399',
                            backgroundColor: 'rgba(52, 211, 153, 0.12)',
                            fill: true,
                            borderWidth: 2.5,
                            pointRadius: 2.5,
                            spanGaps: true,
                            tension: 0.25
                        }
                    ];

                    if (hasMedian) {
                        datasets.push({
                            label: 'Portfolio Historical Median',
                            data: data.median_views,
                            borderColor: '#94a3b8',
                            borderDash: [6, 4],
                            borderWidth: 2,
                            pointRadius: 0,
                            spanGaps: true,
                            tension: 0.25
                        });
                    }

                    if (cohortChart) {
                        cohortChart.destroy();
                    }

                    cohortChart = new Chart(cohortCanvas, {
                        type: 'line',
                        data: {
                            labels: labels,
                            datasets: datasets
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            interaction: {
                                mode: 'index',
                                intersect: false
                            },
                            plugins: {
                                legend: {
                                    labels: {
                                        color: '#cbd5e1',
                                        usePointStyle: true
                                    }
                                },
                                tooltip: {
                                    backgroundColor: '#0f172a',
                                    borderColor: '#334155',
                                    borderWidth: 1
                                }
                            },
                            scales: {
                                x: {
                                    ticks: { color: '#94a3b8', maxTicksLimit: 10 },
                                    grid: { color: 'rgba(51, 65, 85, 0.35)' }
                                },
                                y: {
                                    beginAtZero: true,
                                    ticks: { color: '#94a3b8' },
                                    grid: { color: 'rgba(51, 65, 85, 0.35)' }
                                }
                            }
                        }
                    });
                })
                .catch(function () {
                    cohortSection.classList.add('hidden');
                });
        }

        root.querySelectorAll('[data-trend-days]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) {
                    return;
                }
                const days = btn.getAttribute('data-trend-days') || '30';
                const url = new URL(window.location.href);
                url.searchParams.set('days', days);
                window.history.replaceState({}, '', url.toString());
                loadTrend(days);
            });
        });

        root.querySelectorAll('[data-trend-mode]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                currentMode = btn.getAttribute('data-trend-mode') || 'daily';
                updateActiveButtons();
                if (cachedData) {
                    renderTrendChart(cachedData);
                    renderCollectionsChart(cachedData);
                }
            });
        });

        loadTrend(currentDays);
        loadCohortCurve();
    }

    // Portfolio-Wide Performance interactive chart (/portfolio)
    function initPortfolioCharts() {
        const root = document.getElementById('portfolio-trend-app');
        if (!root || typeof Chart === 'undefined') {
            return;
        }

        let currentDays = root.getAttribute('data-initial-days') || '30';
        let currentMode = 'daily';
        let cachedData = null;
        let portfolioChart = null;

        const canvas = document.getElementById('portfolio-trend-canvas');
        const emptyEl = document.getElementById('portfolio-trend-empty');
        const loadingEl = document.getElementById('portfolio-trend-loading');

        const metricViews = document.getElementById('portfolio-period-views');
        const metricDownloads = document.getElementById('portfolio-period-downloads');
        const metricRate = document.getElementById('portfolio-period-rate');
        const metricVelocity = document.getElementById('portfolio-daily-velocity');
        const windowLabelEl = document.getElementById('portfolio-window-label');
        const driversTbody = document.getElementById('portfolio-drivers-tbody');
        const cmpBox = document.getElementById('portfolio-range-comparison');
        const cmpViewsEl = document.getElementById('cmp-views-range');
        const cmpDownloadsEl = document.getElementById('cmp-downloads-range');
        const cmpLikesEl = document.getElementById('cmp-likes-range');

        const windowLabels = {
            '7': 'Last 7 Days',
            '30': 'Last 30 Days',
            '90': 'Last 90 Days',
            'all': 'All Data Available'
        };

        function esc(str) {
            return String(str || '').replace(/[&<>"']/g, function (ch) {
                return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
            });
        }

        function updateActiveButtons() {
            root.querySelectorAll('[data-portfolio-days]').forEach(function (btn) {
                if (btn.disabled) {
                    return;
                }
                const isActive = btn.getAttribute('data-portfolio-days') === currentDays;
                btn.classList.toggle('bg-emerald-500', isActive);
                btn.classList.toggle('text-slate-950', isActive);
                btn.classList.toggle('font-semibold', isActive);
                btn.classList.toggle('bg-slate-800/80', !isActive);
                btn.classList.toggle('text-slate-300', !isActive);
            });

            root.querySelectorAll('[data-portfolio-mode]').forEach(function (btn) {
                const isActive = btn.getAttribute('data-portfolio-mode') === currentMode;
                btn.classList.toggle('bg-slate-700', isActive);
                btn.classList.toggle('text-white', isActive);
                btn.classList.toggle('text-slate-400', !isActive);
            });
        }

        function renderPortfolioChart(data) {
            if (!canvas) {
                return;
            }
            const dates = Array.isArray(data.dates) ? data.dates : [];
            if (dates.length === 0) {
                if (portfolioChart) {
                    portfolioChart.destroy();
                    portfolioChart = null;
                }
                if (emptyEl) {
                    emptyEl.classList.remove('hidden');
                }
                return;
            }
            if (emptyEl) {
                emptyEl.classList.add('hidden');
            }

            const isDaily = currentMode === 'daily';
            const viewsSeries = isDaily ? data.views_delta : data.views_total;
            const downloadsSeries = isDaily ? data.downloads_delta : data.downloads_total;

            const datasets = isDaily
                ? [
                    {
                        type: 'bar',
                        label: 'Daily Views',
                        data: viewsSeries,
                        yAxisID: 'yViews',
                        backgroundColor: 'rgba(52, 211, 153, 0.55)',
                        borderColor: 'rgba(52, 211, 153, 0.95)',
                        borderWidth: 1,
                        borderRadius: 4,
                        order: 2
                    },
                    {
                        type: 'line',
                        label: 'Daily Downloads',
                        data: downloadsSeries,
                        yAxisID: 'yDownloads',
                        borderColor: '#38bdf8',
                        backgroundColor: 'rgba(56, 189, 248, 0.15)',
                        borderWidth: 2,
                        pointRadius: dates.length > 45 ? 1.5 : 3,
                        pointHoverRadius: 5,
                        tension: 0.25,
                        order: 1
                    }
                ]
                : [
                    {
                        type: 'line',
                        label: 'Cumulative Views',
                        data: viewsSeries,
                        yAxisID: 'yViews',
                        borderColor: '#34d399',
                        backgroundColor: 'rgba(52, 211, 153, 0.14)',
                        fill: true,
                        borderWidth: 2.5,
                        pointRadius: dates.length > 45 ? 1.5 : 3,
                        tension: 0.2,
                        order: 2
                    },
                    {
                        type: 'line',
                        label: 'Cumulative Downloads',
                        data: downloadsSeries,
                        yAxisID: 'yDownloads',
                        borderColor: '#38bdf8',
                        backgroundColor: 'rgba(56, 189, 248, 0.1)',
                        borderWidth: 2,
                        pointRadius: dates.length > 45 ? 1.5 : 3,
                        tension: 0.2,
                        order: 1
                    }
                ];

            if (portfolioChart) {
                portfolioChart.destroy();
            }

            const isDashboardDrilldown = root.getAttribute('data-dashboard-drilldown') === '1';

            portfolioChart = new Chart(canvas, {
                data: { labels: dates, datasets: datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    onHover: isDashboardDrilldown
                        ? function (event, elements) {
                            if (event && event.native && event.native.target) {
                                event.native.target.style.cursor = elements.length > 0 ? 'pointer' : 'default';
                            }
                        }
                        : undefined,
                    onClick: isDashboardDrilldown
                        ? function (_event, elements) {
                            if (!elements || elements.length === 0) {
                                return;
                            }
                            const clickedDate = dates[elements[0].index];
                            if (!clickedDate) {
                                return;
                            }
                            const url = new URL(window.location.href);
                            url.searchParams.delete('preset');
                            url.searchParams.set('start', clickedDate);
                            url.searchParams.set('end', clickedDate);
                            window.location.assign(url.toString());
                        }
                        : undefined,
                    plugins: {
                        legend: { labels: { color: '#cbd5e1', boxWidth: 12, usePointStyle: true } },
                        tooltip: {
                            backgroundColor: '#0f172a',
                            borderColor: '#334155',
                            borderWidth: 1,
                            titleColor: '#f8fafc',
                            bodyColor: '#cbd5e1',
                            padding: 10
                        }
                    },
                    scales: {
                        x: { ticks: { color: '#94a3b8', maxTicksLimit: 10 }, grid: { color: 'rgba(51, 65, 85, 0.35)' } },
                        yViews: {
                            type: 'linear',
                            position: 'left',
                            beginAtZero: true,
                            ticks: { color: '#34d399' },
                            grid: { color: 'rgba(51, 65, 85, 0.35)' },
                            title: { display: true, text: isDaily ? 'Daily Views' : 'Cumulative Views', color: '#34d399' }
                        },
                        yDownloads: {
                            type: 'linear',
                            position: 'right',
                            beginAtZero: true,
                            ticks: { color: '#38bdf8' },
                            grid: { drawOnChartArea: false },
                            title: { display: true, text: isDaily ? 'Daily Downloads' : 'Cumulative Downloads', color: '#38bdf8' }
                        }
                    }
                }
            });
        }

        function formatPctBadge(pct) {
            if (pct === null || pct === undefined || Number.isNaN(Number(pct))) {
                return ' <span class="text-slate-500">(&mdash;)</span>';
            }
            const val = Number(pct);
            const sign = val > 0 ? '+' : '';
            const cls = val > 0 ? 'text-emerald-300' : (val < 0 ? 'text-rose-300' : 'text-slate-400');
            return ' <span class="' + cls + '">(' + sign + val.toFixed(1) + '%)</span>';
        }

        function updateSummaryAndDrivers(data) {
            if (data && data.summary) {
                if (metricViews) metricViews.textContent = formatNumber(data.summary.period_views);
                if (metricDownloads) metricDownloads.textContent = formatNumber(data.summary.period_downloads);
                if (metricRate) metricRate.textContent = formatRate(data.summary.period_download_rate);
                if (metricVelocity) metricVelocity.textContent = formatVelocity(data.summary.daily_velocity) + ' / day';
                if (windowLabelEl) windowLabelEl.textContent = windowLabels[data.window] || 'Selected Window';
            }
            if (cmpBox && data && data.range_comparison) {
                const rc = data.range_comparison;
                cmpBox.classList.remove('hidden');
                if (cmpViewsEl) {
                    const gained = Number(rc.views_gained) || 0;
                    const gainedSign = gained >= 0 ? '+' : '';
                    cmpViewsEl.innerHTML = formatNumber(rc.start_views_total) + ' &rarr; ' + formatNumber(rc.end_views_total)
                        + ' <span class="text-slate-400">(' + gainedSign + formatNumber(gained) + ')</span>'
                        + formatPctBadge(rc.views_growth_pct);
                }
                if (cmpDownloadsEl) {
                    const dlGained = Number(rc.downloads_gained) || 0;
                    const dlSign = dlGained >= 0 ? '+' : '';
                    cmpDownloadsEl.innerHTML = formatNumber(rc.start_downloads_total) + ' &rarr; ' + formatNumber(rc.end_downloads_total)
                        + ' <span class="text-slate-400">(' + dlSign + formatNumber(dlGained) + ')</span>'
                        + formatPctBadge(rc.downloads_growth_pct);
                }
                if (cmpLikesEl) {
                    const likesGained = Number(rc.likes_gained) || 0;
                    const likesSign = likesGained >= 0 ? '+' : '';
                    cmpLikesEl.innerHTML = formatNumber(rc.start_likes_total) + ' &rarr; ' + formatNumber(rc.end_likes_total)
                        + ' <span class="text-slate-400">(' + likesSign + formatNumber(likesGained) + ')</span>'
                        + formatPctBadge(rc.likes_growth_pct);
                }
            } else if (cmpBox) {
                cmpBox.classList.add('hidden');
            }
            if (driversTbody && Array.isArray(data.top_drivers)) {
                driversTbody.innerHTML = data.top_drivers.map(function (d) {
                    const title = (d.description && String(d.description).trim() !== '')
                        ? d.description
                        : String(d.slug || '').replace(/-/g, ' ');
                    return '<tr class="hover:bg-slate-800/40 transition group">'
                        + '<td class="py-2.5 pl-4 pr-3"><a href="/photo?id=' + encodeURIComponent(d.photo_id) + '" class="flex items-center gap-3">'
                        + '<img src="' + esc(d.thumb_url) + '" alt="' + esc(title) + '" loading="lazy" class="w-14 h-10 rounded-md object-cover bg-slate-800 shrink-0 ring-1 ring-slate-700/80 group-hover:ring-emerald-400/70 transition">'
                        + '<span class="font-medium text-slate-100 group-hover:text-emerald-300 transition truncate max-w-xs sm:max-w-md">' + esc(title) + '</span></a></td>'
                        + '<td class="py-2.5 px-3 text-right font-semibold text-white tabular-nums">' + formatNumber(d.period_views) + '</td>'
                        + '<td class="py-2.5 px-3 text-right text-slate-200 tabular-nums">' + formatNumber(d.period_downloads) + '</td>'
                        + '<td class="py-2.5 px-3 text-right text-slate-300 tabular-nums">' + formatRate(d.download_rate) + '</td>'
                        + '<td class="py-2.5 pl-3 pr-4 text-right text-emerald-300 tabular-nums">' + (Number(d.share_pct) || 0).toFixed(1) + '%</td>'
                        + '</tr>';
                }).join('');
            }
        }

        function loadPortfolioTrend(days) {
            currentDays = days;
            updateActiveButtons();
            if (loadingEl) loadingEl.classList.remove('hidden');

            const startAttr = root.getAttribute('data-start') || '';
            const endAttr = root.getAttribute('data-end') || '';
            let apiUrl = '/api/portfolio-trend?days=' + encodeURIComponent(days);
            if (startAttr && endAttr) {
                apiUrl += '&start=' + encodeURIComponent(startAttr) + '&end=' + encodeURIComponent(endAttr);
            }

            fetch(apiUrl, { credentials: 'same-origin' })
                .then(function (resp) {
                    if (!resp.ok) throw new Error('HTTP ' + resp.status);
                    return resp.json();
                })
                .then(function (data) {
                    cachedData = data;
                    updateSummaryAndDrivers(data);
                    renderPortfolioChart(data);
                })
                .catch(function () {
                    if (emptyEl) {
                        emptyEl.textContent = 'Unable to load portfolio trend data.';
                        emptyEl.classList.remove('hidden');
                    }
                })
                .finally(function () {
                    if (loadingEl) loadingEl.classList.add('hidden');
                });
        }

        root.querySelectorAll('[data-portfolio-days]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                const days = btn.getAttribute('data-portfolio-days') || '30';
                const url = new URL(window.location.href);
                url.searchParams.set('days', days);
                window.history.replaceState({}, '', url.toString());
                loadPortfolioTrend(days);
            });
        });

        root.querySelectorAll('[data-portfolio-mode]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                currentMode = btn.getAttribute('data-portfolio-mode') || 'daily';
                updateActiveButtons();
                if (cachedData) {
                    renderPortfolioChart(cachedData);
                }
            });
        });

        loadPortfolioTrend(currentDays);
    }

    // Custom Date Range visual calendar picker (greys out days without snapshots)
    function initCustomRangeCalendar() {
        const form = document.getElementById('custom-range-form');
        const container = document.getElementById('custom-range-calendar');
        const startInput = document.getElementById('custom-range-start');
        const endInput = document.getElementById('custom-range-end');
        if (!form || !container || !startInput || !endInput) {
            return;
        }

        let availableDates = [];
        try {
            availableDates = JSON.parse(form.getAttribute('data-available-dates') || '[]');
        } catch (_e) {
            availableDates = [];
        }
        const availableSet = new Set(Array.isArray(availableDates) ? availableDates : []);

        const anchorStr = endInput.value || (availableDates.length > 0 ? availableDates[availableDates.length - 1] : '');
        const now = new Date();
        let viewYear = now.getUTCFullYear();
        let viewMonth = now.getUTCMonth();
        if (/^\d{4}-\d{2}-\d{2}$/.test(anchorStr)) {
            viewYear = parseInt(anchorStr.slice(0, 4), 10);
            viewMonth = parseInt(anchorStr.slice(5, 7), 10) - 1;
        }

        let awaitingEnd = false;
        const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        const dayNames = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];

        function pad2(n) {
            return n < 10 ? '0' + n : String(n);
        }

        function renderCalendar() {
            const firstDow = new Date(Date.UTC(viewYear, viewMonth, 1)).getUTCDay();
            const daysInMonth = new Date(Date.UTC(viewYear, viewMonth + 1, 0)).getUTCDate();
            const sVal = startInput.value || '';
            const eVal = endInput.value || '';

            let html = '<div class="flex items-center justify-between mb-2">'
                + '<button type="button" data-cal-nav="-1" class="px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-300 text-xs" aria-label="Previous month">&larr;</button>'
                + '<span class="text-xs font-semibold text-slate-200">' + monthNames[viewMonth] + ' ' + viewYear + '</span>'
                + '<button type="button" data-cal-nav="1" class="px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-700 text-slate-300 text-xs" aria-label="Next month">&rarr;</button>'
                + '</div>';

            html += '<div class="grid grid-cols-7 gap-1 text-center text-[10px] uppercase text-slate-500 mb-1">';
            dayNames.forEach(function (dn) {
                html += '<div>' + dn + '</div>';
            });
            html += '</div>';

            html += '<div class="grid grid-cols-7 gap-1 text-center text-xs tabular-nums">';
            for (let i = 0; i < firstDow; i++) {
                html += '<div></div>';
            }

            for (let day = 1; day <= daysInMonth; day++) {
                const iso = viewYear + '-' + pad2(viewMonth + 1) + '-' + pad2(day);
                const hasData = availableSet.has(iso);
                const isEndpoint = hasData && (iso === sVal || iso === eVal);
                const inRange = hasData && sVal && eVal && iso > sVal && iso < eVal;

                let cls = 'py-1 rounded text-xs transition ';
                if (!hasData) {
                    cls += 'text-slate-600 opacity-35 cursor-not-allowed';
                } else if (isEndpoint) {
                    cls += 'bg-emerald-500 text-slate-950 font-semibold';
                } else if (inRange) {
                    cls += 'bg-emerald-950/70 text-emerald-200 hover:bg-emerald-900/70';
                } else {
                    cls += 'text-slate-200 hover:bg-slate-800';
                }

                html += '<button type="button" data-cal-date="' + iso + '"'
                    + (!hasData ? ' disabled aria-disabled="true" title="No data recorded"' : '')
                    + ' class="' + cls + '">' + day + '</button>';
            }
            html += '</div>';

            container.innerHTML = html;
        }

        container.addEventListener('click', function (event) {
            const navBtn = event.target.closest('[data-cal-nav]');
            if (navBtn) {
                const delta = parseInt(navBtn.getAttribute('data-cal-nav') || '0', 10);
                viewMonth += delta;
                if (viewMonth < 0) {
                    viewMonth = 11;
                    viewYear--;
                } else if (viewMonth > 11) {
                    viewMonth = 0;
                    viewYear++;
                }
                renderCalendar();
                return;
            }

            const dayBtn = event.target.closest('[data-cal-date]');
            if (!dayBtn || dayBtn.disabled) {
                return;
            }
            const picked = dayBtn.getAttribute('data-cal-date') || '';
            if (!picked) {
                return;
            }

            if (!awaitingEnd) {
                startInput.value = picked;
                endInput.value = picked;
                awaitingEnd = true;
            } else {
                if (picked < startInput.value) {
                    endInput.value = startInput.value;
                    startInput.value = picked;
                } else {
                    endInput.value = picked;
                }
                awaitingEnd = false;
            }
            renderCalendar();
        });

        startInput.addEventListener('change', function () {
            awaitingEnd = false;
            renderCalendar();
        });
        endInput.addEventListener('change', function () {
            awaitingEnd = false;
            renderCalendar();
        });

        renderCalendar();
    }

    // Global viewport-aware tooltip for (i) stat info markers (avoids overflow clipping)
    function initTooltips() {
        const tip = document.createElement('div');
        tip.id = 'ts-tooltip';
        tip.setAttribute('role', 'tooltip');
        tip.className = 'fixed z-[60] hidden pointer-events-none max-w-xs rounded-lg border border-slate-700 bg-slate-900/95 backdrop-blur px-3 py-2 text-xs font-normal normal-case tracking-normal leading-relaxed text-slate-100 shadow-xl shadow-slate-950/80';
        document.body.appendChild(tip);

        let activeTrigger = null;

        function positionTip(trigger) {
            const rect = trigger.getBoundingClientRect();
            const margin = 10;
            tip.style.left = '0px';
            tip.style.top = '0px';
            tip.classList.remove('hidden');

            const tipRect = tip.getBoundingClientRect();
            let left = rect.left + (rect.width / 2) - (tipRect.width / 2);
            left = Math.max(margin, Math.min(window.innerWidth - tipRect.width - margin, left));

            let top = rect.top - tipRect.height - 8;
            if (top < margin) {
                top = rect.bottom + 8;
            }

            tip.style.left = Math.round(left) + 'px';
            tip.style.top = Math.round(top) + 'px';
        }

        function showTip(trigger) {
            const text = trigger.getAttribute('data-tooltip');
            if (!text) {
                return;
            }
            activeTrigger = trigger;
            tip.textContent = text;
            positionTip(trigger);
        }

        function hideTip() {
            activeTrigger = null;
            tip.classList.add('hidden');
        }

        document.addEventListener('mouseover', function (event) {
            const trigger = event.target.closest('[data-tooltip]');
            if (trigger) {
                showTip(trigger);
            }
        });

        document.addEventListener('mouseout', function (event) {
            const trigger = event.target.closest('[data-tooltip]');
            if (trigger && (!event.relatedTarget || !trigger.contains(event.relatedTarget))) {
                hideTip();
            }
        });

        document.addEventListener('focusin', function (event) {
            const trigger = event.target.closest('[data-tooltip]');
            if (trigger) {
                showTip(trigger);
            }
        });

        document.addEventListener('focusout', function (event) {
            if (activeTrigger && event.target === activeTrigger) {
                hideTip();
            }
        });

        document.addEventListener('click', function (event) {
            const trigger = event.target.closest('[data-tooltip]');
            if (trigger) {
                event.preventDefault();
                event.stopPropagation();
                if (activeTrigger === trigger && !tip.classList.contains('hidden')) {
                    hideTip();
                } else {
                    showTip(trigger);
                }
            } else if (activeTrigger) {
                hideTip();
            }
        });

        window.addEventListener('scroll', hideTip, { passive: true });
        window.addEventListener('resize', hideTip, { passive: true });
    }

    function initAll() {
        initTooltips();
        initCustomRangeCalendar();
        if (typeof Chart !== 'undefined') {
            initPhotoDetailCharts();
            initPortfolioCharts();
        } else {
            window.addEventListener('load', function () {
                initPhotoDetailCharts();
                initPortfolioCharts();
            }, { once: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll);
    } else {
        initAll();
    }
})();
