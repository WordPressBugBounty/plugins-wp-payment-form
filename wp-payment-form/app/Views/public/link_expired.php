<?php if (!defined('ABSPATH')) exit; ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php echo esc_attr(get_option('blog_charset')); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?php esc_html_e('Download link expired', 'wp-payment-form'); ?></title>
    <style type="text/css">
        body {
            margin: 0;
            padding: 16px;
            background: #f5f6f7;
            color: #1e1f21;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        .wpf-link-expired {
            max-width: 480px;
            margin: 80px auto;
            padding: 32px;
            background: #ffffff;
            border: 1px solid #d6dae1;
            border-radius: 8px;
            text-align: center;
        }
        .wpf-link-expired__title {
            margin: 0 0 12px;
            font-size: 20px;
        }
        .wpf-link-expired__text {
            margin: 0 0 24px;
            font-size: 15px;
            line-height: 1.6;
            color: #4f4f4f;
        }
        .wpf-link-expired__link {
            color: #1a7efb;
            font-size: 14px;
            text-decoration: none;
        }
    </style>
</head>
<body>
    <div class="wpf-link-expired">
        <h1 class="wpf-link-expired__title"><?php esc_html_e('This download link has expired', 'wp-payment-form'); ?></h1>
        <p class="wpf-link-expired__text">
            <?php esc_html_e('For your security, this link is no longer valid. Please contact the site owner to get a new copy of your document.', 'wp-payment-form'); ?>
        </p>
        <?php if (!empty($siteUrl)) : ?>
            <a class="wpf-link-expired__link" href="<?php echo esc_url($siteUrl); ?>">
                <?php
                /* translators: %s: site name */
                echo esc_html(sprintf(__('Go to %s', 'wp-payment-form'), $siteName ? $siteName : __('the website', 'wp-payment-form')));
                ?>
            </a>
        <?php endif; ?>
    </div>
</body>
</html>
