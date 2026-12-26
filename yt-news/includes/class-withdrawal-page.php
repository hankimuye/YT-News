<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** The email link opens a review. Only an explicit choice on that review changes a subscription. */
final class WithdrawalPage
{
    private const ACTION = 'yt_news_unsubscribe';

    public function __construct(private Withdrawal $service) {}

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
        $this->render();
    }

    /** The caller has verified the operator, subject and nonce. This request can only display the choices. */
    public function reviewForAdmin(string $token): never
    {
        $this->render($token);
    }

    private function render(?string $adminToken = null): never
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
        if ($method !== 'POST' && ($method !== 'GET' || $adminToken !== null)) {
            status_header(405);
            header($adminToken === null ? 'Allow: GET, POST' : 'Allow: POST');
            exit;
        }
        $action = admin_url('admin-post.php?action=' . self::ACTION);
        if (!is_ssl() || is_multisite() || !VisitorContact::same_site_https($action)) {
            status_header(403);
            exit;
        }

        $token = $adminToken ?? self::input('token');
        $scope = self::input('scope');
        $review = self::input('review');
        $listCount = 0;
        $result = null;
        if ($method === 'POST' && preg_match('/\A[A-Za-z0-9_-]{80,256}\z/', $token)) {
            $result = match ($adminToken === null ? self::input('step') : 'preview') {
                'preview' => $this->service->preview($token),
                'withdraw' => $review !== '' && in_array($scope, ['list', 'all'], true)
                    ? $this->service->withdraw($token, $review, $scope, $listCount) : null,
                default => null,
            };
        }
        $heading = match (true) {
            $result === true => __('Unsubscribed', 'yt-news'),
            $method === 'GET' || is_array($result) => __('Unsubscribe', 'yt-news'),
            default => __('Unable to unsubscribe', 'yt-news'),
        };
        ob_start();
        echo '<h1>' . esc_html($heading) . '</h1>';
        if ($method === 'GET') {
            self::entry($action, $nonce);
        } elseif ($result === true) {
            echo '<p role="status">' . esc_html($scope === 'all'
                ? __('You have unsubscribed from all newsletters on this website.', 'yt-news')
                : ($listCount>1
                    ? __('You have unsubscribed from the selected lists. Your other subscriptions are unchanged.', 'yt-news')
                    : __('You have unsubscribed from this list. Your other subscriptions are unchanged.', 'yt-news'))) . '</p>';
        } elseif (is_array($result)) {
            if ($adminToken !== null) {
                echo '<p>' . esc_html__('You are acting for the subscriber. Choose only the option they requested.', 'yt-news') . '</p>';
            }
            self::choices($action, $token, $result);
        } else {
            echo '<p role="alert">' . esc_html__('Open the original unsubscribe link and try again. If it no longer works, contact the website owner.', 'yt-news') . '</p>';
        }
        echo '<footer>' . VisitorContact::footer() . '</footer>';
        $controls = ob_get_clean();
        $type = match (true) {
            $result === true => 'yt-news-unsubscribed',
            $method === 'GET' || is_array($result) => 'yt-news-unsubscribe',
            default => 'yt-news-invalid',
        };
        if ($adminToken === null && SubscriptionLayout::show($type, $heading, $controls, $nonce)) { exit; }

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
section+section,footer{margin-top:1.5rem;padding-top:1.25rem;border-top:1px solid #dcdcde}
section p{margin:.4rem 0 1rem}
.note,footer{font-size:.92rem;color:#50575e}
.note{margin-top:.75rem}
label{font-weight:600;display:block;margin-top:1.5rem}
input,button{display:block;width:100%;font:inherit;padding:.7rem;border-radius:4px;border:1px solid #646970}
input{margin-top:.5rem}
button{color:white;background:#2271b1;border-color:#2271b1;font-weight:600;cursor:pointer}
button:hover{background:#135e96}
button[value=all]{color:#135e96;background:white}
button[value=all]:hover{background:#f0f6fc}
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
            . '<label for="token">' . esc_html__('Unsubscribe code', 'yt-news') . '</label>'
            . '<input id="token" name="token" required maxlength="256" spellcheck="false" autocapitalize="off" aria-describedby="hint">'
            . '<p class="note" id="hint">' . esc_html__('Paste the part of your unsubscribe link after the # sign. You can review your options before making a change.', 'yt-news') . '</p>'
            . '<button type="submit">' . esc_html__('View unsubscribe options', 'yt-news') . '</button></form>';
        // A scanner following the email link can only load a read-only review.
        echo '<script nonce="' . esc_attr($nonce) . '">';
        echo <<<'JS'
(() => {
    const code = location.hash.slice(1);
    if (!code) return;
    history.replaceState(null, '', location.pathname + location.search);
    if (!/^[A-Za-z0-9_-]{80,256}$/.test(code)) return;
    const field = document.getElementById('token');
    field.type = 'hidden';
    field.value = code;
    field.form.submit();
})();
JS;
        echo '</script>';
    }

    private static function choices(string $action, string $token, array $view): void
    {
        echo '<p class="note">' . esc_html__('Unsubscribing takes effect immediately and cannot be undone here. Close this page to keep your subscriptions.', 'yt-news') . '</p>';
        echo '<form method="post" autocomplete="off" id="withdrawal" action="' . esc_url($action) . '">'
            . '<input type="hidden" name="step" value="withdraw">'
            . '<input type="hidden" name="token" value="' . esc_attr($token) . '">'
            . '<input type="hidden" name="review" value="' . esc_attr($view['review']) . '">';
        if (($view['scope']??null)==='list') {
            $many=count($view['titles'])>1;
            echo '<section><h2>'.esc_html__('Lists used for this newsletter','yt-news').'</h2><ul>';
            foreach ($view['titles'] as $title) {
                echo '<li>'.($title==='' ? esc_html__('Former mailing list','yt-news') : NewsletterPreview::literal($title)).'</li>';
            }
            echo '</ul><p>'.esc_html__('Your other subscriptions will stay active.','yt-news').'</p>'
                .'<button type="submit" name="scope" value="list">'.($many
                    ? esc_html__('Unsubscribe from these lists','yt-news')
                    : esc_html__('Unsubscribe from this list','yt-news')).'</button></section></form>';
            return;
        }
        if (!isset($view['scope'])) {
            self::legacyListChoice($view);
        }
        echo '<section><h2>' . esc_html__('All newsletters', 'yt-news') . '</h2>'
            . '<p>' . esc_html__('Stop all newsletters from this website, including any you requested but have yet to confirm.', 'yt-news') . '</p>'
            . '<button type="submit" name="scope" value="all">' . esc_html__('Unsubscribe from all newsletters', 'yt-news') . '</button></section>'
            . '</form>';
    }

    /** Existing confirmation and operator links keep the choice of either scope on one page. */
    private static function legacyListChoice(array $view): void
    {
        if ($view['title'] !== '') {
            echo '<section><h2>' . NewsletterPreview::literal($view['title']) . '</h2>'
                . '<p>' . esc_html__('Leave this list and keep your other subscriptions.', 'yt-news') . '</p>'
                . '<button type="submit" name="scope" value="list">' . esc_html__('Unsubscribe from this list', 'yt-news') . '</button></section>';
        } else {
            echo '<p>' . esc_html__('The original list is unavailable. You can still unsubscribe from all newsletters on this website.', 'yt-news') . '</p>';
        }
    }
}
