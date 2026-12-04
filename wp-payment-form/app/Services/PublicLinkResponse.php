<?php

namespace WPPayForm\App\Services;

use WPPayForm\App\App;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Responses for login-free public download links (PDF, Gift Aid declaration).
 */
class PublicLinkResponse
{
    /**
     * Render a human-readable "link expired" page and stop.
     *
     * Used for every token failure (old format, tampered, expired, missing)
     * with one identical message, so the response never reveals whether a
     * submission exists. The links run through admin-ajax.php, where wp_die()
     * prints plain text only, so we render our own small page instead.
     */
    public static function expired()
    {
        status_header(403);
        nocache_headers();
        header('Content-Type: text/html; charset=' . get_option('blog_charset'));
        header('X-Robots-Tag: noindex, nofollow');

        App::make('view')->render('public.link_expired', [
            'siteName' => get_bloginfo('name'),
            'siteUrl'  => home_url('/'),
        ]);
        exit;
    }
}
