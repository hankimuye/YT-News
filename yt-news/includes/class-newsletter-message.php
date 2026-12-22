<?php
declare(strict_types=1);
namespace YTNews;

if (!defined('ABSPATH')) { exit; }

/** Created once by Withdrawal after checking the site's private recipient endpoint. */
final readonly class NewsletterLinks
{
    private \SensitiveParameterValue $key;

    public function __construct(private string $prefix, #[\SensitiveParameter] string $key)
    {
        $this->key=new \SensitiveParameterValue($key);
    }

    public function __debugInfo(): array { return []; }
    public function __serialize(): array { throw new \LogicException('Private newsletter links cannot be stored.'); }

    /** Bind the destination and link issuer without retaining private unsubscribe tokens. */
    public function binding(): string
    {
        return hash_hmac('sha256',$this->prefix,$this->key->getValue());
    }

    /** The caller supplies only the origins that still match this recipient's approved consent. */
    public function __invoke(#[\SensitiveParameter] string $subscriber, array $titles): ?array
    {
        $lists=array_keys($titles);
        $links=[];
        foreach (['list','all'] as $scope) {
            $token=UnsubscribeToken::sealNewsletter($subscriber,$lists,$scope,$this->key->getValue());
            if (!$token) { return null; }
            $links[$scope]=$this->prefix.$token;
        }
        return $links;
    }

    /** Never allow a link from another recipient, list, site, test fixture or operator session. */
    public function matches(#[\SensitiveParameter] array $links, #[\SensitiveParameter] string $subscriber,
        array $lists): bool
    {
        if (array_keys($links)!==['list','all']) { return false; }
        sort($lists,SORT_REGULAR);
        foreach ($links as $scope=>$url) {
            if (!is_string($url) || !str_starts_with($url,$this->prefix) || strlen($url)>EmailArtifact::URL_BYTES
                || strlen(htmlspecialchars($url,ENT_QUOTES | ENT_HTML5,'UTF-8'))>EmailArtifact::URL_BYTES) { return false; }
            $claim=UnsubscribeToken::openNewsletter(substr($url,strlen($this->prefix)),$this->key->getValue());
            if ($claim!==['id'=>$subscriber,'lists'=>$lists,'scope'=>$scope]) { return false; }
        }
        return true;
    }
}

/** A single short-lived copy. No send method, storage, headers or callbacks. */
final readonly class NewsletterMessage implements \JsonSerializable
{
    private function __construct(
        #[\SensitiveParameter] public string $to, public string $subject, public string $sender,
        public string $from, public string $reply, #[\SensitiveParameter] public string $html,
        #[\SensitiveParameter] public string $text
    ) {}

    public function __debugInfo(): array { return []; }
    public function jsonSerialize(): mixed { return null; }
    public function __serialize(): array { throw new \LogicException('Private newsletter messages cannot be stored.'); }

    /** Personalise both alternatives from the same verified list links, without re-rendering any articles. */
    public static function prepare(EmailArtifact $mail, #[\SensitiveParameter] string $address, array $route,
        #[\SensitiveParameter] array $links, #[\SensitiveParameter] string $subscriber, NewsletterLinks $issuer,
        array $titles): ?self
    {
        $profile=$mail->profile;
        if (NewsletterProfile::issue($profile)!=='' || !NewsletterProfile::mailAddress($profile['from'])
            || !NewsletterProfile::mailAddress($address) || Subscribers::canonical($address)!==$address
            || !NewsletterProfile::senderName($route['sender']??null) || !NewsletterProfile::mailAddress($route['from']??null)
            || !$issuer->matches($links,$subscriber,array_keys($titles))) { return null; }

        foreach ($titles as $title) {
            if (!is_string($title) || strlen($title)>191 || preg_match('/[^\p{Z}\p{C}\p{M}]/u',$title)!==1
                || preg_match('/[<>\p{Cc}\p{Zl}\p{Zp}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u',$title)
                || stripos($title,$address)!==false) {
                return null;
            }
        }

        // The approved sender override applies to the envelope. Retain the frozen footer identity and contact.
        $original=NewsletterRenderer::footer($profile['lang']);
        $replacement=$original;
        $nl=$profile['lang']==='nl';
        if (count($titles)>1) {
            $replacement['list']=$nl?'Afmelden voor deze lijsten':'Unsubscribe from these lists';
            $replacement['notice']=$nl?'De eerste optie geldt alleen voor de lijsten van deze nieuwsbrief.'
                :'The first option covers only the lists used for this newsletter.';
        } else {
            $replacement['notice']=$nl?'De eerste optie geldt alleen voor de lijst van deze nieuwsbrief.'
                :'The first option covers only the list used for this newsletter.';
        }
        $items=[
            ['label'=>$replacement['list'],'url'=>$links['list']],
            ['label'=>$replacement['all'],'url'=>$links['all']],
        ];
        $suffix=EmailText::render([],$profile,$original);
        if (!str_ends_with($mail->text,$suffix) || strlen($mail->text)<=strlen($suffix)
            || stripos($mail->html,'action=yt_news_unsubscribe')!==false
            || stripos($mail->text,'action=yt_news_unsubscribe')!==false) { return null; }
        $html=EmailHtml::replaceFooter($mail,$original,$profile,$replacement,$items);
        if ($html===null || strlen($html)>102400) { return null; }
        $text=substr($mail->text,0,-strlen($suffix)).EmailText::render([],$profile,$replacement,$items);
        if (strlen($text)>524288 || preg_match('//u',$html)!==1 || preg_match('//u',$text)!==1
            || stripos($html,'#yt-news-unsubscribe-')!==false || stripos($text,'#yt-news-unsubscribe-')!==false) {
            return null;
        }
        return new self($address,$profile['subject'],$route['sender'],$route['from'],$profile['reply'],$html,$text);
    }
}
