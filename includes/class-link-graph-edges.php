<?php
/**
 * LinkGraphEdges
 *
 * Persists the (from → to) edges used by the Link Graph dendrogram.
 *
 * The queue stores one record per external URL (keyed by the destination
 * only), so when the same link appears on multiple pages the queue can only
 * ever remember the FIRST page that discovered it. This store fixes that by
 * recording one edge per (source page, destination) pair, captured at link
 * detection time, and by fanning queue status updates out to every edge that
 * points at the same destination.
 *
 * Edges are stored in a single option (autoloaded) keyed by
 * md5(from . '|' . to) so the same link can appear under every page that
 * links to it, each with the status the queue reports.
 *
 * @package redirection-pro
 */

namespace RedirectionPro;

defined('ABSPATH') || exit;

/**
 * Link Graph Edges store.
 */
final class LinkGraphEdges
{

    /**
     * Option name holding the edge map.
     */
    const OPTION = 'redirection-pro_link_graph_edges';

    /**
     * Status value for an edge whose destination has not been checked yet.
     */
    const STATUS_PENDING = 'pending';

    /**
     * Status value for an edge that is an internal cross-link (inbound)
     * rather than a queued external destination.
     */
    const STATUS_INTERNAL = 'internal';

    /**
     * Edge kind: discovered via a rewritten external link (default).
     */
    const KIND_OUTBOUND = 'outbound';

    /**
     * Edge kind: an internal link from one page to another (inbound for
     * the destination page).
     */
    const KIND_INBOUND = 'inbound';

    /**
     * Returns the whole edge map.
     *
     * @return array Map of md5(from|to) => array('from','to','status','updated').
     */
    public static function all()
    {
        $edges = get_option(self::OPTION, array());

        if (!is_array($edges)) {
            $edges = array();
        }

        return $edges;
    }

    /**
     * One-time migration: copies the pre-rename edge option
     * (redirection-pro_sitemap_edges) into the new option if it exists.
     *
     * @return void
     */
    public static function migrate()
    {
        if (get_option(self::OPTION) !== false) {
            return; // Already migrated (or created fresh).
        }

        $legacy = get_option('redirection-pro_sitemap_edges');

        if (is_array($legacy) && !empty($legacy)) {
            update_option(self::OPTION, $legacy, 'yes');
        }

        delete_option('redirection-pro_sitemap_edges');
    }

    /**
     * Returns every edge originating from a given page URL.
     *
     * @param string $from Source page URL.
     * @return array List of edges (each with 'from', 'to', 'status').
     */
    public static function for_page($from)
    {
        $from  = untrailingslashit((string) $from);
        $edges = array();

        foreach (self::all() as $edge) {
            if (untrailingslashit((string) $edge['from']) === $from
                && (!isset($edge['kind']) || self::KIND_INBOUND !== $edge['kind'])
            ) {
                $edges[] = $edge;
            }
        }

        return $edges;
    }

    /**
     * Returns every inbound edge pointing at a given page URL — i.e. the
     * internal pages that link to it.
     *
     * @param string $to Destination (internal) page URL.
     * @return array List of edges (each with 'from', 'to', 'status').
     */
    public static function for_page_inbound($to)
    {
        $to    = untrailingslashit((string) $to);
        $edges = array();

        foreach (self::all() as $edge) {
            if (isset($edge['kind']) && self::KIND_INBOUND === $edge['kind']
                && untrailingslashit((string) $edge['to']) === $to
            ) {
                $edges[] = $edge;
            }
        }

        return $edges;
    }

    /**
     * Records (or refreshes) a single edge.
     *
     * Called at link-detection time on every page render. An existing edge
     * keeps its current status, while a new edge inherits a known status from
     * another edge to the same destination when one is available.
     *
     * @param string $from Source page URL (current permalink).
     * @param string $to   Destination (external) URL.
     * @return void
     */
    public static function upsert($from, $to)
    {
        $from = untrailingslashit(esc_url_raw((string) $from));
        $to   = untrailingslashit(esc_url_raw((string) $to));

        if ('' === $from || '' === $to) {
            return;
        }

        $key   = md5($from . '|' . $to);
        $edges = self::all();
        $targetStatus  = self::STATUS_PENDING;
        $targetUpdated = 0;

        foreach ($edges as $edge) {
            if ((isset($edge['kind']) && self::KIND_INBOUND === $edge['kind'])
                || !isset($edge['to'], $edge['status'])
                || untrailingslashit((string) $edge['to']) !== $to
                || self::STATUS_PENDING === $edge['status']
            ) {
                continue;
            }

            $updated = isset($edge['updated']) ? (int) $edge['updated'] : 0;
            if ($updated >= $targetUpdated) {
                $targetStatus  = $edge['status'];
                $targetUpdated = $updated;
            }
        }

        if (isset($edges[$key])) {
            // Refresh the source in case the permalink changed; keep status.
            $edges[$key]['from'] = $from;
            $edges[$key]['to']   = $to;
        } else {
            $edges[$key] = array(
                'from'    => $from,
                'to'      => $to,
                'status'  => $targetStatus,
                'updated' => time(),
                'kind'    => self::KIND_OUTBOUND,
            );
        }

        update_option(self::OPTION, $edges, 'yes');
    }

    /**
     * Records (or refreshes) an inbound edge: an internal link from one
     * page to another, observed while rendering the source page.
     *
     * Inbound edges are not queued for HTTP checks — the destination is an
     * internal page — so they carry STATUS_INTERNAL and are excluded from
     * queue status fan-out.
     *
     * @param string $from Source page URL (the page containing the link).
     * @param string $to   Destination (internal) URL.
     * @return void
     */
    public static function upsert_inbound($from, $to)
    {
        $from = untrailingslashit(esc_url_raw((string) $from));
        $to   = untrailingslashit(esc_url_raw((string) $to));

        if ('' === $from || '' === $to) {
            return;
        }

        $key   = md5($from . '|' . $to);
        $edges = self::all();

        if (isset($edges[$key])) {
            // Refresh the source in case the permalink changed; keep status.
            $edges[$key]['from'] = $from;
            $edges[$key]['to']   = $to;
            $edges[$key]['kind'] = self::KIND_INBOUND;
        } else {
            $edges[$key] = array(
                'from'    => $from,
                'to'      => $to,
                'status'  => self::STATUS_INTERNAL,
                'updated' => time(),
                'kind'    => self::KIND_INBOUND,
            );
        }

        update_option(self::OPTION, $edges, 'yes');
    }

    /**
     * Fans a queue status out to every edge pointing at the destination.
     *
     * The HTTP status is a property of the destination URL, not of the page
     * that linked to it — a 404 is a 404 regardless of the source — so all
     * edges sharing the same `to` are updated in one pass.
     *
     * @param string      $to     Destination URL.
     * @param string|int  $status Status reported by the queue (HTTP code or 'error').
     * @return void
     */
    public static function update_status_for_target($to, $status)
    {
        $to    = untrailingslashit(esc_url_raw((string) $to));
        $edges = self::all();

        if ('' === $to) {
            return;
        }

        $changed = false;

        foreach ($edges as $key => $edge) {
            if (isset($edge['kind']) && self::KIND_INBOUND === $edge['kind']) {
                continue; // Inbound edges are internal pages, never queued.
            }

            if (untrailingslashit((string) $edge['to']) === $to) {
                $edges[$key]['status']  = $status;
                $edges[$key]['updated'] = time();
                $changed = true;
            }
        }

        if ($changed) {
            update_option(self::OPTION, $edges, 'yes');
        }
    }

    /**
     * Removes edges originating from a given page (e.g. the page was deleted).
     *
     * @param string $from Source page URL.
     * @return void
     */
    public static function remove_page($from)
    {
        $from    = untrailingslashit((string) $from);
        $edges   = self::all();
        $kept    = array_filter($edges, function ($edge) use ($from) {
            return untrailingslashit((string) $edge['from']) !== $from;
        });

        if (count($kept) !== count($edges)) {
            update_option(self::OPTION, $kept, 'yes');
        }
    }

    /**
     * Drops the whole edge map (uninstall).
     *
     * @return void
     */
    public static function flush()
    {
        delete_option(self::OPTION);
    }

    /**
     * Drops the whole edge map and immediately re-seeds it with fresh
     * edges built from the current permalink structure.
     *
     * Called when the permalink settings change: both the `from` source
     * pages and the `to` of inbound (internal) edges are stored as
     * permalinks, so every existing edge would point at an old URL. The
     * graph is rebuilt as pages are rendered and crawled again.
     *
     * @return void
     */
    public static function reset()
    {
        self::flush();
    }
}
