<?php
declare(strict_types=1);
namespace YTNews;

/** Exercise the actual alternative serializers and per-reader personalization without a transport. */
if (PHP_SAPI!=='cli' || defined('ABSPATH')) { exit(1); }
define('ABSPATH',__DIR__.'/');
const PLUGIN=__DIR__.'/../../yt-news/includes/';
foreach (['subscribers','newsletter-profile','newsletter-renderer','newsletter-message','email-html','email-text'] as $file) {
    require PLUGIN.'class-'.$file.'.php';
}
if (extension_loaded('sodium')) {
    require PLUGIN.'class-unsubscribe-token.php';
    echo "Using the plugin token implementation\n";
} else {
    // The minimal PHP Playground build has no Sodium. Stand in only for token storage and lookup.
    // No token produced here can be used outside this process.
    final class UnsubscribeToken {
        private static array $claims=[];
        public static function sealNewsletter(string $id,array $lists,string $scope,string $key): string {
            sort($lists);
            $token='fixture-'.str_pad((string)count(self::$claims),8,'0',STR_PAD_LEFT);
            self::$claims[$token]=compact('id','lists','scope');
            return $token;
        }
        public static function openNewsletter(string $token,string $key): array|false {
            return self::$claims[$token]??false;
        }
    }
    echo "Using process-local token fixtures\n";
}
function check(bool $condition,string $label): void {
    if (!$condition) { throw new \RuntimeException($label); }
    echo "PASS $label\n";
}
$profile=NewsletterProfile::defaults('Nieuws van het eiland','nl_NL');
$profile['from']='news@example.org';
$profile['reply']='reply@example.org';
$profile['contact']='contact@example.org';
$route=['sender'=>$profile['sender'],'from'=>$profile['from']];
$footer=NewsletterRenderer::footer('nl');
$body='Nieuws voor december';
$block=['type'=>'text','align'=>'left','tokens'=>[['type'=>'text','value'=>$body]]];
$sections=[['rows'=>[['columns'=>[['blocks'=>[$block]]]]]]];
$mail=new EmailArtifact(1,1,'5.0.59',$profile,[],EmailHtml::render($sections,$profile,$footer),
    EmailText::render($sections,$profile,$footer),[]);
$prefix='https://example.invalid/?action=yt_news_unsubscribe&token=';
$issuer=new NewsletterLinks($prefix,random_bytes(32));
$seen=$destinations=[];
for ($n=1;$n<=1000;$n++) {
    $id=sprintf('10000000-0000-4000-8000-%012d',$n);
    $address="reader$n@example.org";
    $titles=$n%2 ? [2=>'Eilandnieuws'] : [8=>'Agenda',2=>'Eilandnieuws'];
    $links=$issuer($id,$titles);
    if (!$links) { throw new \RuntimeException("Link generation failed at $n"); }
    $copy=NewsletterMessage::prepare($mail,$address,$route,$links,$id,$issuer,$titles);
    if (!$copy || $copy->to!==$address || $copy->subject!==$profile['subject'] || isset($destinations[$address])) {
        throw new \RuntimeException("Incorrect envelope at $n");
    }
    $destinations[$address]=true;
    foreach ([htmlspecialchars_decode($copy->html,ENT_QUOTES|ENT_HTML5),$copy->text] as $part) {
        if (substr_count($part,$prefix)!==2 || !str_contains($part,$body) || str_contains($part,'#yt-news-unsubscribe-')
            || preg_match('/reader[0-9]+@example\.org/',$part)) {
            throw new \RuntimeException("Invalid message content at $n");
        }
        foreach ($links as $link) {
            if (substr_count($part,$link)!==1) { throw new \RuntimeException("Incorrect personal link at $n"); }
        }
    }
    foreach ($links as $link) {
        if (isset($seen[$link])) { throw new \RuntimeException("Link repeated at $n"); }
        $seen[$link]=true;
    }
    if ($n===1) { $first=$links; }
}
check(count($destinations)===1000,'1,000 different recipients each have a personalized HTML and plain-text copy');
check(count($seen)===2000,'Both alternatives contain only the same two personal links per recipient');
check(NewsletterMessage::prepare($mail,$address,$route,$first,$id,$issuer,$titles)===null,
    'The last recipient cannot use the first recipient’s links');
