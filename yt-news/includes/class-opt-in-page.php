<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

require_once __DIR__ . '/class-newsletter-languages.php';

/** A link can show the notice. Only its separate confirmation form can record consent. */
final class OptInPage
{
    private const ACTION = 'yt_news_confirm_subscription';

    public function __construct(private OptIn $service) {}

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'page']);
        add_action('admin_post_nopriv_' . self::ACTION, [$this, 'page']);
    }

    private static function input(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '';
    }

    public function page(): never
    {
        nocache_headers();
        header('Cache-Control: no-store, private, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Frame-Options: DENY');
        $nonce = base64_encode(random_bytes(18));
        header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('Content-Type: text/html; charset=UTF-8');

        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if (!in_array($method, ['GET', 'POST'], true)) {
            status_header(405);
            header('Allow: GET, POST');
            exit;
        }
        $action = admin_url('admin-post.php?action=' . self::ACTION);
        if (!is_ssl() || is_multisite() || !VisitorContact::same_site_https($action)) {
            status_header(403);
            exit;
        }

        $token = self::input('token');
        $result = null;
        if ($method === 'POST' && $token !== '') {
            $result = match (self::input('step')) {
                'preview' => $this->service->preview($token),
                'confirm' => self::input('confirm') === 'yes' && self::input('review') !== ''
                    ? $this->service->confirm($token, self::input('review')) : null,
                default => null,
            };
        }
        $heading = match (true) {
            $method === 'GET' => __('Review subscription', 'yt-news'),
            $result === true => __('Subscription confirmed', 'yt-news'),
            is_array($result) => __('Confirm subscription', 'yt-news'),
            default => __('Unable to confirm subscription', 'yt-news'),
        };

        ob_start();
        echo '<h1>' . esc_html($heading) . '</h1>';
        if ($method === 'GET') {
            self::entry($action, $nonce);
        } elseif ($result === true) {
            echo '<p role="status">' . esc_html__('You are subscribed to this newsletter. You can close this page.', 'yt-news') . '</p>';
            $unsubscribe = $this->service->unsubscribeUrl($token);
            if ($unsubscribe !== '' && VisitorContact::same_site_https($unsubscribe)) {
                echo '<p><a rel="noreferrer nofollow" href="' . esc_url($unsubscribe) . '">'
                    . esc_html__('Unsubscribe from this list or all newsletters', 'yt-news') . '</a></p>';
            }
        } elseif (is_array($result)) {
            self::review($action, $token, $result);
        } else {
            echo '<p role="alert">' . esc_html__('Open the link in your most recent confirmation email. If you still need help, contact the website owner.', 'yt-news') . '</p>';
        }
        echo '<footer>' . VisitorContact::footer() . '</footer>';
        $controls = ob_get_clean();
        $type = match (true) {
            $result === true => 'yt-news-confirmed',
            $method === 'GET' || is_array($result) => 'yt-news-confirm',
            default => 'yt-news-invalid',
        };
        if (SubscriptionLayout::show($type, $heading, $controls, $nonce)) { exit; }

        echo '<!doctype html><html lang="' . esc_attr(get_bloginfo('language')) . '" dir="' . (is_rtl() ? 'rtl' : 'ltr') . '">'
            . '<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . esc_html($heading) . '</title><style nonce="' . esc_attr($nonce) . '">';
        echo <<<'CSS'
*{box-sizing:border-box}
body{margin:0;padding:clamp(12px,4vw,36px);background:#f0f0f1;color:#1d2327;font:1rem/1.55 system-ui,sans-serif}
main{max-width:36rem;margin:5vh auto 0;background:white;overflow-wrap:anywhere;border:1px solid #dcdcde;
     border-top:4px solid #2271b1;border-radius:8px;padding:clamp(18px,5vw,36px)}
h1,h2{line-height:1.25;margin:0}
h1{font-size:clamp(1.45rem,5vw,1.8rem)}
h2{font-size:1.25rem}
section{margin-top:1.5rem}
section p{margin:.25rem 0}
blockquote{margin:1rem 0 .5rem;background:#f6f7f7;padding:1rem;border-inline-start:3px solid #2271b1;white-space:pre-wrap}
.note,footer{font-size:.92rem;color:#50575e}
.note{margin-top:.5rem}
form{margin-top:1.5rem}
label{font-weight:600}
input,button{display:block;width:100%;font:inherit;padding:.7rem;border-radius:4px;border:1px solid #646970}
input{margin-top:.5rem}
button{color:white;background:#2271b1;border-color:#2271b1;font-weight:600;cursor:pointer}
button:hover{background:#135e96}
footer{margin-top:1.75rem;padding-top:1rem;border-top:1px solid #dcdcde}
footer p{margin:0 0 .5rem}
footer p:last-child{margin-bottom:0}
a{color:#135e96;text-underline-offset:.18em}
:focus-visible{outline:3px solid #135e96;outline-offset:3px}
CSS;
        echo '</style></head><body><main>' . $controls . '</main></body></html>';
        exit;
    }

    private static function entry(string $action, string $nonce): void
    {
        echo '<form method="post" id="preview" autocomplete="off" action="' . esc_url($action) . '">'
            . '<input type="hidden" name="step" value="preview">'
            . '<label for="token">' . esc_html__('Confirmation code', 'yt-news') . '</label>'
            . '<input id="token" name="token" required maxlength="384" spellcheck="false" autocapitalize="off" aria-describedby="hint">'
            . '<p class="note" id="hint">' . esc_html__('Paste the part of your email link after the # sign. You can review the details before you confirm.', 'yt-news') . '</p>'
            . '<button type="submit">' . esc_html__('Review subscription', 'yt-news') . '</button></form>';
        // A scanner following the link at most requests a read-only review. Do not copy the fragment to a URL.
        echo '<script nonce="' . esc_attr($nonce) . '">';
        echo <<<'JS'
(() => {
    const code = location.hash.slice(1);
    if (!code) return;
    history.replaceState(null, '', location.pathname + location.search);
    if (!/^[A-Za-z0-9_-]{80,384}$/.test(code)) return;
    const field = document.getElementById('token');
    field.type = 'hidden';
    field.value = code;
    field.form.submit();
})();
JS;
        echo '</script>';
    }

    private static function review(string $action, string $token, array $view): void
    {
        echo '<section lang="' . esc_attr(NewsletterLanguages::tag($view['locale'])) . '"><h2>' . NewsletterPreview::literal($view['title']) . '</h2>'
            . '<p>' . NewsletterPreview::literal($view['controller']) . '</p>'
            . '<blockquote>' . NewsletterPreview::literal($view['notice']) . '</blockquote></section>'
            . '<p class="note">' . esc_html(sprintf(__('Consent notice version %d', 'yt-news'), (int)$view['version'])) . '</p>'
            . '<form method="post" autocomplete="off" action="' . esc_url($action) . '">'
            . '<input type="hidden" name="step" value="confirm">'
            . '<input type="hidden" name="token" value="' . esc_attr($token) . '">'
            . '<input type="hidden" name="review" value="' . esc_attr($view['review']) . '">'
            . '<button type="submit" name="confirm" value="yes">' . esc_html__('Confirm my subscription', 'yt-news') . '</button></form>'
            . '<p class="note">' . esc_html__('If you did not request this newsletter, close this page without confirming.', 'yt-news') . '</p>';
    }
}
