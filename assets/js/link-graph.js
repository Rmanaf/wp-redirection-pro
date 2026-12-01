/**
 * Redirection PRO â€” Link Graph dendrogram.
 *
 * Renders the graph as a horizontal dendrogram (D3 v7): pages are drawn as
 * nodes, with shared external destinations represented once and connected
 * from every page that links to them. The viewport can be panned by dragging
 * and zoomed with the mouse wheel. The chart is purely a visualization â€”
 * nodes are not interactive and nothing collapses or expands.
 *
 * The tree data is fetched client-side via admin-ajax.php so the graph
 * screen itself loads instantly with a spinner placeholder. A pre-loader
 * spinner is shown while the request runs, then replaced by the chart (or
 * the empty-state message).
 */
(function (d3) {
    'use strict';

    var data = window.REDIRECTION_PRO_LINK_GRAPH || {};
    var i18n = data.i18n || {};
    var homeUrl = (data.homeUrl || '').replace(/\/$/, '');

    var container = document.querySelector('.rp-link-graph');
    var svg = d3.select('.rp-link-graph__viewport');

    /**
     * Removes the spinner and shows the empty-state message.
     */
    function showEmpty() {
        var existing = container.querySelector('.rp-link-graph__empty');

        if (!existing) {
            var empty = document.createElement('p');
            empty.className = 'rp-link-graph__empty';
            empty.textContent = i18n.empty || '';
            container.appendChild(empty);
        }
    }

    /**
     * Removes the empty-state message (used when switching views).
     */
    function hideEmpty() {
        var existing = container.querySelector('.rp-link-graph__empty');

        if (existing) {
            existing.parentNode.removeChild(existing);
        }
    }

    if (!container) {
        return;
    }

    // ---------------------------------------------------- queue overlay toggle
    // The pie-chart button in the toolbar shows/hides the queue widget card.
    // Kept outside the render pipeline so it works even while loading or
    // when the graph is empty.
    var toggle = container.querySelector('.rp-link-graph__queue-toggle');
    var overlay = container.querySelector('.rp-link-graph__queue-overlay');

    if (toggle && overlay) {
        toggle.addEventListener('click', function () {
            var open = toggle.getAttribute('aria-expanded') === 'true';

            toggle.setAttribute('aria-expanded', open ? 'false' : 'true');
            overlay.classList.toggle('rp-link-graph__queue-overlay--hidden', open);
        });
    }

    // ------------------------------------------------- full-screen toggler
    // Maximizes the graph area to fill the viewport (and back). The D3 tree
    // re-centers itself via the custom 'rp-link-graph-refit' event, which the
    // render function listens for (dispatched after the class swap below).
    var fullscreenToggle = container.querySelector('.rp-link-graph__fullscreen-toggle');

    if (fullscreenToggle) {
        fullscreenToggle.addEventListener('click', function () {
            var on = container.classList.toggle('is-fullscreen');

            fullscreenToggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            fullscreenToggle.setAttribute('aria-label', on
                ? (data.i18nExitFullscreen || 'Exit full screen')
                : (data.i18nEnterFullscreen || 'Enter full screen'));

            // Let the render code re-fit the tree to the new viewport size.
            // rAF so the browser has applied the CSS size change first.
            requestAnimationFrame(function () {
                container.dispatchEvent(new CustomEvent('rp-link-graph-refit'));
            });
        });
    }

    // ------------------------------------------------------------- spinner
    // Shown immediately on page load, removed once the AJAX call resolves.
    var spinner = document.createElement('div');
    spinner.className = 'rp-link-graph__spinner';
    spinner.innerHTML =
        '<span class="rp-link-graph__spinner-circle" aria-hidden="true"></span>' +
        '<span class="rp-link-graph__spinner-label">' + (i18n.loading || 'Loadingâ€¦') + '</span>';
    container.appendChild(spinner);

    /**
     * Removes the spinner and renders the tree (or the empty-state message).
     */
    var lastTree = null;

    function finishLoading(tree) {
        if (spinner && spinner.parentNode) {
            spinner.parentNode.removeChild(spinner);
        }

        lastTree = tree || null;

        if (!tree || !tree.length) {
            showEmpty();
            return;
        }

        render(tree);
    }

    // --------------------------------------------------------------- fetch
    /**
     * Parses the raw response body as JSON, tolerating a UTF-8 BOM (\uFEFF)
     * that some PHP file may emit before the JSON body â€” JSON.parse chokes on
     * that leading character, which previously left the spinner spinning.
     */
    function parseJson(text) {
        return JSON.parse(String(text).replace(/^\uFEFF/, ''));
    }

    fetch(data.ajaxUrl || '/wp-admin/admin-ajax.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            action: 'redirection-pro_link-graph_tree',
            nonce: data.nonce || ''
        })
    })
        .then(function (response) { return response.text(); })
        .then(function (text) { return parseJson(text); })
        .then(function (json) {
            finishLoading(json && json.success ? json.data.tree : []);
        })
        .catch(function () {
            finishLoading([]);
        });

    // ------------------------------------------------------------ renderer
    // Each view is rendered once into its own persistent <g> under the svg;
    // the toggle only flips visibility, so no DOM or zoom handler is ever
    // duplicated.
    var gDendro = null;

    function render(tree) {
            var STATUS_COLORS = {
            pending: '#f0b232',
            error: '#e05252',
            ok: '#43a58d'
        };

        var NODE_W = 170;   // label box width
        var NODE_H = 34;    // label box height
        var GAP_X = 440;    // horizontal distance between levels
        var GAP_Y = 12;     // vertical padding between siblings
        var ROOT_RADIUS = 20;
        var MIN_PAGE_RADIUS = 5;
        var MAX_PAGE_RADIUS = 20;

        var outboundEdges = [];
        var destinations = [];
        var destinationsByUrl = Object.create(null);
        var normalizeUrl = function (url) {
            return String(url || '').replace(/\/+$/, '');
        };

        // Keep external destinations out of the page hierarchy: each target is
        // placed once in a centered column and connected to all source pages.
        var collectDestinations = function (page) {
            var children = page.children || [];
            var retainedChildren = [];

            children.forEach(function (child) {
                if (!child.url && typeof child.status !== 'undefined') {
                    var targetUrl = normalizeUrl(child.name);

                    if (!targetUrl) {
                        retainedChildren.push(child);
                        return;
                    }

                    var destination = destinationsByUrl[targetUrl];
                    if (!destination) {
                        destination = child;
                        destinationsByUrl[targetUrl] = destination;
                        destinations.push(destination);
                    } else if (destination.status === 'pending' && child.status !== 'pending') {
                        destination.status = child.status;
                    }

                    outboundEdges.push({
                        sourceUrl: normalizeUrl(page.url),
                        targetUrl: targetUrl
                    });
                    return;
                }

                collectDestinations(child);
                retainedChildren.push(child);
            });

            page.children = retainedChildren;
        };

        collectDestinations(tree[0]);

        var root = d3.hierarchy(tree[0]);
        var pageNodes = root.descendants();
        var innerPages = pageNodes.filter(function (page) { return page.depth > 0; });
        var connectionCounts = Object.create(null);
        var pageNodesByUrl = Object.create(null);
        var destinationNodesByUrl = Object.create(null);
        var minPageX = Infinity;
        var maxPageX = -Infinity;

        root.each(function (page) {
            connectionCounts[normalizeUrl(page.data.url)] =
                (page.parent ? 1 : 0) + (page.children ? page.children.length : 0);
        });

        outboundEdges.forEach(function (link) {
            connectionCounts[link.sourceUrl] = (connectionCounts[link.sourceUrl] || 0) + 1;
        });

        var pageRadius = function (page) {
            if (page.depth === 0) {
                return ROOT_RADIUS;
            }

            var count = connectionCounts[normalizeUrl(page.data.url)] || 0;
            return Math.min(MAX_PAGE_RADIUS, MIN_PAGE_RADIUS * Math.sqrt(Math.max(count, 1)));
        };

        var packSize = 1000;
        var packedPages = d3.pack()
            .size([packSize, packSize])
            .padding(GAP_Y)
            .radius(function (page) {
                return page.depth ? pageRadius(page.data.page) : 0;
            })(d3.hierarchy({
                children: innerPages.map(function (page) {
                    return { page: page };
                })
            }));

        var cloudRadius = innerPages.length ? packedPages.r : 0;
        var cloudCenterY = NODE_W / 2 + ROOT_RADIUS + GAP_X + cloudRadius;

        root.x = 0;
        root.y = 0;

        packedPages.leaves().forEach(function (packedPage) {
            var page = packedPage.data.page;
            page.x = packedPage.y - packSize / 2;
            page.y = cloudCenterY + packedPage.x - packSize / 2;
        });

        root.each(function (page) {
            pageNodesByUrl[normalizeUrl(page.data.url)] = page;
            minPageX = Math.min(minPageX, page.x);
            maxPageX = Math.max(maxPageX, page.x);
        });

        var pageCenterX = (minPageX + maxPageX) / 2;
        var destinationSpacing = NODE_H + GAP_Y;
        var destinationColumnY = cloudCenterY + cloudRadius + GAP_X;
        var destinationNodes = destinations.map(function (destination, index) {
            var targetUrl = normalizeUrl(destination.name);
            var node = {
                data: destination,
                depth: 1,
                x: pageCenterX + (index - (destinations.length - 1) / 2) * destinationSpacing,
                y: destinationColumnY
            };

            destinationNodesByUrl[targetUrl] = node;
            return node;
        });

        var nodes = pageNodes.concat(destinationNodes);
        var outboundLinks = outboundEdges.map(function (link) {
            return {
                source: pageNodesByUrl[link.sourceUrl],
                target: destinationNodesByUrl[link.targetUrl]
            };
        }).filter(function (link) {
            return link.source && link.target;
        });

        // ------------------------------------------------------------- viewport
        gDendro = svg.append('g');
        var gViewport = gDendro.append('g');   // pan/zoom transform target

        // ------------------------------------------------------- dotted grid
        // A 24Ã—24px cell with a 1px gray dot at its corner, tiled over a huge
        // rect inside the pan/zoom group â€” the grid pans and zooms with the
        // tree (blueprint feel). A single <pattern> keeps the DOM tiny.
        var GRID = 24;

        svg.append('defs')            .append('pattern')
            .attr('id', 'rp-link-graph-grid')
            .attr('width', GRID)
            .attr('height', GRID)
            .attr('patternUnits', 'userSpaceOnUse')
            .append('circle')
            .attr('cx', 0)
            .attr('cy', 0)
            .attr('r', 1)
            .attr('fill', '#d0d0d4');

        // Start far off-screen on every side so panning never reveals an edge.
        var MARGIN = 20000;

        gViewport.append('rect')
            .attr('class', 'rp-link-graph__grid')
            .attr('x', -MARGIN)
            .attr('y', -MARGIN)
            .attr('width', MARGIN * 2)
            .attr('height', MARGIN * 2)
            .attr('fill', 'url(#rp-link-graph-grid)');

        var gLinks = gViewport.append('g');   // dendrogram wires (drawn under nodes)
        var gNodes = gViewport.append('g');   // page bubbles and destination labels

        // -------------------------------------------------------------- zooming
        var zoom = d3.zoom()
            .scaleExtent([0.2, 2.5])
            .on('zoom', function (event) {
                gViewport.attr('transform', event.transform);
            });

        svg.call(zoom)
            .on('dblclick.zoom', null);

        // --------------------------------------------------------------- curves
        // Horizontal bezier between two layout points. Layout coordinates are in
        // (x = vertical, y = horizontal) space for a left-to-right dendrogram.
        var diagonal = function (s, t) {
            var sourceY = s.y + (s.data.url ? NODE_W / 2 + pageRadius(s) : NODE_W);
            var targetY = t.y + (t.data.url ? NODE_W / 2 - pageRadius(t) : 0);
            var midY = (sourceY + targetY) / 2;
            return 'M' + sourceY + ',' + s.x
                + 'C' + midY + ',' + s.x
                + ' ' + midY + ',' + t.x
                + ' ' + targetY + ',' + t.x;
        };

        // Refit is exposed as a custom DOM event so the full-screen toggle can
        // re-center the tree after the viewport changes size.
        var fit = function () {
            var height = svg.node().clientHeight || 640;
            svg.attr('height', height); // Avoid a bare <svg> height="auto" console error.
            var min = Infinity, max = -Infinity;
            nodes.forEach(function (d) {
                if (d.x < min) min = d.x;
                if (d.x > max) max = d.x;
            });
            var offsetY = height / 2 - (min + max) / 2;
            var initialTransform = d3.zoomIdentity.translate(12, offsetY);
            gViewport.attr('transform', initialTransform);
            svg.call(zoom.transform, initialTransform);
        };

        fit();

        container.addEventListener('rp-link-graph-refit', fit);

        // ----------------------------------------------------------------- links
        var graphLinks = root.links().concat(outboundLinks);
        var link = gLinks.selectAll('path.rp-link-graph__link')
            .data(graphLinks)
            .enter().append('path')
            .attr('class', function (d) {
                return 'rp-link-graph__link' + (d.target.depth > 0 && !d.target.data.url
                    ? ' rp-link-graph__link--' + (d.target.data.status || 'ok')
                    : '');
            })
            .attr('d', function (d) {
                return diagonal(d.source, d.target);
            });

        // ----------------------------------------------------------------- nodes
        var node = gNodes.selectAll('g.rp-link-graph__node')
            .data(nodes)
            .enter().append('g')
            .attr('class', function (d) {
                return 'rp-link-graph__node' + (d.depth === 0 ? ' rp-link-graph__node--home' : '')
                    + (d.depth > 0 && d.data.url ? ' rp-link-graph__node--page' : '')
                    + (!d.data.url && d.depth > 0 ? ' rp-link-graph__node--link' : '');
            })
            .attr('transform', function (d) {
                return 'translate(' + d.y + ',' + d.x + ')';
            });

        node.filter(function (d) { return !d.data.url; })
            .append('rect')
            .attr('width', NODE_W)
            .attr('height', NODE_H)
            .attr('x', 0)
            .attr('y', -NODE_H / 2)
            .attr('rx', 6)
            .attr('ry', 6);

        node.filter(function (d) { return d.data.url; })
            .append('circle')
            .attr('class', 'rp-link-graph__bubble')
            .attr('cx', NODE_W / 2)
            .attr('cy', 0)
            .attr('r', pageRadius);

        node.filter(function (d) { return d.depth === 0; })
            .append('path')
            .attr('class', 'rp-link-graph__home-icon')
            .attr('d', 'M77,0 L85,-7 L93,0 M79,-1 V8 H91 V-1 M83,8 V3 H87 V8');

        /**
         * Shortens a node label: internal URLs lose the site root, which is
         * replaced by "~/" (e.g. "https://root.local/blog/post-a" becomes
         * "~/blog/post-a"), so more of the path fits in the label box.
         * External URLs are left untouched.
         */
        var shorten = function (label) {
            if (homeUrl && label.indexOf(homeUrl) === 0) {
                label = '~/' + label.slice(homeUrl.length).replace(/^\//, '');
            }
            return label;
        };

        node.filter(function (d) { return !d.data.url; })
            .append('text')
            .attr('dy', '0.32em')
            .attr('x', 10)
            .text(function (d) {
                var label = shorten(d.data.name || '');
                return label.length > 26 ? label.slice(0, 25) + 'â€¦' : label;
            });

        // Status badge on outgoing-link nodes.
        node.filter(function (d) { return d.depth > 0 && !d.data.url; })
            .append('circle')
            .attr('class', function (d) {
                return 'rp-link-graph__dot rp-link-graph__dot--' + (d.data.status || 'ok');
            })
            .attr('cx', NODE_W - 12)
            .attr('cy', 0)
            .attr('r', 5);

        var tooltip = document.createElement('div');
        tooltip.className = 'rp-link-graph__tooltip';
        tooltip.setAttribute('role', 'tooltip');
        tooltip.setAttribute('aria-hidden', 'true');
        tooltip.dir = 'auto';
        container.appendChild(tooltip);

        var tooltipText = function (d) {
            if (d.data.url) {
                return d.depth === 0 ? (d.data.name || d.data.url) : shorten(d.data.url);
            }

            var status = d.data.status || 'ok';
            var statusLabel = status === 'ok'
                ? (i18n.ok || 'OK')
                : status === 'pending'
                    ? (i18n.pending || 'Pending')
                    : (i18n.error || 'Error');

            return (d.data.name || '') + '\n' + statusLabel;
        };

        var positionTooltip = function (event) {
            var bounds = container.getBoundingClientRect();
            var left = event.clientX - bounds.left + 12;
            var top = event.clientY - bounds.top - tooltip.offsetHeight - 12;

            if (top < 8) {
                top = event.clientY - bounds.top + 16;
            }

            left = Math.max(8, Math.min(left, bounds.width - tooltip.offsetWidth - 8));
            top = Math.max(8, Math.min(top, bounds.height - tooltip.offsetHeight - 8));

            tooltip.style.left = left + 'px';
            tooltip.style.top = top + 'px';
        };

        node
            .on('pointerenter.rp-link-graph-tooltip', function (event, d) {
                tooltip.textContent = tooltipText(d);
                tooltip.classList.add('is-visible');
                tooltip.setAttribute('aria-hidden', 'false');
                positionTooltip(event);
            })
            .on('pointermove.rp-link-graph-tooltip', positionTooltip)
            .on('pointerleave.rp-link-graph-tooltip', function () {
                tooltip.classList.remove('is-visible');
                tooltip.setAttribute('aria-hidden', 'true');
            });

        var clearHighlight = function () {
            node.classed('is-dimmed', false);
            link.classed('is-dimmed', false);
        };

        var highlightConnections = function (selected) {
            if (selected.depth === 0) {
                clearHighlight();
                return;
            }

            var connectedNodes = [selected];

            link.classed('is-dimmed', function (edge) {
                var connected = edge.source === selected || edge.target === selected;

                if (connected) {
                    if (connectedNodes.indexOf(edge.source) === -1) {
                        connectedNodes.push(edge.source);
                    }
                    if (connectedNodes.indexOf(edge.target) === -1) {
                        connectedNodes.push(edge.target);
                    }
                }

                return !connected;
            });

            node.classed('is-dimmed', function (candidate) {
                return connectedNodes.indexOf(candidate) === -1;
            });
        };

        node
            .on('pointerenter.rp-link-graph-highlight', function (event, d) {
                highlightConnections(d);
            })
            .on('pointerleave.rp-link-graph-highlight', clearHighlight);
    }

    // ------------------------------------------------- inbound edge bundling
    // The inbound view renders the internal link mesh as a hierarchical edge
    // bundling chart: pages are laid out on a circle and each internal link
    // is drawn as a curved ribbon between them. D3's cluster layout puts the
    // leaves on the circle; the ribbon path is a quadratic bezier through the
    // circle center with a bulge proportional to the arc distance.
    var inboundGraph = null;   // {nodes, links} once fetched
    var gInbound = null;       // persistent <g> for the bundling view

    /**
     * Fetches the inbound graph once, caches it, then delegates to the
     * renderer. Repeated toggles are instant (no re-fetch).
     */
    function loadInbound() {
        hideEmpty();

        if (gInbound) {
            gInbound.style('display', null);
            if (gDendro) {
                gDendro.style('display', 'none');
            }
            return;
        }

        var inboundSpinner = document.createElement('div');
        inboundSpinner.className = 'rp-link-graph__spinner';
        inboundSpinner.innerHTML =
            '<span class="rp-link-graph__spinner-circle" aria-hidden="true"></span>' +
            '<span class="rp-link-graph__spinner-label">' + (i18n.loading || 'Loading…') + '</span>';
        container.appendChild(inboundSpinner);

        fetch(data.ajaxUrl || '/wp-admin/admin-ajax.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action: 'redirection-pro_link-graph_inbound',
                nonce: data.nonce || ''
            })
        })
            .then(function (response) { return response.text(); })
            .then(function (text) { return parseJson(text); })
            .then(function (json) {
                if (inboundSpinner.parentNode) {
                    inboundSpinner.parentNode.removeChild(inboundSpinner);
                }

                inboundGraph = (json && json.success) ? (json.data.graph || null) : null;
                renderInbound(inboundGraph);
            })
            .catch(function () {
                if (inboundSpinner.parentNode) {
                    inboundSpinner.parentNode.removeChild(inboundSpinner);
                }

                showEmpty();
            });
    }

    /**
     * Renders the inbound edge bundling chart once into its own persistent
     * group. The dendrogram group is hidden while this view is active.
     */
    function renderInbound(graph) {
        if (gDendro) {
            gDendro.style('display', 'none');
        }

        if (!graph || !graph.nodes || !graph.nodes.length || !graph.links || !graph.links.length) {
            showEmpty();
            return;
        }

        gInbound = svg.append('g');
        var gRoot = gInbound.append('g');

        var size = Math.min(svg.node().clientWidth || 960, svg.node().clientHeight || 640);
        var radius = size / 2 - 60;

        var cluster = d3.cluster().size([2 * Math.PI, radius]);

        // The bundling layout expects a hierarchy; a flat node list becomes
        // a single-level hierarchy where every page is a leaf on the circle.
        var root = d3.hierarchy({ children: graph.nodes.map(function (n) { return { id: n.id, label: n.label }; }) })
            .sum(function () { return 1; })
            .sort(function (a, b) { return (a.data.id || '').localeCompare(b.data.id || ''); });

        cluster(root);

        var leaves = root.leaves();
        var byId = {};

        leaves.forEach(function (leaf) {
            byId[leaf.data.id] = leaf;
        });

        var cartesian = function (angle, r) {
            return [r * Math.sin(angle), -r * Math.cos(angle)];
        };

        // ------------------------------------------------------------- edges
        // Quadratic bezier bulging toward the center — the classic edge
        // bundling trick for radial layouts.
        var ribbon = function (s, t) {
            var a = cartesian(s.x, s.y);
            var b = cartesian(t.x, t.y);
            var mx = (a[0] + b[0]) / 2;
            var my = (a[1] + b[1]) / 2;
            // Pull the control point toward the center proportionally to how
            // far apart the two spokes are (closer nodes bundle tighter).
            var k = 0.6;
            var cxp = mx + (0 - mx) * k;
            var cyp = my + (0 - my) * k;
            return 'M' + a[0] + ',' + a[1] + 'Q' + cxp + ',' + cyp + ' ' + b[0] + ',' + b[1];
        };

        var gEdges = gRoot.append('g');
        var gLabels = gRoot.append('g');

        gEdges.selectAll('path')
            .data(graph.links.filter(function (l) { return byId[l.source] && byId[l.target]; }))
            .enter().append('path')
            .attr('class', 'rp-link-graph__ribbon')
            .attr('d', function (d) {
                return ribbon(byId[d.source], byId[d.target]);
            });

        // ------------------------------------------------------------ labels
        var label = gLabels.selectAll('g')
            .data(leaves)
            .enter().append('g')
            .attr('class', 'rp-link-graph__bundle-label')
            .attr('transform', function (d) {
                var p = cartesian(d.x, d.y);
                return 'translate(' + p[0] + ',' + p[1] + ')';
            });

        label.append('circle')
            .attr('r', 3)
            .attr('class', 'rp-link-graph__bundle-dot');

        label.append('text')
            .attr('dy', '0.32em')
            .attr('transform', function (d) {
                // Flip labels on the left half so they never render upside down.
                var deg = d.x * 180 / Math.PI;
                var flip = (d.x > Math.PI / 2 && d.x < 3 * Math.PI / 2);
                return 'rotate(' + (flip ? deg + 180 : deg) + ')' +
                    'translate(' + (flip ? -8 : 8) + ',0)';
            })
            .attr('text-anchor', function (d) {
                return (d.x > Math.PI / 2 && d.x < 3 * Math.PI / 2) ? 'end' : 'start';
            })
            .text(function (d) {
                var label = d.data.label || d.data.id || '';
                return label.length > 34 ? label.slice(0, 33) + '…' : label;
            });

        // Center the chart; re-centered on full-screen refit events.
        var fitInbound = function () {
            var w = svg.node().clientWidth || 960;
            var h = svg.node().clientHeight || 640;
            gRoot.attr('transform', 'translate(' + (w / 2) + ',' + (h / 2) + ')');
        };

        fitInbound();

        container.addEventListener('rp-link-graph-refit', fitInbound);
    }

    // ------------------------------------------------------ view toggling
    var btnOutbound = container.querySelector('.rp-link-graph__view-btn--outbound');
    var btnInbound = container.querySelector('.rp-link-graph__view-btn--inbound');

    /**
     * Marks one button active and the other inactive, then switches the
     * visible view. Both views are persistent, so switching back and forth
     * is instant.
     */
    function setView(view) {
        var outboundActive = view === 'outbound';

        btnOutbound.classList.toggle('is-active', outboundActive);
        btnOutbound.setAttribute('aria-pressed', outboundActive ? 'true' : 'false');
        btnInbound.classList.toggle('is-active', !outboundActive);
        btnInbound.setAttribute('aria-pressed', outboundActive ? 'false' : 'true');

        if (outboundActive) {
            hideEmpty();

            if (gInbound) {
                gInbound.style('display', 'none');
            }

            if (gDendro) {
                gDendro.style('display', null);
            } else {
                showEmpty(); // The outbound tree was empty at load.
            }
        } else {
            loadInbound();
        }
    }

    if (btnOutbound && btnInbound) {
        btnOutbound.addEventListener('click', function () { setView('outbound'); });
        btnInbound.addEventListener('click', function () { setView('inbound'); });
    }
})(window.d3);
