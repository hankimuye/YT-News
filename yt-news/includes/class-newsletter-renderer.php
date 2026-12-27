<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** An on-demand template, bound to one revision. Contains no recipient or delivery state. */
final readonly class EmailArtifact
{
    public const MANIFEST = 1;
    public const RENDERER = 1;
    public const MARKERS = ['list'=>'#yt-news-unsubscribe-list', 'all'=>'#yt-news-unsubscribe-all'];
    public const SCHEMA = 1;
    public const URL_BYTES = 2048; // Per future destination, including HTML escaping.

    public string $digest;
    public int $bytes;

    public function __construct(
        public int $draft, public int $revision, public string $theme, public array $profile,
        public array $images, public string $html, public string $text, public array $warnings
    ) {
        $this->bytes = strlen($html);
        ksort($profile, SORT_STRING);
        foreach ($images as $i=>$image) { ksort($images[$i], SORT_STRING); }
        // A tuple with explicit boundaries. Display diagnostics and editor/session data are deliberately excluded.
        $this->digest = hash('sha256', json_encode([
            'yt-news-template', self::SCHEMA, self::MANIFEST, self::RENDERER, NewsletterProfile::VERSION,
            self::MARKERS, self::URL_BYTES, $draft, $revision, $theme, $profile, $images, $html, $text,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}

/** Input is a snapshot from NewsletterDrafts and an ordered, independently inspected asset list. */
final class NewsletterRenderer
{
    private const WARNING = 80 * 1024;
    private const LIMIT = 100 * 1024;

    private static function failed(string $issue): array
    {
        return ['issue'=>$issue, 'artifact'=>null];
    }

    /** Neither serializer reads site options, runs a theme, resolves content dynamically or opens files. */
    public static function render(array $record, array $images): array
    {
        return self::compose($record, $images, null);
    }

    /** The Settings sample is independent of every saved newsletter. */
    public static function sample(?string $sender = null, ?string $from = null, bool $trial = false): ?EmailArtifact
    {
        if (($sender === null) !== ($from === null)
            || ($from !== null && !NewsletterProfile::previewAddress($from))) { return null; }
        $subject = __('This week in the garden', 'yt-news');
        $profile = NewsletterProfile::defaults($subject, get_locale());
        if ($sender !== null) { $profile['sender'] = $sender; }
        return self::compose([
            'id'=>1, 'revision'=>1, 'theme'=>'5.0.59', 'layout'=>NewsletterLayout::sample('5.0.59'),
            'profile'=>$profile,
        ], [], $from, $trial)['artifact'];
    }

    /** Use the reviewed sender for this copy only. Leave the saved revision untouched. */
    public static function draftTrial(array $record, EmailArtifact $preview, string $sender, string $from): ?EmailArtifact
    {
        if ($record['id'] !== $preview->draft || $record['revision'] !== $preview->revision
            || !NewsletterProfile::senderName($sender) || !NewsletterProfile::previewAddress($from)) { return null; }
        $record['profile']['sender'] = $sender;
        return self::compose($record, $preview->images, $from, true)['artifact'];
    }

    /** A placeholder profile has no usable reply or contact address. A complete profile keeps both. */
    private static function testProfile(array $profile, string $from): array
    {
        if (!NewsletterProfile::mailAddress($profile['from'])) {
            $profile['reply'] = $profile['contact'] = $from;
        }
        $profile['from'] = $from;
        return $profile;
    }

    private static function compose(array $record, array $images, ?string $temporaryAddress, bool $trial = false): array
    {
        $p = $record['profile'] ?? null;
        $version = $record['theme'] ?? null;
        if (!is_string($version) || !preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $version)
            || version_compare($version, '5.0.58', '<') || !is_array($p)
            || (array_key_exists('profile_version', $record) && $record['profile_version'] !== NewsletterProfile::VERSION)
            || !is_int($record['id'] ?? null) || $record['id'] < 1
            || !is_int($record['revision'] ?? null) || $record['revision'] < 1 || !array_is_list($images)) {
            return self::failed(__('Reopen a saved newsletter with compatible email settings.', 'yt-news'));
        }
        $issue = NewsletterProfile::issue($p) ?: NewsletterLayout::issue($record['layout'] ?? null, $version);
        if ($issue !== '') { return self::failed($issue); }
        if ($temporaryAddress !== null) { $p = self::testProfile($p, $temporaryAddress); }
        // Validate the entire saved subject before adding the mandatory test prefix.
        if ($trial) { $p['subject'] = '[YT News test] ' . $p['subject']; }
        $sections = [];
        $index = 0;
        $remaining = NewsletterMedia::MAX_TOTAL;
        $tokensLeft = 32768;
        $start = $p['dir'] === 'rtl' ? 'right' : 'left';
        foreach ($record['layout']->children as $s=>$section) {
            $rows = [];
            foreach ($section->children as $r=>$row) {
                foreach (NewsletterElements::rows($row) as $emailRow) {
                    $columns = [];
                    foreach ($emailRow->children as $c=>$column) {
                        $blocks = [];
                        foreach ($column->children as $b=>$node) {
                            foreach (NewsletterElements::expand($node, $p['lang']) as $part) {
                                $block = self::project($part, $start, $images, $index, $remaining, $tokensLeft);
                                if (is_string($block)) {
                                    return self::failed(sprintf(
                                        __('Section %1$d, row %2$d, column %3$d, item %4$d.', 'yt-news'),
                                        $s+1, $r+1, $c+1, $b+1
                                    ) . ' ' . $block);
                                }
                                $blocks[] = $block;
                            }
                        }
                        $width = ($column->props->width_medium ?? '') ?: '1-1';
                        // Splitting a full-width Grid creates synthetic columns. They still
                        // belong to the same original column, including its background.
                        $owner = count($row->children) === 1 ? $row->children[0] : $column;
                        $columns[] = compact('width', 'blocks') + ['background'=>self::background($owner)];
                    }
                    $rows[] = compact('columns');
                }
            }
            $sections[] = compact('rows') + ['background'=>self::background($section)];
        }
        if ($index !== count($images)) {
            return self::failed(__('The saved images changed. Reopen this draft and review its pictures.', 'yt-news'));
        }

        $footer = self::footer($p['lang'], $trial);
        try {
            $html = EmailHtml::render($sections, $p, $footer);
            $text = EmailText::render($sections, $p, $footer);
        } catch (\InvalidArgumentException $e) {
            return self::failed(__('Review the links and formatting before previewing this draft.', 'yt-news'));
        }
        return self::finish($record['id'], $record['revision'], $version, $p, $images, $html, $text);
    }

    /** Test the stored alternatives even when the editor or original newsletter is no longer available. */
    public static function campaignTrial(EmailArtifact $saved, string $sender, string $from): ?EmailArtifact
    {
        if (!NewsletterProfile::senderName($sender) || !NewsletterProfile::previewAddress($from)
            || NewsletterProfile::issue($saved->profile) !== '') { return null; }
        $profile = self::testProfile($saved->profile, $from);
        $profile['subject'] = '[YT News test] ' . $profile['subject'];
        $profile['sender'] = $sender;
        $footer = self::footer($profile['lang']);
        $testFooter = self::footer($profile['lang'], true);
        $html = EmailHtml::replaceFooter($saved, $footer, $profile, $testFooter);
        // Rendering no sections produces just the exact plain-text footer, including its separator.
        $suffix = EmailText::render([], $saved->profile, $footer);
        if ($html === null || !str_ends_with($saved->text, $suffix)) { return null; }
        $text = substr($saved->text, 0, -strlen($suffix)) . EmailText::render([], $profile, $testFooter);
        if (strlen($text) > 524288) { return null; }
        return self::finish($saved->draft, $saved->revision, $saved->theme, $profile, $saved->images, $html, $text)['artifact'];
    }

    private static function finish(int $draft, int $revision, string $version, array $profile, array $images,
        string $html, string $text): array
    {
        $budget = strlen($html);
        foreach (EmailArtifact::MARKERS as $marker) {
            if (substr_count($html, 'href="' . $marker . '"') !== 1 || substr_count($text, '(' . $marker . ')') !== 1) {
                return self::markerIssue();
            }
            $budget += EmailArtifact::URL_BYTES - strlen($marker);
        }
        foreach ([$html, $text] as $body) {
            if (substr_count(strtolower($body), '#yt-news-unsubscribe-') !== count(EmailArtifact::MARKERS)) {
                return self::markerIssue();
            }
        }
        if ($budget > self::LIMIT) {
            return self::failed(__('Shorten the newsletter. The HTML exceeds 100 KiB including space for both unsubscribe links.', 'yt-news'));
        }
        $warnings = $budget >= self::WARNING
            ? [__('The HTML is close to the size limit. Some email apps may cut the message short.', 'yt-news')] : [];
        return ['issue'=>'', 'artifact'=>new EmailArtifact(
            $draft, $revision, $version, $profile, $images, $html, $text, $warnings
        )];
    }

    private static function markerIssue(): array
    {
        return self::failed(__('Remove the reserved unsubscribe codes from your content. YT News adds both links in the footer.', 'yt-news'));
    }

    /** The language belongs to the saved email. Switching the admin language must never change its bytes. */
    public static function footer(string $language, bool $trial = false): array
    {
        $footer = [
            'contact'=>'Contact',
            'list_url'=>EmailArtifact::MARKERS['list'], 'all_url'=>EmailArtifact::MARKERS['all'],
        ] + ($language === 'nl' ? [
            'list'=>'Afmelden voor deze lijst', 'all'=>'Afmelden voor alle lijsten',
            'notice'=>'Alleen een voorbeeld. De afmeldlinks zijn inactief. Verstuur dit sjabloon niet.',
        ] : [
            'list'=>'Unsubscribe from this list', 'all'=>'Unsubscribe from all lists',
            'notice'=>'Preview only. Unsubscribe links are inactive. Do not send this template.',
        ]);
        if ($trial) {
            $footer['notice'] = $language === 'nl'
                ? 'Eenmalige testmail. Je bent nergens voor aangemeld. De afmeldlinks zijn inactief.'
                : 'One-time test email. You have not been subscribed. The unsubscribe links are inactive.';
        }
        return $footer;
    }

    private static function background(object $node): string
    {
        return ($node->props->background_color ?? '') ?: ($node->props->style ?? '');
    }

    private static function project(object $node, string $start, array $images, int &$index, int &$remaining, int &$tokensLeft): array|string
    {
        $props = $node->props ?? null;
        $link = $props->link ?? '';
        $align = ($props->text_align ?? $props->divider_align ?? '') ?: $start;
        $block = ['type'=>$node->type, 'align'=>$align];
        if ($node->type === 'text' || $node->type === 'headline') {
            $block += ['color'=>$props->text_color ?? '', 'size'=>$props->text_size ?? ''];
        }
        switch ($node->type) {
            case 'headline':
            case 'quotation':
            case 'alert':
            case 'list':
            case 'text':
                $tokens = match ($node->type) {
                    'list' => NewsletterElements::listTokens($node, $tokensLeft),
                    'alert' => NewsletterElements::alertTokens($props),
                    default => NewsletterContent::tokens($props->content, false, $link === ''),
                };
                if (!$tokens || ($tokensLeft -= count($tokens)) < 0) {
                    return __('Simplify the text formatting in this newsletter.', 'yt-news');
                }
                if ($node->type === 'list') { $block['type'] = 'text'; }
                if ($node->type === 'headline') {
                    foreach ($tokens as $token) {
                        if (($token['tag'] ?? '') === 'li' || in_array($token['tag'] ?? '', ['ul','ol'], true)) {
                            return __('Move lists out of the headline and into a Text element.', 'yt-news');
                        }
                    }
                    $block += ['level'=>(int)substr($props->title_element ?? 'h1', 1), 'link'=>$link];
                }
                return $block + ['tokens'=>$tokens];
            case 'divider':
                return $block + ['small'=>($props->divider_style ?? '') === 'small'];
            case 'button':
                $items = [];
                foreach ($node->children as $child) {
                    $item = $child->props;
                    $items[] = ['label'=>self::decode($item->content), 'link'=>$item->link, 'style'=>$item->button_style ?? 'default'];
                }
                return $block + ['items'=>$items];
            case 'image':
                $a = $images[$index++] ?? null;
                if (!is_array($a) || !self::matches($a, $props->image, $remaining)
                    || !($size = NewsletterMedia::dimensions($props, $a['width'], $a['height']))) {
                    return __('Reselect this image from the Media Library and check its dimensions.', 'yt-news');
                }
                $remaining -= $a['bytes'];
                return $block + ['alt'=>self::decode($props->image_alt), 'url'=>$a['url'],
                    'width'=>$size[0], 'height'=>$size[1], 'link'=>$link];
            default:
                return __('Replace this element with a supported newsletter element.', 'yt-news');
        }
    }

    private static function decode(string $s): string
    {
        return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** Bind every prepared raster to its exact position and path. Only inspect() can establish site ownership. */
    private static function matches(array $a, string $source, int $remaining): bool
    {
        $url = $a['url'] ?? '';
        if (count($a) !== 9 || ($a['src'] ?? null) !== $source || ($a['variant'] ?? null) !== 'full'
            || !is_string($url) || !str_starts_with($url, 'https://') || !NewsletterContent::imagePath($url)
            || !is_string($a['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $a['sha256'])) {
            return false;
        }
        foreach (['width','height','bytes','attachment_id'] as $name) {
            if (!is_int($a[$name] ?? null) || $a[$name] < 1) { return false; }
        }
        $path = (string)parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $same = str_starts_with($source, 'https://') ? $source === $url
            : (str_starts_with($source, '/') ? $path === $source : str_ends_with($path, '/' . $source));
        return $same && NewsletterMedia::TYPES[$ext] === ($a['mime'] ?? '')
            && min($a['width'], $a['height']) >= 16 && max($a['width'], $a['height']) <= 8192
            && $a['width'] * $a['height'] <= 25000000 && $a['bytes'] <= min(NewsletterMedia::MAX_FILE, $remaining);
    }
}
