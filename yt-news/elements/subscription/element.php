<?php
if (!defined('ABSPATH')) { exit; }

// Keep the control visible. Its state and available actions come only from the private page.
$icon = 'data:image/svg+xml,' . rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"><path d="M10 18H2V5h20v7M2 5l10 8L22 5M14 17l3 3 5-6"/></svg>');
$layout = [
    'margin_top', 'margin_bottom', 'maxwidth', 'maxwidth_breakpoint',
    'block_align', 'block_align_breakpoint', 'block_align_fallback',
    'text_align', 'text_align_breakpoint', 'text_align_fallback',
];
$fields = [
    'panel_style' => [
        'label' => __('Panel style', 'yt-news'),
        'type' => 'select',
        'options' => [
            __('Default', 'yt-news') => 'default',
            __('Primary', 'yt-news') => 'primary',
            __('Secondary', 'yt-news') => 'secondary',
            __('No card', 'yt-news') => 'plain',
        ],
        'description' => __('Add this element once to each YT News template. The preview uses sample data. YT News supplies the actual message and controls.', 'yt-news'),
    ],
    'heading_style' => [
        'label' => __('Heading style', 'yt-news'),
        'type' => 'select',
        'options' => ['H1' => 'h1', 'H2' => 'h2', 'H3' => 'h3', 'H4' => 'h4'],
    ],
    'button_style' => [
        'label' => __('Button style', 'yt-news'),
        'type' => 'select',
        'options' => [
            __('Primary', 'yt-news') => 'primary',
            __('Secondary', 'yt-news') => 'secondary',
            __('Default', 'yt-news') => 'default',
        ],
    ],
];
foreach ($layout as $name) {
    $fields[$name] = '${builder.' . $name . '}';
}

return [
    'name' => 'yt_news_subscription',
    'title' => __('YT News Subscription', 'yt-news'),
    'group' => 'YT News',
    'icon' => $icon,
    'iconSmall' => $icon,
    'element' => true,
    'width' => 500,
    'templates' => ['render' => __DIR__ . '/template.php'],
    'defaults' => [
        'panel_style' => 'default', 'heading_style' => 'h2', 'button_style' => 'primary',
        'margin_top' => 'default', 'margin_bottom' => 'default',
    ],
    'fields' => $fields,
    'fieldset' => ['default' => ['type' => 'tabs', 'fields' => [
        ['title' => __('Style', 'yt-news'), 'fields' => ['panel_style', 'heading_style', 'button_style']],
        ['title' => __('Layout', 'yt-news'), 'fields' => $layout],
    ]]],
];
