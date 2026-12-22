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

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initTooltips();
            initPhotoDetailCharts();
        });
    } else {
        initTooltips();
        initPhotoDetailCharts();
    }
})();
