<?php
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

final class WizardDraft
{
    public static function available(): bool
    {
        return NewsletterAdmin::canCreate();
    }

    public static function render(): void
    {
        if (!self::available()) {
            echo '<p>' . esc_html__('To open a draft, use HTTPS and activate YOOtheme Pro 5.0.59 or later. You can skip setup now and return from the YT News dashboard.', 'yt-news') . '</p>';
            return;
        }
        echo '<p>' . esc_html__('Choose a layout and edit it in YOOtheme. Try a Grid for articles, a Gallery for images or a Panel for a featured story.', 'yt-news') . '</p>';
        NewsletterAdmin::draftFields();
        echo '<p class="description">' . esc_html__('Save your draft in YOOtheme, then choose Preview email to review the subject and sender before selecting recipients. Setup sends no email.', 'yt-news') . '</p>';
    }

    /** The wizard verifies the request and claims this step before creating a private draft. */
    public static function create(): string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !self::available() || !is_string($_POST['title'] ?? null)) {
            return '';
        }
        $version = NewsletterEditor::version();
        $layout = match ($_POST['layout'] ?? null) {
            'sample' => NewsletterLayout::sample($version),
            'simple' => NewsletterLayout::starter($version),
            default => null,
        };
        if (!$layout || !NewsletterLayout::valid($layout, $version) || NewsletterMedia::issue($layout) !== '') {
            return '';
        }
        $record = NewsletterDrafts::create(wp_unslash($_POST['title']), $layout, $version);
        if (is_wp_error($record)) { return ''; }

        // The draft already exists. Never suggest creating it again if the builder route fails.
        try {
            $url = NewsletterEditor::url($record);
        } catch (\Throwable $e) {
            $url = '';
        }
        return $url ?: NewsletterAdmin::url();
    }
}
