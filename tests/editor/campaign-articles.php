<?php
declare(strict_types=1);

/** Offline approval checks. Real section metadata, renderer and envelopes, synthetic posts and DB. */
use YTNews\{CampaignApprovalLocks,CampaignArtifact,Campaigns,NewsletterArticles,NewsletterProfile,NewsletterRenderer};

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH', __DIR__.'/');
const ARRAY_A = 'ARRAY_A';
foreach (['newsletter-profile','newsletter-content','newsletter-layout','newsletter-media','newsletter-articles',
    'visitor-contact','email-html','email-text','newsletter-renderer','campaign-artifact','campaigns',
    'campaign-approval-locks'] as $name) {
    require __DIR__.'/../../yt-news/includes/class-'.$name.'.php';
}

function check(bool $ok, string $test): void
{
    if (!$ok) { throw new RuntimeException($test); }
    echo 'PASS '.$test.PHP_EOL;
}

final class WP_Error {
    public function __construct(public string $code, public string $message) {}
}
final class WP_Post {
    public string $post_type = 'post', $post_status = 'publish', $post_password = '', $post_title = 'Saved story';
    public function __construct(public int $ID, public string $url) {}
}
function __($s, $domain) { return $s; }
function esc_html($s) { return htmlspecialchars($s, ENT_QUOTES); }
function wp_parse_url($url) { return parse_url($url); }
function home_url($path) { return 'https://site.example.org'.$path; }
function wp_strip_all_tags($s) { return strip_tags($s); }
function current_user_can($permission, $id) { return $permission === 'read_post'; }
function is_post_publicly_viewable($p) { return $p->post_status === 'publish'; }
function post_password_required($p) { return $p->post_password !== ''; }
function apply_filters($hook, $value, $id) { return $hook === 'yt_news_article_public' && $GLOBALS['eligible']; }
function get_permalink($p) { return $p->url; }
function get_posts($args) {
    $GLOBALS['queries'][] = $args;
    return [$GLOBALS['post']];
}

$db = new class {
    public string $posts = 'wp_posts', $last_error = '';
    public array $queries = [], $rows = [['ID'=>'71','post_name'=>'story']];
    public function prepare($sql, $table, ...$args) {
        if ($table !== $this->posts || $args !== [71]) { throw new RuntimeException('Unexpected post query'); }
        return $sql;
    }
    public function get_results($sql, $mode) {
        $this->queries[] = $sql;
        return $this->rows;
    }
};
$queries = [];
$eligible = true;
$url = home_url('/story/');
$post = new WP_Post(71, $url);
$section = NewsletterArticles::section([['id'=>71, 'url'=>$url, 'title'=>'Saved story']], ['mode'=>'manual']);
$layout = (object)['type'=>'layout','version'=>'5.0.59','children'=>[$section]];
$result = NewsletterRenderer::render(['profile'=>NewsletterProfile::defaults('This week'), 'id'=>2,
    'revision'=>9,'theme'=>'5.0.59','layout'=>$layout], []);
$mail = $result['artifact'];
check($mail && str_contains($mail->html, $url) && str_contains($mail->text, $url)
    && !str_contains($mail->html.$mail->text, $section->props->yt_news_articles), 'Email keeps the article link and omits the private source');
$legacy = CampaignArtifact::pack($mail);
check($legacy && CampaignArtifact::open($legacy, $mail->digest, $refs) == $mail && $refs === []
    && !str_contains($legacy, '"articles"') && CampaignArtifact::pack($mail, []) === $legacy,
    'The existing envelope stays byte-identical without tracked articles');
check(Campaigns::checkArticles([]) === true && CampaignApprovalLocks::articleState($db, [], true) === []
    && !$queries && !$db->queries, 'Untracked copies do not perform post checks or take locks');

check(Campaigns::checkDraftArticles($layout, $articles) === true && $articles === [['id'=>71,'url'=>$url]]
    && count($queries) === 1 && $queries[0]['post__in'] === [71] && $queries[0]['posts_per_page'] === 1,
    'Preparing a copy checks the selected post even without builder privileges');
$payload = CampaignArtifact::pack($mail, $articles);
$copy = CampaignArtifact::open($payload, $mail->digest, $frozen);
check($frozen === $articles && $copy == $mail && $payload !== $legacy && count($queries) === 1,
    'Article identities survive an envelope round trip without reading a post or changing the message');
foreach ([[], [['id'=>71, 'url'=>'http://site.example.org/']], [['id'=>'71','url'=>$url]],
    [$articles[0],$articles[0]], [$articles[0]+['extra'=>1]], null] as $invalid) {
    $broken = json_decode($payload, true);
    if ($invalid === null) { unset($broken['articles']); } else { $broken['articles'] = $invalid; }
    if (CampaignArtifact::open(json_encode($broken), $mail->digest, $refs) !== null || $refs !== []) {
        throw new RuntimeException('Invalid article envelope');
    }
}
check(CampaignArtifact::open(str_replace('"envelope":2', '"envelope":1', $payload), $mail->digest) === null,
    'Missing, empty, malformed, duplicate or unexpected article metadata invalidates the envelope');

$campaign = ['articles'=>$frozen];
$articleIssue = null;
$post->post_title = 'New title after preparation';
$state = CampaignApprovalLocks::reviewArticles($db, $campaign, $articleIssue);
check($state === $db->rows && $articleIssue === null && count($queries) === 2
    && !str_contains($db->queries[0], 'FOR UPDATE'), 'Approval preflight verifies the saved URL independently of later title changes');
$db->rows[0]['post_name'] = 'moved';
check(CampaignApprovalLocks::articleState($db, $campaign, true) !== $state
    && str_ends_with($db->queries[1], 'FOR UPDATE') && count($queries) === 2,
    'A concurrent slug change is visible to the locking read without resolving content again');
$db->rows = [];
check(CampaignApprovalLocks::articleState($db, $campaign, true) === null,
    'A post that stops matching the locked publication query cannot pass');
$post->url = home_url('/moved/');
check(CampaignApprovalLocks::reviewArticles($db, $campaign, $articleIssue) === null
    && $articleIssue->code === 'article_link', 'A different permalink blocks a new approval');
$post->url = $url;
$eligible = false;
check(Campaigns::checkArticles($campaign)->code === 'article_unavailable',
    'The site visibility filter can veto an approval');
$eligible = true;
$post->post_status = 'private';
check(Campaigns::checkDraftArticles($layout)->code === 'article_unavailable'
    && Campaigns::checkArticles($campaign)->code === 'article_unavailable',
    'Making the article private blocks both preparation and new approval');
$before = count($queries);
check(CampaignArtifact::open($payload, $mail->digest) == $mail && count($queries) === $before,
    'Later reads preserve the frozen alternatives without running a content query');
