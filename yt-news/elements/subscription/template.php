<?php
use YTNews\SubscriptionElement;
use YTNews\SubscriptionLayout;
use YTNews\SubscriptionTemplates;

if (!defined('ABSPATH')) { exit; }

// YOOtheme receives a single placeholder or a demonstration. Never pass it a private form.
$slot = SubscriptionLayout::slot($props);
$content = $slot !== '' ? esc_html($slot) : SubscriptionElement::preview(SubscriptionTemplates::preview(), $props);
if ($content !== '') {
    $el = $this->el('div');
    echo $el($props, $attrs), $content, $el->end();
}
