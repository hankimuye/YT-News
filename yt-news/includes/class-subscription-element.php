<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Presentation only. The visitor endpoints still own every message, link and decision. */
final class SubscriptionElement
{
    public static function labels(): array
    {
        return [
            'yt-news-confirm' => __('Confirm subscription', 'yt-news'),
            'yt-news-confirmed' => __('Subscription confirmed', 'yt-news'),
            'yt-news-unsubscribe' => __('Unsubscribe', 'yt-news'),
            'yt-news-unsubscribed' => __('Unsubscription confirmed', 'yt-news'),
            'yt-news-invalid' => __('Invalid or expired link', 'yt-news'),
        ];
    }

    private static function styles(array $props): array
    {
        $panel = $props['panel_style'] ?? '';
        $heading = $props['heading_style'] ?? '';
        $button = $props['button_style'] ?? '';
        if (!in_array($panel, ['plain', 'default', 'primary', 'secondary'], true)) { $panel = 'default'; }
        if (!in_array($heading, ['h1', 'h2', 'h3', 'h4'], true)) { $heading = 'h2'; }
        if (!in_array($button, ['primary', 'secondary', 'default'], true)) { $button = 'primary'; }
        return [
            'panel' => 'yt-news-subscription uk-text-break ' . ($panel === 'plain' ? 'uk-panel' : 'uk-card uk-card-body uk-card-' . $panel),
            'heading' => 'uk-margin-remove-top uk-' . $heading,
            'button' => 'uk-button uk-button-' . $button,
            'all' => 'uk-button uk-button-' . ($button === 'default' ? 'secondary' : 'default'),
            'footer' => 'uk-margin-medium-top uk-text-small',
        ];
    }

    /** Add classes only to the plugin's own fragment, after the template has finished rendering. */
    public static function decorate(string $html, array $props): string
    {
        $style = self::styles($props);
        $tags = new \WP_HTML_Tag_Processor($html);
        while ($tags->next_tag()) {
            $class = match ($tags->get_tag()) {
                'H1' => $style['heading'],
                'H2' => 'uk-h4',
                'INPUT' => $tags->get_attribute('type') === 'hidden' ? '' : 'uk-input uk-margin-small-top',
                'BUTTON' => $style[$tags->get_attribute('value') === 'all' ? 'all' : 'button'],
                'SECTION' => 'uk-margin-medium-top',
                'FOOTER' => $style['footer'],
                default => '',
            };
            if ($class !== '') {
                foreach (explode(' ', $class) as $name) { $tags->add_class($name); }
            }
        }
        return '<div class="' . $style['panel'] . '">' . $tags->get_updated_html() . '</div>';
    }

    /** Deliberately inert examples. No forms, working URLs or subscriber lookups in the builder. */
    public static function preview(string $type, array $props): string
    {
        $labels = self::labels();
        if (!isset($labels[$type])) { return ''; }
        $style = self::styles($props);
        $list = '<section class="uk-margin-medium-top"><h2 class="uk-h4">' . esc_html__('Sample newsletter', 'yt-news') . '</h2>';
        $body = match ($type) {
            'yt-news-confirm' =>
                $list . '<blockquote>' . esc_html__('I would like to receive the weekly newsletter by email.', 'yt-news') . '</blockquote></section>'
                . '<p>' . esc_html(sprintf(__('Consent notice version %d', 'yt-news'), 1)) . '</p>'
                . '<span class="' . $style['button'] . '">' . esc_html__('Confirm my subscription', 'yt-news') . '</span>'
                . '<p>' . esc_html__('If you did not request this newsletter, close this page without confirming.', 'yt-news') . '</p>',
            'yt-news-confirmed' =>
                '<p>' . esc_html__('You are subscribed to this newsletter. You can close this page.', 'yt-news') . '</p>'
                . '<span class="uk-link">' . esc_html__('Unsubscribe from this list or all newsletters', 'yt-news') . '</span>',
            'yt-news-unsubscribe' =>
                '<p>' . esc_html__('Unsubscribing takes effect immediately and cannot be undone here. Close this page to keep your subscriptions.', 'yt-news') . '</p>'
                . $list . '<p>' . esc_html__('Leave this list and keep your other subscriptions.', 'yt-news') . '</p>'
                . '<span class="' . $style['button'] . '">' . esc_html__('Unsubscribe from this list', 'yt-news') . '</span></section>'
                . '<section class="uk-margin-medium-top"><h2 class="uk-h4">' . esc_html__('All newsletters', 'yt-news') . '</h2>'
                . '<p>' . esc_html__('Stop all newsletters from this website, including any you requested but have yet to confirm.', 'yt-news') . '</p>'
                . '<span class="' . $style['all'] . '">' . esc_html__('Unsubscribe from all newsletters', 'yt-news') . '</span></section>',
            'yt-news-unsubscribed' =>
                '<p>' . esc_html__('You have unsubscribed from this list. Your other subscriptions are unchanged.', 'yt-news') . '</p>',
            'yt-news-invalid' =>
                '<p>' . esc_html__('Open the link in your most recent confirmation email. If you still need help, contact the website owner.', 'yt-news') . '</p>',
        };
        return '<div class="' . $style['panel'] . '"><h1 class="' . $style['heading'] . '">' . esc_html($labels[$type]) . '</h1>'
            . $body . '<footer class="' . $style['footer'] . '"><p>'
            . esc_html__('Need help with your subscription? You can contact the website owner without a working link.', 'yt-news') . '</p>'
            . '<p><span class="uk-link">' . esc_html__('Contact the website owner', 'yt-news') . '</span></p>'
            . '<p><span class="uk-link">' . esc_html__('Privacy policy', 'yt-news') . '</span></p></footer></div>';
    }
}
