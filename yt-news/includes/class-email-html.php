<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }
require_once __DIR__ . '/class-newsletter-languages.php';

/** Email-only markup from a validated, decoded layout. Never render website templates here. */
final class EmailHtml
{
    private const TABLE = '<table role="presentation" cellpadding="0" cellspacing="0" border="0"';
    private const FLUID = self::TABLE . ' width="100%" style="width:100%;table-layout:fixed">';
    private const INK = '#17263A';
    private const WRAP = 'word-wrap:break-word;overflow-wrap:anywhere;word-break:break-word';
    private const INLINE = ['b','strong','i','em','s','u','sub','sup','a','p','ul','ol','li'];

    private string $font;
    private string $accent;
    private bool $rtl;

    private function __construct(array $p)
    {
        $this->font = match ($p['font']) {
            'Arial' => 'Arial,Helvetica,sans-serif',
            'Georgia' => 'Georgia,serif',
            'Verdana' => 'Verdana,Geneva,sans-serif',
        };
        $this->rtl = $p['dir'] === 'rtl';
        if (!preg_match('/\A#[0-9a-f]{6}\z/i', $p['accent'])) { throw new \InvalidArgumentException('accent'); }
        $this->accent = $p['accent'];
    }

    private static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function url(string $s): string
    {
        if (!NewsletterContent::url($s)) { throw new \InvalidArgumentException('url'); }
        return self::escape($s);
    }

    /** Resolve semantic colors against the saved newsletter palette, independent of the current site style. */
    private function color(string $choice, string $fallback, bool $background = false): string
    {
        return match ($choice) {
            '' => $fallback,
            'default' => $background ? '#FFFFFF' : $fallback,
            'muted' => $background ? '#F2F5F8' : '#52677C',
            'primary' => $this->accent,
            'secondary', 'emphasis' => self::INK,
            'success' => '#136839',
            'warning' => '#8F5000',
            'danger' => '#AB2535',
            default => preg_match('/\A#[0-9a-f]{6}\z/i', $choice) ? $choice : throw new \InvalidArgumentException('color'),
        };
    }

    private static function luminance(string $color): float
    {
        $light = 0.0;
        foreach ([1=>0.2126, 3=>0.7152, 5=>0.0722] as $at=>$weight) {
            $v = hexdec(substr($color, $at, 2)) / 255;
            $light += $weight * ($v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4);
        }
        return $light;
    }

    /** Preserve the chosen ink when legible. Otherwise use the higher-contrast alternative. */
    private static function readable(string $ink, string $background): string
    {
        $fg = self::luminance($ink) + 0.05;
        $bg = self::luminance($background) + 0.05;
        if (max($fg, $bg) / min($fg, $bg) >= 4.5) { return $ink; }
        return 1.05 / $bg >= $bg / 0.05 ? '#FFFFFF' : '#000000';
    }

    private static function size(string $value, int $default): int
    {
        return match ($value) {
            '', 'default' => $default,
            'meta', 'small' => 14,
            'large' => 20,
            'lead' => 24,
            default => throw new \InvalidArgumentException('size'),
        };
    }

    public static function render(array $sections, array $profile, array $footer): string
    {
        $email = new self($profile);
        $width = (int)$profile['width'];
        $pad = (int)$profile['padding'];
        $gap = (int)$profile['gap'];
        $html = $email->opening($profile);
        foreach ($sections as $section) {
            $bg = $email->color($section['background'] ?? '', '#FFFFFF', true);
            $fill = $bg === '#FFFFFF' ? '' : 'bgcolor="' . $bg . '" ';
            $html .= '<tr><td ' . $fill . 'style="padding:' . $pad . 'px'
                . ($fill ? ';background-color:' . $bg : '') . '">' . self::FLUID;
            foreach ($section['rows'] as $i=>$row) {
                $html .= '<tr><td align="center" style="font-size:0;line-height:0;padding-top:' . ($i ? 24 : 0) . 'px">'
                    . $email->row($row['columns'], $width - 2 * $pad, $gap, $bg) . '</td></tr>';
            }
            $html .= '</table></td></tr>';
        }
        return $html . $email->closing($profile, $footer);
    }

    private function opening(array $profile): string
    {
        $width = (int)$profile['width'];
        $dir = $this->rtl ? 'rtl' : 'ltr';
        return '<!doctype html><html lang="' . self::escape(NewsletterLanguages::tag($profile['lang'])) . '" dir="' . $dir . '">'
            . '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::escape($profile['subject']) . '</title>'
            . '<style>@media only screen and (max-width:' . ($width - 1) . 'px){'
            . '.yt-col{max-width:100%!important}.yt-gutter{padding:0!important}.yt-next{padding-top:20px!important}'
            . '}</style></head>'
            . '<body dir="' . $dir . '" style="margin:0;padding:0;background-color:#F2F5F8">'
            . self::FLUID . '<tr><td align="center">'
            . '<!--[if mso]>' . self::TABLE . ' width="' . $width . '"><tr><td><![endif]-->'
            . self::TABLE . ' width="100%" bgcolor="#FFFFFF" style="width:100%;max-width:' . $width
            . 'px;table-layout:fixed;background-color:#FFFFFF;border-top:5px solid ' . $this->accent . '">';
    }

    private function closing(array $profile, array $footer, ?array $links = null): string
    {
        return $this->footer($profile, $footer, $links) . '</table><!--[if mso]></td></tr></table><![endif]-->'
            . '</td></tr></table></body></html>';
    }

    /** Replace only known generated boundaries. Never search and replace inside the articles. */
    public static function replaceFooter(EmailArtifact $saved, array $footer, array $profile, array $replacement,
        #[\SensitiveParameter] ?array $links = null): ?string
    {
        $email = new self($saved->profile);
        $start = $email->opening($saved->profile);
        $end = $email->closing($saved->profile, $footer);
        if (!str_starts_with($saved->html, $start) || !str_ends_with($saved->html, $end)
            || strlen($saved->html) <= strlen($start) + strlen($end)) { return null; }
        return $email->opening($profile) . substr($saved->html, strlen($start), -strlen($end))
            . $email->closing($profile, $replacement, $links);
    }

    /** Fluid inline blocks wrap in reading order even without the narrow-screen enhancement. */
    private function row(array $columns, int $width, int $gap, string $background): string
    {
        $n = count($columns);
        if ($n === 1) { return $this->blocks($columns[0], $width, $background); }
        // Leave at least 60 pixels of content in a six-column row on the smallest profile.
        // Preserve the exact historic rounding and markup of existing two-column mailings.
        if ($n > 2) { $gap = min($gap, intdiv($width - 60 * $n, $n - 1)); }
        $usable = $width - ($n - 1) * $gap;
        $first = $n === 2 ? match ($columns[0]['width']) {
            '1-2' => intdiv($usable, 2),
            '1-3' => intdiv($usable, 3),
            '2-3' => $usable - intdiv($usable, 3),
        } : 0;
        $html = '<!--[if mso]>' . self::TABLE . ' width="' . $width . '"><tr><![endif]-->';
        foreach ($columns as $i=>$column) {
            $content = $n === 2 ? ($i ? $usable - $first : $first)
                : intdiv(($i + 1) * $usable, $n) - intdiv($i * $usable, $n);
            $between = [];
            $cell = $content;
            if ($i) {
                $before = $gap - intdiv($gap, 2);
                $between[] = 'padding-' . ($this->rtl ? 'right' : 'left') . ':' . $before . 'px';
                $cell += $before;
            }
            if ($i < $n-1) {
                $after = intdiv($gap, 2);
                $between[] = 'padding-' . ($this->rtl ? 'left' : 'right') . ':' . $after . 'px';
                $cell += $after;
            }
            $html .= '<!--[if mso]><td width="' . $cell . '" valign="top"><![endif]-->'
                . '<div class="yt-col' . ($i ? ' yt-next' : '') . '" style="display:inline-block;vertical-align:top;'
                . 'width:100%;max-width:' . $cell . 'px">'
                . '<div class="yt-gutter" style="' . implode(';', $between) . '">'
                . $this->blocks($column, $content, $background)
                . '</div></div><!--[if mso]></td><![endif]-->';
        }
        return $html . '<!--[if mso]></tr></table><![endif]-->';
    }

    private function blocks(array $column, int $width, string $background): string
    {
        $bg = $this->color($column['background'] ?? '', $background, true);
        $html = $bg === $background ? self::FLUID
            : self::TABLE . ' width="100%" bgcolor="' . $bg . '" style="width:100%;table-layout:fixed;background-color:' . $bg . '">';
        $link = self::readable($this->accent, $bg);
        foreach ($column['blocks'] as $i=>$b) {
            $align = match ($b['align']) { 'left','right','center' => $b['align'] };
            $color = self::readable($this->color($b['color'] ?? '', '#2E4054'), $bg);
            $size = self::size($b['size'] ?? '', 16);
            $html .= '<tr><td align="' . $align . '" style="text-align:' . $align . ';font-family:' . $this->font
                . ';font-size:' . $size . 'px;line-height:1.5;color:' . $color . ';padding-top:' . ($i ? 14 : 0) . 'px;' . self::WRAP . '">';
            $html .= match ($b['type']) {
                'headline' => $this->headline($b, $width, $bg, $link),
                'quotation' => '<blockquote style="margin:0;padding:4px 16px;font-style:italic;border-'
                    . ($this->rtl ? 'right' : 'left') . ':4px solid ' . $link . '">'
                    . $this->rich($b['tokens'], false, $link) . '</blockquote>',
                'alert' => self::FLUID . '<tr><td style="background-color:#F2F5F8;padding:16px;color:'
                    . self::INK . ';line-height:1.5">' . $this->rich($b['tokens']) . '</td></tr></table>',
                'text' => $this->rich($b['tokens'], false, $link),
                'image' => $this->image($b, $width, $link),
                'button' => $this->buttons($b['items'], $align),
                'divider' => '<hr style="border:0;border-top:' . ($b['small'] ? '3px solid ' . $link . ';width:56px' : '1px solid #D4DDE5;width:100%')
                    . ';margin:' . self::margin($align) . '">',
            };
            $html .= '</td></tr>';
        }
        return $html . '</table>';
    }

    private static function margin(string $align): string
    {
        return match ($align) { 'left'=>'0 auto 0 0', 'right'=>'0 0 0 auto', 'center'=>'0 auto' };
    }

    private function anchor(string $url, ?string $color = null): string
    {
        return '<a href="' . self::url($url) . '" style="color:' . ($color ?? $this->accent) . ';text-decoration:underline">';
    }

    private function headline(array $b, int $width, string $bg, string $link): string
    {
        $level = (int)$b['level'];
        $size = match ($level) { 1=>34, 2=>25, 3=>22, 4=>20, 5=>18, 6=>16 };
        $size = self::size($b['size'] ?? '', $size);
        if ($width < 240) { $size = min(21, $size); }
        $ink = self::readable($this->color($b['color'] ?? '', self::INK), $bg);
        if (!empty($b['color'])) { $link = $ink; }
        $content = $this->rich($b['tokens'], true, $link);
        if ($b['link'] !== '') { $content = $this->anchor($b['link'], $link) . $content . '</a>'; }
        return '<h' . $level . ' style="margin:0;font-size:' . $size . 'px;line-height:1.24;font-weight:700;color:'
            . $ink . '">' . $content . '</h' . $level . '>';
    }

    /** Only balanced NewsletterContent tokens enter here. Keep headings phrasing-only. */
    private function rich(array $tokens, bool $heading = false, ?string $link = null): string
    {
        $html = '';
        $boundary = false;
        $depth = 0;
        foreach ($tokens as $t) {
            $tag = $t['tag'] ?? '';
            if ($heading && in_array($tag, ['ul','ol','li'], true)) {
                throw new \InvalidArgumentException('tag');
            }
            if ($heading && $tag === 'p') {
                $boundary = $html !== '';
                continue;
            }
            if ($heading && ($boundary || $html === '') && $t['type'] === 'text' && trim($t['value']) === '') {
                continue;
            }
            if ($boundary) {
                $html .= '<br>';
                $boundary = false;
            }
            if ($t['type'] === 'text') { $html .= self::escape($t['value']); continue; }
            if ($t['type'] === 'break') { $html .= '<br>'; continue; }
            if (!in_array($tag, self::INLINE, true)) { throw new \InvalidArgumentException('tag'); }
            $list = $tag === 'ul' || $tag === 'ol';
            if ($t['type'] === 'close') {
                if ($list) { --$depth; }
                $html .= '</' . $tag . '>';
            } elseif ($tag === 'a') {
                $html .= $this->anchor($t['href'], $link);
            } elseif ($tag === 'p') {
                $html .= '<p style="margin:' . ($html === '' || str_ends_with($html, '<li>') ? '0' : '12px 0 0') . '">';
            } elseif ($list) {
                ++$depth;
                $indent = $depth <= 2 ? 'padding-' . ($this->rtl ? 'right' : 'left') . ':24px' : 'list-style-position:inside';
                $html .= '<' . $tag . ' style="margin:8px 0;padding:0;' . $indent . '">';
            } else {
                $html .= '<' . $tag . '>';
            }
        }
        return $html;
    }

    private function image(array $b, int $available, string $link): string
    {
        if (!is_int($b['width']) || !is_int($b['height']) || min($b['width'], $b['height']) < 1) {
            throw new \InvalidArgumentException('dimensions');
        }
        $w = min($available, $b['width']);
        $h = max(1, (int)round($b['height'] * $w / $b['width']));
        $img = '<img src="' . self::url($b['url']) . '" alt="' . self::escape($b['alt'])
            . '" width="' . $w . '" height="' . $h . '" style="display:block;border:0;width:100%;max-width:'
            . $w . 'px;height:auto;margin:' . self::margin($b['align']) . '">';
        // Clients that block remote images may show only the linked alt text.
        return $b['link'] === '' ? $img : $this->anchor($b['link'], $link) . $img . '</a>';
    }

    /** Stack CTAs so long labels remain usable in a narrow cell and when text is enlarged. */
    private function buttons(array $items, string $align): string
    {
        $html = self::FLUID;
        foreach ($items as $i=>$item) {
            $fill = match ($item['style']) { 'primary'=>$this->accent, 'secondary'=>self::INK, 'default'=>'#FFFFFF' };
            $ink = $item['style'] === 'default' ? $this->accent : '#FFFFFF';
            $edge = $item['style'] === 'secondary' ? self::INK : $this->accent;
            $html .= '<tr><td align="' . $align . '" style="padding-top:' . ($i ? 10 : 0) . 'px">'
                . self::TABLE . ' style="max-width:100%;margin:' . self::margin($align) . '"><tr>'
                . '<td align="center" bgcolor="' . $fill . '" style="border-radius:6px;mso-padding-alt:11px 16px">'
                . '<a href="' . self::url($item['link']) . '" style="display:block;text-align:center;border-radius:6px;'
                . 'padding:11px 16px;font-family:' . $this->font . ';font-size:16px;font-weight:bold;line-height:1.4;'
                . 'background-color:' . $fill . ';color:' . $ink . ';border:1px solid ' . $edge . ';'
                . 'text-decoration:none;' . self::WRAP . '">' . self::escape($item['label']) . '</a>'
                . '</td></tr></table></td></tr>';
        }
        return $html . '</table>';
    }

    private function footer(array $p, array $f, #[\SensitiveParameter] ?array $links): string
    {
        if ($f['list_url'] !== '#yt-news-unsubscribe-list' || $f['all_url'] !== '#yt-news-unsubscribe-all') {
            throw new \InvalidArgumentException('footer');
        }
        $link = 'color:' . $this->accent . ';text-decoration:underline';
        $anchors = [];
        $links ??= [
            ['url'=>$f['list_url'], 'label'=>$f['list']],
            ['url'=>$f['all_url'], 'label'=>$f['all']],
        ];
        foreach ($links as $item) {
            $anchors[] = '<a href="' . self::escape($item['url']) . '" style="' . $link . '">'
                . self::escape($item['label']) . '</a>';
        }
        return '<tr><td align="center" style="border-top:1px solid #D4DDE5;padding:22px 18px;font-family:'
            . $this->font . ';font-size:14px;line-height:1.6;color:#47586A;' . self::WRAP . '">'
            . '<strong style="color:' . self::INK . '">' . self::escape($p['sender']) . '</strong>'
            . ' (<span dir="ltr">' . self::escape($p['from']) . '</span>)<br>'
            . self::escape($f['contact']) . ' (<span dir="ltr">' . self::escape($p['contact']) . '</span>)'
            . '<p style="margin:12px 0">' . implode('<br>', $anchors) . '</p>'
            . self::escape($f['notice']) . '</td></tr>';
    }
}
