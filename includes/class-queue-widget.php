<?php

namespace RedirectionPro;

/**
 * Queue Widget Class
 *
 * Registers a WordPress dashboard widget (visible to administrators only) that
 * renders a donut chart — powered by D3.js — comparing the statuses of the
 * queue items (pending / error / broken HTTP codes / OK).
 *
 * @package RedirectionPro
 * @since 1.1.0
 * @final
 */
final class QueueWidget extends SingletonClass
{

    private static $_instance = null;
    private static $_httpHandler = null;

    /** D3 library version bundled in assets/libs/d3. */
    private const D3_VERSION = '7.9.0';

    /**
     * Private constructor. Use create() instead.
     *
     * @since 1.1.0
     */
    private function __construct($httpHandler)
    {
        self::$_httpHandler = $httpHandler;
    }

    /**
     * Factory method for creating or retrieving the QueueWidget instance.
     *
     * @since 1.1.0
     *
     * @param mixed ...$args The AsyncHttpAgent instance.
     * @return QueueWidget The created or existing instance.
     */
    public static function create(...$args)
    {
        if ((count($args) > 0) && is_null(self::$_instance) && ($args[0] instanceof AsyncHttpAgent)) {
            self::$_instance = new self($args[0]);

            self::$_instance->_init();

            return self::$_instance;
        } else {
            wp_die('Creating an instance requires a secret handshake and a password only known to penguins.');
        }
    }

    /**
     * Returns the existing QueueWidget instance (null before create()).
     *
     * Lets other screens (e.g. the Link Graph overlay) re-render the widget
     * without going through the factory's strict argument check.
     *
     * @since 1.2.0
     *
     * @return QueueWidget|null
     */
    public static function instance()
    {
        return self::$_instance;
    }

    /**
     * Initializes the class: registers the dashboard widget and the assets.
     *
     * @since 1.1.0
     */
    private function _init()
    {
        add_action('wp_dashboard_setup', array($this, '_register_widget'));
        add_action('admin_enqueue_scripts', array($this, '_enqueue_scripts'));
    }

    /**
     * Registers the dashboard widget for administrators only.
     *
     * @since 1.1.0
     * @access private
     */
    public function _register_widget()
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        wp_add_dashboard_widget(
            'redirection-pro-queue-widget',
            esc_html__('External Links Status', 'redirection-pro'),
            array($this, '_render_widget')
        );
    }

    /**
     * Enqueues D3 and the widget script on screens that render the widget
     * (the dashboard, and the Link Graph overlay).
     *
     * @since 1.1.0
     * @access private
     */
    public function _enqueue_scripts()
    {
        $screen = get_current_screen();

        if (!$screen || !current_user_can('manage_options')) {
            return;
        }

        $isDashboard  = 'dashboard' === $screen->id;
        $isLinkGraph  = 'admin_page_redirection-pro-link-graph' === $screen->id;

        if (!$isDashboard && !$isLinkGraph) {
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
            'redirection-pro-queue-widget',
            REDIRECTION_PRO_URL . '/assets/js/queue-widget.js',
            array('redirection-pro-d3'),
            '1.0.0',
            true
        );

        wp_localize_script('redirection-pro-queue-widget', 'REDIRECTION_PRO_QUEUE_WIDGET', array(
            'i18n' => array(
                'total'      => esc_html__('Total items', 'redirection-pro'),
                'empty'      => esc_html__('The queue is empty. Nothing to show yet.', 'redirection-pro'),
                'pending'    => esc_html__('Pending', 'redirection-pro'),
                'error'      => esc_html__('Error', 'redirection-pro'),
                'ok'         => esc_html__('OK (2xx/3xx)', 'redirection-pro'),
                'other'      => esc_html__('Other', 'redirection-pro'),
                'items'      => esc_html__('items', 'redirection-pro'),
                'link'       => esc_html__('View queue', 'redirection-pro'),
            ),
        ));

        wp_enqueue_style(
            'redirection-pro-queue-widget',
            REDIRECTION_PRO_URL . '/assets/css/queue-widget.css',
            array(),
            '1.1.0'
        );
    }

    /**
     * Groups the queue items into chart-ready buckets.
     *
     * Queue item statuses are either the string 'pending' or a numeric HTTP
     * status code. Items are bucketed as:
     *   - pending : still queued, not fetched yet
     *   - error   : invalid responses / failures (string 'error' or 4xx-5xx)
     *   - ok      : successful responses (1xx-3xx)
     *
     * @since 1.1.0
     * @access private
     *
     * @return array array( 'pending' => int, 'error' => int, 'ok' => int ).
     */
    private static function _get_status_counts()
    {
        $counts = array(
            'pending' => 0,
            'error'   => 0,
            'ok'      => 0,
        );

        // Fetch the whole queue (no pagination).
        $items = self::$_httpHandler->get_queue('', '', 0, PHP_INT_MAX);

        foreach ($items as $item) {
            $status = $item['status'];

            if ($status === 'pending') {
                $counts['pending']++;
            } elseif ($status === 'error' || ($status >= 400 && $status < 600)) {
                $counts['error']++;
            } else {
                $counts['ok']++;
            }
        }

        return apply_filters('redirection-pro_queue-widget-status-counts', $counts);
    }

    /**
     * Renders the widget markup: the SVG container D3 draws into,
     * a legend, and the data payload the script consumes.
     *
     * Public and context-agnostic: called by the dashboard widget AND the
     * Link Graph overlay, which wraps it in its own positioning container.
     *
     * @since 1.1.0
     * @access public
     */
    public function _render_widget()
    {
        $counts = self::_get_status_counts();
        $total  = array_sum($counts);
        $queueUrl = menu_page_url('redirection-pro-queue', false);

        // Hand the chart its data directly instead of scraping the DOM.
        wp_add_inline_script(
            'redirection-pro-queue-widget',
            sprintf(
                'window.rpQueueWidgetData = %s;',
                wp_json_encode(array(
                    'counts' => $counts,
                    'total'  => $total,
                ))
            ),
            'before'
        );

        ?>
        <div class="rp-queue-widget">

            <?php if (0 === $total) : ?>

                <p class="rp-queue-widget__empty">
                    <?php esc_html_e('The queue is empty. Nothing to show yet.', 'redirection-pro'); ?>
                </p>

            <?php else : ?>

                <ul class="rp-queue-widget__legend">
                    <?php foreach ($counts as $key => $count) : ?>
                        <li class="rp-queue-widget__legend-item rp-queue-widget__legend-item--<?php echo esc_attr($key); ?>">
                            <span class="rp-queue-widget__dot"></span>
                            <span class="rp-queue-widget__label">
                                <?php
                                switch ($key) {
                                    case 'pending':
                                        esc_html_e('Pending', 'redirection-pro');
                                        break;
                                    case 'error':
                                        esc_html_e('Error', 'redirection-pro');
                                        break;
                                    default:
                                        esc_html_e('OK (2xx/3xx)', 'redirection-pro');
                                }
                                ?>
                            </span>
                            <span class="rp-queue-widget__count"><?php echo esc_html(number_format_i18n($count)); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <div class="rp-queue-widget__chart-wrap">
                    <svg class="rp-queue-widget__chart" role="img"
                        aria-label="<?php esc_attr_e('Donut chart of queue item statuses', 'redirection-pro'); ?>"></svg>
                    <div class="rp-queue-widget__center">
                        <span class="rp-queue-widget__total"><?php echo esc_html(number_format_i18n($total)); ?></span>
                        <span class="rp-queue-widget__total-label"><?php esc_html_e('items', 'redirection-pro'); ?></span>
                    </div>
                </div>

                

            <?php endif; ?>

            <p class="rp-queue-widget__footer">
                <a href="<?php echo esc_url($queueUrl); ?>"><?php esc_html_e('View queue', 'redirection-pro'); ?></a>
            </p>

        </div>
        <?php
    }
}
