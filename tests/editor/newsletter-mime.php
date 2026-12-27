<?php
declare(strict_types=1);

/** Private CLI fixture for newsletter-mime.py. No site bootstrap, database, relay or real addresses. */
use YTNews\{NewsletterLinks, NewsletterMessage, NewsletterProfile, NewsletterRenderer,
    SmtpCredentials, SmtpMail, TestMessage, WordPressMail};
if (PHP_SAPI !== 'cli' || defined('ABSPATH') || function_exists('mail') || function_exists('stream_socket_client')
    || !isset($argv[1]) || !is_file($argv[1].'/wp-includes/pluggable.php')) { exit(2); }
define('ABSPATH', realpath($argv[1]).'/');
define('WPINC', 'wp-includes');
define('YT_NEWS_SMTP_KEY', base64_encode(random_bytes(32)));
$wpdb = (object)['prefix'=>'fixture_'];
function get_current_blog_id(): int { return 1; }
function site_url($path): string { return 'https://site.example.org'.$path; }
function wp_salt($scheme): string { static $salt; return $salt ??= bin2hex(random_bytes(32)); }
function __($s, $domain = null): string { return $s; }
function get_bloginfo($field): string { return $field === 'charset' ? 'UTF-8' : ''; }
foreach (['version','plugin','class-wp-error','pluggable','PHPMailer/Exception','PHPMailer/PHPMailer',
    'PHPMailer/SMTP','class-wp-phpmailer'] as $file) {
    require_once ABSPATH.WPINC.'/'.$file.'.php';
}
foreach (['newsletter-profile','newsletter-content','newsletter-layout','newsletter-media','email-html',
    'email-text','newsletter-renderer','subscribers','unsubscribe-token','newsletter-message','test-message',
    'wordpress-mail','smtp-credentials','smtp-mail'] as $file) {
    require_once __DIR__.'/../../yt-news/includes/class-'.$file.'.php';
}
final class MimeRecorder extends WP_PHPMailer
{
    public string $captured = '';
    public function postSend() {
        if ($this->captured !== '') { throw new LogicException('Unexpected duplicate handoff'); }
        $this->captured = $this->getSentMIMEMessage();
        return true;
    }
}
function item(string $type, array $props=[], array $children=[]): object {
    return (object)['type'=>$type, 'props'=>(object)$props, 'children'=>$children];
}
function expectMime(bool $ok, string $stage): void {
    if (!$ok) { throw new RuntimeException('Fixture failed at '.$stage); }
}
$src='wp-content/uploads/2026/12/sample.jpg';
$images=[['src'=>$src,'url'=>'https://site.example.org/'.$src,'attachment_id'=>5,'variant'=>'full',
    'width'=>640,'height'=>320,'bytes'=>3620,'mime'=>'image/jpeg','sha256'=>hash('sha256','test')]];
$link='https://site.example.org/article?part=1&lang=nl';
$rows=[
    item('panel',['title'=>'A winter morning','content'=>'<p>Daybreak over the water.</p>','link'=>$link,'link_text'=>'Read the feature']),
    item('grid',[],[item('grid_item',['title'=>'Harbour']),item('grid_item',['title'=>'Village','link'=>$link])]),
    item('gallery',[],[item('gallery_item',['image'=>$src,'image_alt'=>'Dawn on the lake','title'=>'A view from the quay'])]),
    item('quotation',['content'=>'<p>Snow in Hà Nội?</p>','author'=>'Élodie']),
    item('list',[],[item('list_item',['content'=>'Today']),item('list_item',['content'=>'Next week','link'=>$link])]),
    item('description_list',[],[item('description_list_item',['title'=>'Forecast','content'=>'Light winds'])]),
    item('alert',['title'=>'Notice','content'=>'Meet at the gate.']),
    item('accordion',[],[item('accordion_item',['title'=>'When?','content'=>'After sunset.','link'=>$link])]),
];
$layout=item('layout',[],[item('section',[],[item('row',[],[item('column',[],$rows)])])]);
$layout->version='5.0.59';
$request='1ed4b8ce-9577-4127-9cec-087dd2b6fc0a';
$readers=['58030cc2-f42d-4631-9ff9-3091996e7d76','926e7591-8d08-43f6-8d4f-6cf776405caf'];
$prefix='https://site.example.org/wp-admin/admin-post.php?action=yt_news_unsubscribe#';
$issuer=new NewsletterLinks($prefix,random_bytes(32));
$to='preview@example.invalid';
$timestamp=1798329600;
$sets=[];
foreach (['en','nl'] as $lang) {
    $profile=NewsletterProfile::defaults('Winter on the lake',$lang);
    $profile['subject']=$lang==='nl'?'Weekoverzicht — café aan het IJsselmeer, foto’s en verhalen ☕':'This week on the water';
    $profile['sender']=$lang==='nl'?'Élodie van Dijk':'Weekly Newsletter';
    $profile['from']='editor@example.org';
    $profile['reply']='reply@example.org';
    $profile['contact']='help@example.org';
    $result=NewsletterRenderer::render(['id'=>3,'revision'=>5,'theme'=>'5.0.59','layout'=>$layout,'profile'=>$profile],$images);
    expectMime($result['issue']==='', 'rendering');
    $mail=$result['artifact'];
    $phpmailer=new MimeRecorder(true);
    $capture=WordPressMail::test($mail,$to,$request,$timestamp,$phpmailer,Closure::fromCallable('wp_mail'));
    expectMime($capture['status']==='captured' && $phpmailer->captured!=='','WordPress capture');
    $parts=[
        'download'=>TestMessage::build($mail,$to,$request,$timestamp),
        'wordpress'=>$phpmailer->captured,
    ];
    foreach ([465,587] as $port) {
        $account=SmtpCredentials::seal($port,'local-test','synthetic-only');
        $parts['smtp'.$port]=SmtpMail::local($mail,$to,$request,$timestamp,$account);
    }
    $personal=[];
    foreach ($readers as $index=>$subscriber) {
        $titles=$index===0 ? [7=>'Weekly'] : [7=>'Weekly',13=>'Events'];
        $links=$issuer($subscriber,$titles);
        $address='reader'.$index.'@example.org';
        $copy=NewsletterMessage::prepare($mail,$address,$profile,$links,$subscriber,$issuer,$titles);
        expectMime($copy !== null && $copy->to===$address,'personalization');
        expectMime(!NewsletterMessage::prepare($mail,$address,$profile,$links,$readers[1-$index],$issuer,$titles),'foreign links');
        expectMime(!NewsletterMessage::prepare($mail,$address,$profile,array_reverse($links),$subscriber,$issuer,$titles),'swapped links');
        $personal[]=['links'=>$links,'text'=>$copy->text,'html'=>$copy->html];
    }
    $sets[]=['profile'=>$profile,'to'=>$to,'id'=>$request,'parts'=>array_map('base64_encode',$parts),
        'html'=>$mail->html,'text'=>$mail->text,'copies'=>$personal];
}
echo json_encode(['wp'=>$wp_version,'php'=>PHP_VERSION,'mailer'=>MimeRecorder::VERSION,'messages'=>$sets],JSON_THROW_ON_ERROR);
