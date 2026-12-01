/**
 * Redirection PRO — Queue dashboard widget.
 *
 * Renders a clean donut chart (D3 v7) of queue item statuses.
 * Data is injected by PHP via `window.rpQueueWidgetData`.
 */
(function ($) {
    'use strict';

    var container = document.querySelector('.rp-queue-widget');

    if (!container) {
        return;
    }

    var svg = d3.select(container).select('svg.rp-queue-widget__chart');

    if (svg.empty()) {
        return;
    }

    // Status colors and labels, keyed by bucket name.
    var colors = {
        pending: '#f0b232',
        error:   '#e05252',
        ok:      '#43a58d'
    };

    var labels = (window.REDIRECTION_PRO_QUEUE_WIDGET && window.REDIRECTION_PRO_QUEUE_WIDGET.i18n) || {};

    // Build the data array from the payload injected by PHP.
    var payload = window.rpQueueWidgetData || { counts: {}, total: 0 };

    var data = Object.keys(payload.counts || {}).map(function (key) {
        return {
            key:   key,
            label: (labels[key] || key),
            value: parseInt(payload.counts[key], 10) || 0
        };
    });

    data = data.filter(function (d) { return d.value > 0; });

    if (!data.length) {
        return;
    }

    // ---------------------------------------------------------------- layout
    var width  = 220;
    var height = 220;
    var radius = Math.min(width, height) / 2;
    var donutWidth = 34;

    svg
        .attr('viewBox', '0 0 ' + width + ' ' + height)
        .attr('width', '100%')
        .attr('height', 'auto');

    var g = svg
        .append('g')
        .attr('transform', 'translate(' + width / 2 + ',' + height / 2 + ')');

    var pie = d3.pie()
        .value(function (d) { return d.value; })
        .sort(null)
        .padAngle(0.015);

    var arc = d3.arc()
        .innerRadius(radius - donutWidth)
        .outerRadius(radius - 2)
        .cornerRadius(3);

    // ---------------------------------------------------------------- draw
    var arcs = g.selectAll('path')
        .data(pie(data))
        .enter()
        .append('path')
        .attr('fill', function (d) { return colors[d.data.key] || '#a7aaad'; })
        .attr('stroke', '#ffffff')
        .attr('stroke-width', 1);

    arcs.append('title')
        .text(function (d) {
            return d.data.label + ': ' + d.data.value;
        });

    // Animate the sweep on load.
    arcs
        .each(function (d) {
            d._current = { startAngle: 0, endAngle: 0 };
        })
        .transition()
        .duration(750)
        .ease(d3.easeCubicOut)
        .attrTween('d', function (d) {
            var interpolate = d3.interpolate(d._current, d);

            return function (t) {
                return arc(interpolate(t));
            };
        });
})(window.jQuery);
