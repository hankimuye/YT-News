<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Serialize the same validated, decoded reading order as the HTML alternative. */
final class EmailText
{
    public static function render(array $sections, array $profile, array $footer, #[\SensitiveParameter] ?array $links = null): string
    {
        $parts = [];
        foreach ($sections as $section) {
            foreach ($section['rows'] as $row) {
                foreach ($row['columns'] as $column) {
                    foreach ($column['blocks'] as $block) {
                        $text = self::block($block);
                        if ($text !== '') { $parts[] = $text; }
                    }
                }
            }
        }

        $parts[] = str_repeat('-', 32);
        $parts[] = self::link($profile['sender'], $profile['from']) . "\n"
            . self::link($footer['contact'], $profile['contact']);
        if ($links === null) {
            $parts[] = self::link($footer['list'], $footer['list_url']) . "\n"
                . self::link($footer['all'], $footer['all_url']);
        } else {
            // Put each full link on a separate line, without adjacent punctuation.
            foreach ($links as $item) { $parts[] = $item['label'] . "\n" . $item['url']; }
        }
        $parts[] = $footer['notice'];
        return implode("\n\n", $parts) . "\n";
    }

    private static function block(array $block): string
    {
        $index = 0;
        return match ($block['type']) {
            'headline' => self::link(self::rich($block['tokens'], $index), $block['link']),
            'quotation' => '“' . self::rich($block['tokens'], $index) . '”',
            'alert', 'text' => self::rich($block['tokens'], $index),
            'image' => self::link(self::label($block['alt']), $block['link']),
            'button' => implode("\n", array_map(
                static fn(array $item): string => self::link(self::label($item['label']), $item['link']),
                $block['items']
            )),
            'divider' => str_repeat('-', $block['small'] ? 12 : 32),
        };
    }

    private static function label(string $text): string
    {
        return trim((string)preg_replace('/[ \t\r\n]+/', ' ', $text));
    }

    private static function link(string $label, string $target): string
    {
        if ($label === '') { return $target; }
        if ($target === '' || $label === $target) { return $label; }
        return $label . ' (' . $target . ')';
    }

    /** Keep authored breaks while collapsing HTML source whitespace across inline boundaries. */
    private static function lines(string $text): string
    {
        return trim((string)preg_replace(['/ +/', '/ *\n */'], [' ', "\n"], $text));
    }

    /** Consume a balanced fragment up to the matching paragraph or list item end. */
    private static function rich(array $tokens, int &$index, bool $inItem = false): string
    {
        $parts = [];
        $line = '';
        while (isset($tokens[$index])) {
            $token = $tokens[$index++];
            if ($token['type'] === 'text') {
                $line .= str_replace(["\r", "\n", "\t"], ' ', $token['value']);
                continue;
            }
            if ($token['type'] === 'break') {
                $line .= "\n";
                continue;
            }
            $tag = $token['tag'];
            $open = $token['type'] === 'open';
            if (!$open && ($tag === 'p' || $tag === 'li')) { break; }

            if ($tag === 'ul' || $tag === 'ol' || $tag === 'p') {
                $before = self::lines($line);
                if ($before !== '') { $parts[] = $before; }
                $line = '';
                $part = $tag === 'p'
                    ? self::rich($tokens, $index)
                    : self::items($tokens, $index, $tag);
                if ($part !== '') { $parts[] = $part; }
            } elseif ($tag === 'a') {
                // A link may contain inline emphasis and breaks, never another link.
                if ($open) {
                    $href = $token['href'];
                    $beforeLink = $line;
                    $line = '';
                } else {
                    $label = trim($line);
                    $leading = substr($line, 0, strlen($line) - strlen(ltrim($line)));
                    $trailing = substr($line, strlen(rtrim($line)));
                    $line = $beforeLink . $leading . self::link($label, $href) . $trailing;
                }
            } elseif ($tag === 's') {
                $line .= '~~';
            } elseif ($tag === 'sup' || $tag === 'sub') {
                $line .= $open ? ($tag === 'sup' ? '^(' : '_(') : ')';
            }
        }
        $after = self::lines($line);
        if ($after !== '') { $parts[] = $after; }
        return implode($inItem ? "\n" : "\n\n", $parts);
    }

    /** Indent continuation lines and nested lists by the actual width of the parent marker. */
    private static function items(array $tokens, int &$index, string $tag): string
    {
        $items = [];
        while (isset($tokens[$index])) {
            $token = $tokens[$index++];
            if ($token['type'] === 'text') { continue; } // Whitespace between list items.
            if ($token['type'] === 'close') { break; }
            $marker = $tag === 'ol' ? (count($items) + 1) . '. ' : '- ';
            $indent = str_repeat(' ', strlen($marker));
            $item = self::rich($tokens, $index, true);
            $items[] = rtrim($marker . preg_replace('/\n(?!\n)/', "\n" . $indent, $item));
        }
        return implode("\n", $items);
    }
}
