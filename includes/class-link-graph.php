<?php

namespace RedirectionPro;

/**
 * LinkGraph Class
 *
 * Builds a hierarchical link-graph tree (home page → child pages) enriched
 * with each page's outgoing external links and their queue statuses (pending
 * / error / ok). The resulting tree is consumed by the D3 dendrogram on the
 * plugin's Link Graph tab.
 *
 * @package RedirectionPro
 * @since 1.1.0
 * @final
 */
final class LinkGraph extends SingletonClass
{

    private static $_instance = null;
    private static $_httpHandler = null;
    private static $_optionsInstance = null;

    /** D3 library version bundled in assets/libs/d3. */
    private const D3_VERSION = '7.9.0';

    /**
     * Private constructor. Use create() instead.
     *
     * @since 1.1.0
     *
     * @param AsyncHttpAgent $httpHandler The async HTTP agent instance.
     */
    private function __construct($httpHandler, $optionsInstance)
    {
        self::$_httpHandler = $httpHandler;
        self::$_optionsInstance = $optionsInstance;
    }

    /**
     * Factory method for creating or retrieving the LinkGraph instance.
     *
     * @since 1.1.0
     *
     * @param mixed ...$args The AsyncHttpAgent instance.
     * @return LinkGraph The created or existing instance.
     */
    public static function create(...$args)
    {
        if ((count($args) > 1) && is_null(self::$_instance) && ($args[0] instanceof AsyncHttpAgent) && ($args[1] instanceof Options)) {
            self::$_instance = new self($args[0], $args[1]);

            self::$_instance->_init();

            return self::$_instance;
        } else {
            wp_die('Creating an instance requires a secret handshake and a password only known to penguins.');
        }
    }

    /**
     * Initializes the class: registers the Link Graph admin page and its assets.
     *
     * @since 1.1.0
     */
    private function _init()
    {
        add_action('admin_menu', array($this, '_register_page'));
        add_action('admin_enqueue_scripts', array($this, '_enqueue_scripts'));

        // AJAX endpoint: the dendrogram data is fetched client-side so the
        // graph screen itself loads instantly with a spinner placeholder.
        add_action('wp_ajax_redirection-pro_link-graph_tree', array($this, '_ajax_tree'));
        add_action('wp_ajax_redirection-pro_link-graph_inbound', array($this, '_ajax_inbound'));
    }

    /**
     * AJAX handler returning the link graph tree as JSON.
     *
     * @since 1.1.2
     * @access private
     */
    public function _ajax_tree()
    {
        check_ajax_referer('redirection-pro_link-graph', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => esc_html__('You are not allowed to do that.', 'redirection-pro')), 403);
        }

        // Some PHP file somewhere (another plugin, the theme) may have already
        // flushed a UTF-8 BOM into the output buffer. Any byte before the JSON
        // body breaks JSON parsing on the client, so discard it here.
        while (ob_get_length()) {
            ob_end_clean();
        }

        wp_send_json_success(array(
            'tree' => $this->_build_tree(),
        ));
    }

    /**
     * AJAX endpoint for the inbound (internal link mesh) graph.
     *
     * @since 1.3.0
     * @access private
     */
    public function _ajax_inbound()
    {
        check_ajax_referer('redirection-pro_link-graph', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => esc_html__('You are not allowed to do that.', 'redirection-pro')), 403);
        }

        while (ob_get_length()) {
            ob_end_clean();
        }

        wp_send_json_success(array(
            'graph' => self::_build_inbound_graph(),
        ));
    }

    /**
     * Builds the inbound link mesh consumed by the hierarchical edge
     * bundling chart: every page that participates in at least one internal
     * cross-link becomes a node, and every inbound edge becomes a
     * (source, target) link between two node ids.
     *
     * @since 1.3.0
     * @access private
     *
     * @return array array('nodes' => array(id, label), 'links' => array(source, target)).
     */
    private static function _build_inbound_graph()
    {
        $nodes = array();
        $links = array();

        foreach (LinkGraphEdges::all() as $edge) {
            if (!isset($edge['kind']) || LinkGraphEdges::KIND_INBOUND !== $edge['kind']) {
                continue; // Outbound edges belong to the dendrogram.
            }

            $source = untrailingslashit((string) $edge['from']);
            $target = untrailingslashit((string) $edge['to']);

            if ('' === $source || '' === $target || $source === $target) {
                continue; // Malformed or self-referencing edge.
            }

            foreach (array($source, $target) as $url) {
                if (!isset($nodes[$url])) {
                    $nodes[$url] = array(
                        'id'    => $url,
                        'label' => self::_shorten_label($url),
                    );
                }
            }

            $links[] = array(
                'source' => $source,
                'target' => $target,
            );
        }

        return array(
            'nodes' => array_values($nodes),
            'links' => $links,
        );
    }

    /**
     * Shortens an internal URL for chart labels: the site root is replaced
     * by "~/" so more of the path fits (same convention as the dendrogram).
     *
     * @since 1.3.0
     * @access private
     *
     * @param string $url Absolute URL.
     * @return string Shortened label.
     */
    private static function _shorten_label($url)
    {
        $home = untrailingslashit(home_url('/'));

        if ($home && strpos($url, $home) === 0) {
            return '~/' . ltrim(substr($url, strlen($home)), '/');
        }

        return $url;
    }

    /**
     * Registers the Link Graph admin page as a sibling of the settings/queue pages.
     *
     * @since 1.1.0
     * @access private
     */
    public function _register_page()
    {
        add_submenu_page(
            'redirection-pro-settings',
            esc_html__('Redirection PRO — Link Graph', 'redirection-pro'),
            esc_html__('Link Graph', 'redirection-pro'),
            'manage_options',
            'redirection-pro-link-graph',
            array($this, '_render_page')
        );
    }

    /**
     * Enqueues D3 and the link graph dendrogram assets only on the graph screen.
     *
     * @since 1.1.0
     * @access private
     */
    public function _enqueue_scripts()
    {
        $screen = get_current_screen();

        // Note: the parent page is registered via add_options_page(), so the
        // screen id is prefixed with 'admin_page_' (not 'settings_page_').
        if (!$screen || 'admin_page_redirection-pro-link-graph' !== $screen->id || !current_user_can('manage_options')) {
            return;
        }

        wp_enqueue_script(
            'redirection-pro-d3',
            REDIRECTION_PRO_URL . '/assets/libs/d3/dist/d3.min.js',
            array(),
            self::D3_VERSION,
            true
        );

        wp_enqueue_script(
            'redirection-pro-link-graph',
            REDIRECTION_PRO_URL . '/assets/js/link-graph.js',
            array('redirection-pro-d3'),
            '1.2.5',
            true
        );

        wp_localize_script('redirection-pro-link-graph', 'REDIRECTION_PRO_LINK_GRAPH', array(
            'ajaxUrl'  => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('redirection-pro_link-graph'),
            'homeUrl'  => untrailingslashit(home_url('/')), // Used client-side to shorten node labels to "~/path".
            'tree'     => null, // Fetched client-side via AJAX (see link-graph.js).
            'i18n'     => array(
                'loading' => esc_html__('Loading link graph…', 'redirection-pro'),
                'empty'   => esc_html__('The link graph is empty. Publish some pages first.', 'redirection-pro'),
                'pending' => esc_html__('Pending', 'redirection-pro'),
                'error'   => esc_html__('Error', 'redirection-pro'),
                'ok'      => esc_html__('OK', 'redirection-pro'),
                'links'   => esc_html__('outgoing links', 'redirection-pro'),
            ),
        ));

        wp_enqueue_style(
            'redirection-pro-link-graph',
            REDIRECTION_PRO_URL . '/assets/css/link-graph.css',
            array(),
            '1.2.4'
        );
    }

    /**
     * Normalizes a queue status into one of the three chart buckets.
     *
     * @since 1.1.0
     * @access private
     *
     * @param string|int $status The raw queue item status.
     * @return string One of 'pending', 'error', 'ok'.
     */
    private static function _normalize_status($status)
    {
        if ($status === 'pending') {
            return 'pending';
        }

        if ($status === 'error' || ((int) $status >= 400 && (int) $status < 600)) {
            return 'error';
        }

        return 'ok';
    }

    /**
     * Fetches the site's sitemap.xml and returns the list of page URLs it contains.
     *
     * Handles both flat urlset sitemaps and sitemap indexes (child <loc> entries
     * pointing at further sitemaps are followed one level deep). Results are
     * cached in a transient for 12 hours.
     *
     * @since 1.1.1
     * @access private
     *
     * @return array Flat list of absolute page URLs from the sitemap.
     */
    private static function _get_sitemap_urls()
    {
        // The list of post types below is part of the cache key so changing the
        // setting immediately yields fresh URLs.
        $postTypes = self::_get_post_types();
        $cacheKey  = 'redirection-pro_link-graph-urls_' . md5(implode(',', $postTypes));
        $cached    = get_transient($cacheKey);

        if (is_array($cached)) {
            return $cached;
        }

        $postTypes = self::_get_post_types();
        $xml       = self::_fetch_sitemap_xml();
        $urls      = array();

        if (null === $xml) {
            // Loopback HTTP can be flaky on some local stacks — fall back to
            // building the URL list straight from the posts table.
            $urls = self::_get_post_type_urls($postTypes);

            $urls = array_values(array_unique($urls));
            set_transient($cacheKey, $urls, 5 * MINUTE_IN_SECONDS);
            return $urls;
        }

        $isIndex = isset($xml->sitemap);

        if ($isIndex) {
            // Sitemap index: follow each child sitemap one level deep.
            foreach ($xml->sitemap as $child) {
                $loc = trim((string) $child->loc);

                if ('' === $loc) {
                    continue;
                }

                // Skip child sitemaps whose post type is not in the allowed list.
                if (self::_child_post_type($loc) !== '' && !in_array(self::_child_post_type($loc), $postTypes, true)) {
                    continue;
                }

                $childResponse = wp_remote_get($loc, array('timeout' => 15));

                if (is_wp_error($childResponse) || wp_remote_retrieve_response_code($childResponse) !== 200) {
                    continue;
                }

                $childXml = self::_parse_sitemap_xml(wp_remote_retrieve_body($childResponse));

                if (null !== $childXml && isset($childXml->url)) {
                    foreach ($childXml->url as $entry) {
                        $loc = trim((string) $entry->loc);
                        if ('' !== $loc) {
                            $urls[] = $loc;
                        }
                    }
                }
            }
        } elseif (isset($xml->url)) {
            foreach ($xml->url as $entry) {
                $loc = trim((string) $entry->loc);
                if ('' !== $loc) {
                    $urls[] = $loc;
                }
            }
        }

        $urls = array_values(array_unique(array_merge($urls, self::_get_post_type_urls($postTypes))));

        set_transient($cacheKey, $urls, 12 * HOUR_IN_SECONDS);

        return $urls;
    }

    /**
     * Builds permalink URLs directly from the posts table.
     *
     * Fallback for when the site's own sitemap.xml cannot be fetched over
     * loopback HTTP (common on local dev stacks).
     *
     * @since 1.1.4
     * @access private
     *
     * @param array $postTypes Post type slugs to include.
     * @return array Flat list of absolute permalink URLs.
     */
    private static function _get_post_type_urls($postTypes)
    {
        $posts = get_posts(array(
            'post_type'              => $postTypes,
            'post_status'            => 'publish',
            'numberposts'            => -1,
            'fields'                 => 'ids',
            'suppress_filters'       => false,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));

        $urls = array();

        foreach ($posts as $postId) {
            $permalink = get_permalink($postId);

            if (is_string($permalink) && '' !== $permalink) {
                $urls[] = $permalink;
            }
        }

        return $urls;
    }

    /**
     * Fetches and parses the site's sitemap.
     *
     * Tries /sitemap.xml first (SEO plugins), then falls back to WordPress
     * Core's /wp-sitemap.xml, which is where the sitemap actually lives on
     * stock installs — a wrong location was a common cause of an empty tree.
     *
     * @since 1.1.3
     * @access private
     *
     * @return SimpleXMLElement|null The parsed sitemap, or null on failure.
     */
    private static function _fetch_sitemap_xml()
    {
        foreach (array('/sitemap.xml', '/wp-sitemap.xml') as $candidate) {
            $response = wp_remote_get(home_url($candidate), array('timeout' => 15));

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }

            $xml = self::_parse_sitemap_xml(wp_remote_retrieve_body($response));

            if (null !== $xml) {
                return $xml;
            }
        }

        return null;
    }

    /**
     * Parses sitemap XML, tolerating a UTF-8 BOM (simplexml chokes on it).
     *
     * @since 1.1.3
     * @access private
     *
     * @param string $body The raw XML body.
     * @return SimpleXMLElement|null The parsed XML, or null on failure.
     */
    private static function _parse_sitemap_xml($body)
    {
        $body = preg_replace('/^\xEF\xBB\xBF/', '', (string) $body);

        if ('' === trim($body)) {
            return null;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.fetching_remote -- local site XML.
        $xml = simplexml_load_string($body);

        return (false === $xml) ? null : $xml;
    }

    /**
     * Returns the post types configured for the sitemap (from settings).
     *
     * Defaults to post and page. Invalid slugs are dropped.
     *
     * @since 1.1.2
     * @access private
     *
     * @return array List of post type slugs.
     */
    private static function _get_post_types()
    {
        $options  = self::$_optionsInstance ? self::$_optionsInstance->get_options() : array();
        $raw      = isset($options['sitemap_post_types']) ? (string) $options['sitemap_post_types'] : 'post,page';
        $allowed  = get_post_types(array('public' => true), 'names');

        $types = array_filter(array_map(function ($slug) use ($allowed) {
            $slug = strtolower(sanitize_key(trim($slug)));

            return in_array($slug, $allowed, true) ? $slug : '';
        }, explode(',', $raw)));

        $types = array_values(array_unique($types));

        // Always include the two defaults as the base targets.
        $types = array_merge(array('post', 'page'), $types);

        return array_values(array_unique($types));
    }

    /**
     * Guesses the post type slug a sitemap index child URL belongs to.
     *
     * WordPress Core names its child sitemaps e.g. wp-sitemap-posts-post-1.xml
     * or wp-sitemap-posts-page-1.xml. Returns '' when it cannot be determined
     * (third-party sitemaps), in which case the URL is always kept.
     *
     * @since 1.1.2
     * @access private
     *
     * @param string $loc The child sitemap URL.
     * @return string The post type slug, or '' if unknown.
     */
    private static function _child_post_type($loc)
    {
        if (preg_match('/wp-sitemap-posts-([a-z0-9_-]+)-\d+\.xml/i', (string) $loc, $m)) {
            return $m[1];
        }

        return '';
    }

    /**
     * Builds the outgoing-links payload for a sitemap page, grouped by status.
     *
     * Reads the edge map (recorded at link-detection time) so a link that
     * appears on multiple pages shows up under EVERY page linking to it.
     * The queue alone cannot provide this — it stores one record per
     * destination URL, keyed by that destination only.
     *
     * @since 1.2.0
     * @access private
     *
     * @param string $pageUrl The page URL from the sitemap.
     * @return array List of link nodes: array('name' => to, 'status' => ...).
     */
    private static function _get_page_links($pageUrl)
    {
        $links = array();

        foreach (LinkGraphEdges::for_page($pageUrl) as $edge) {
            $links[] = array(
                'name'   => (string) $edge['to'],
                'status' => self::_normalize_status($edge['status']),
            );
        }

        // Edges attach directly to the page node — no wrapper level.
        return $links;
    }

    /**
     * Builds the full link graph tree consumed by the dendrogram.
     *
     * Structure:
     *   home (site name, exactly one root)
     *     └─ graph pages (labeled with the exact permalink from sitemap.xml)
     *          └─ outgoing links (with status)
     *
     * @since 1.1.0
     * @access private
     *
     * @return array The tree as a nested array.
     */
    private function _build_tree()
    {
        $urls = self::_get_sitemap_urls();

        if (empty($urls)) {
            return array();
        }

        // Map of URL path → its tree node. The sitemap is a flat list, so the
        // hierarchy is derived from the URL path segments (e.g. /blog/post-a
        // nests under /blog when a matching sitemap entry exists).
        $nodes = array();

        foreach ($urls as $url) {
            $path = wp_parse_url($url, PHP_URL_PATH);
            $path = is_string($path) ? trim($path, '/') : '';

            // The homepage entry becomes the tree root below — never a page node.
            if ('' === $path) {
                continue;
            }

            // Use the exact permalink as printed in sitemap.xml as the node label.
            $nodes[$path] = array(
                'name'     => $url,
                'url'      => $url,
                'children' => self::_get_page_links($url),
            );
        }

        // Exactly one root: the site home. Every top-level page nests under it.
        // Queue items recorded on the homepage (`from` = site URL) attach to
        // the root node so they are not silently dropped.
        $homeUrl = untrailingslashit(home_url('/'));

        $home = array(
            'name'     => home_url('/'),
            'url'      => home_url('/'),
            'children' => self::_get_page_links($homeUrl),
        );

        foreach ($nodes as $path => $node) {
            $parentPath = '';
            $segments   = explode('/', $path);

            // Walk up the segments to find the longest ancestor present in the sitemap.
            for ($i = count($segments) - 1; $i > 0; $i--) {
                $candidate = implode('/', array_slice($segments, 0, $i));
                if (isset($nodes[$candidate])) {
                    $parentPath = $candidate;
                    break;
                }
            }

            if ('' !== $parentPath) {
                $nodes[$parentPath]['children'][] = $node;
            } else {
                $home['children'][] = $node;
            }
        }

        $tree = array($home);

        return apply_filters('redirection-pro_link-graph-tree', $tree);
    }

    /**
     * Renders the Link Graph tab: the SVG viewport the dendrogram draws into.
     *
     * @since 1.1.0
     * @access private
     */
    public function _render_page()
    {
        $queueWidget = QueueWidget::instance();

        ?>
        <div class="wrap rp-wrap rp-link-graph-wrap">

            <h1><?php esc_html_e('Redirection PRO', 'redirection-pro'); ?></h1>

            <h2 class="nav-tab-wrapper">
                <a href="<?php echo esc_url(menu_page_url('redirection-pro-settings', false)); ?>" class="nav-tab"><?php esc_html_e('General Settings', 'redirection-pro'); ?></a>
                <a href="<?php echo esc_url(menu_page_url('redirection-pro-queue', false)); ?>" class="nav-tab"><?php esc_html_e('Queue', 'redirection-pro'); ?></a>
                <a href="<?php echo esc_url(menu_page_url('redirection-pro-link-graph', false)); ?>" class="nav-tab nav-tab-active"><?php esc_html_e('Link Graph', 'redirection-pro'); ?></a>
            </h2>
            <br class="clear">

            <div class="rp-link-graph" role="application"
                aria-label="<?php esc_attr_e('Link graph dendrogram. Drag to pan, scroll to zoom.', 'redirection-pro'); ?>">

                <svg class="rp-link-graph__viewport" width="100%" height="640"></svg>

                <div class="rp-link-graph__toolbar">
                    <div class="rp-link-graph__view-toggle" role="group"
                        aria-label="<?php esc_attr_e('Graph view', 'redirection-pro'); ?>">
                        <button type="button" class="rp-link-graph__view-btn rp-link-graph__view-btn--outbound is-active"
                            aria-pressed="true"><?php esc_html_e('Outbound', 'redirection-pro'); ?></button>
                        <button type="button" class="rp-link-graph__view-btn rp-link-graph__view-btn--inbound"
                            aria-pressed="false"><?php esc_html_e('Inbound', 'redirection-pro'); ?></button>
                    </div>
                    <span class="rp-link-graph__hint">
                        <?php esc_html_e('Drag to pan · Scroll to zoom', 'redirection-pro'); ?>
                    </span>
                    <span style="flex-grow: 1"></span>
                    <button type="button" class="rp-link-graph__queue-toggle"
                        aria-label="<?php esc_attr_e('Toggle queue status panel', 'redirection-pro'); ?>"
                        aria-expanded="true">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                            stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                            aria-hidden="true" focusable="false"><path d="M21.21 15.89A10 10 0 1 1 8 2.83"></path><path d="M22 12A10 10 0 0 0 12 2v10z"></path></svg>
                    </button>
                    <button type="button" class="rp-link-graph__fullscreen-toggle"
                        aria-label="<?php esc_attr_e('Enter full screen', 'redirection-pro'); ?>"
                        aria-pressed="false">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                            stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                            aria-hidden="true" focusable="false"
                            class="rp-link-graph__icon-maximize"><polyline points="15 3 21 3 21 9"></polyline><polyline points="9 21 3 21 3 15"></polyline><line x1="21" y1="3" x2="14" y2="10"></line><line x1="3" y1="21" x2="10" y2="14"></line></svg>
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                            stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                            aria-hidden="true" focusable="false"
                            class="rp-link-graph__icon-minimize"><polyline points="4 14 10 14 10 20"></polyline><polyline points="20 10 14 10 14 4"></polyline><line x1="14" y1="10" x2="21" y2="3"></line><line x1="3" y1="21" x2="10" y2="14"></line></svg>
                    </button>
                </div>

                <?php if ($queueWidget) : ?>
                    <aside class="rp-link-graph__queue-overlay">
                        <?php $queueWidget->_render_widget(); ?>
                    </aside>
                <?php endif; ?>

            </div>

        </div>
        <?php
    }
}
