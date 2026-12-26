<?php
/** Standalone form activation on the disposable paired WordPress site only. */
declare(strict_types=1);
use YTNews\Foundation;
use function YTForms\{newsletter_active_plan,newsletter_document,newsletter_entry,newsletter_options,
    newsletter_resolve,newsletter_revoke,newsletter_token};

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || $phase!=='forms_activation'
    || WP_HOME!=='https://rc1.example.invalid' || !is_admin() || !wp_doing_ajax()) exit(2);

/** Keep the form key stable while editing the containing page and moving the section. */
function rc_activation_content(array $form, string $text='Welcome', bool $move=false, bool $dynamic=false): string {
    $section=static fn(array $node): array=>['type'=>'section','children'=>[
        ['type'=>'row','children'=>[['type'=>'column','children'=>[$node]]]]
    ]];
    $intro=$section(['type'=>'headline','props'=>['content'=>$text]]);
    $body=$section($form);
    if ($dynamic) $body['source']=(object)['query'=>'post'];
    $layout=['type'=>'layout','children'=>$move?[$body,$intro]:[$intro,$body]];
    return '<!-- '.wp_json_encode($layout).' -->';
}

function rc_activation_form(string $target): array {
    return ['type'=>'ytf_subscription','props'=>[
        'newsletter_key'=>bin2hex(random_bytes(16)),'newsletter_choice'=>bin2hex(random_bytes(16)),
        'newsletter_mode'=>'subscribe',
        'newsletter_target'=>$target,'newsletter_email'=>'f1','newsletter_consent'=>'f2',
        'button_label'=>'Subscribe',
    ],'children'=>[
        ['type'=>'ytf_field','props'=>['field_type'=>'email','label'=>'My email address','required'=>true]],
        ['type'=>'ytf_field','props'=>['field_type'=>'checkbox','label'=>'Please send the newsletter','required'=>true]],
    ]];
}

/** Ordinary WordPress updates do not carry the builder's save context. */
function rc_activation_update(int $page,string $content): void {
    if (wp_update_post(['ID'=>$page,'post_content'=>wp_slash($content)],true)!==$page)
        throw new RuntimeException('Could not update the disposable activation page');
}

function rc_activation_page(array $form,string $status='publish'): int {
    $id=wp_insert_post(['post_type'=>'page','post_status'=>$status,'post_title'=>'Subscription test',
        'post_content'=>wp_slash(rc_activation_content($form))],true);
    if (is_wp_error($id) || !$id) throw new RuntimeException('Could not create the disposable activation page');
    return $id;
}

class RcActivationReply extends RuntimeException {}

/** The editor reports a collision hash of the full stored post_content including the comment. */
function rc_activation_hash(int $id): string {
    return md5(get_post_field('post_content',$id,'raw'));
}

/** Use the authenticated WordPress hook and actual nonce, without running a licensed builder. */
function rc_activation_choice(int $id,array $form,array $override=[]): bool {
    $action='ytf_newsletter_save';
    $server=$_SERVER;
    $_SERVER['REQUEST_METHOD']='POST';
    $_SERVER['CONTENT_TYPE']='application/x-www-form-urlencoded';
    $_FILES=$_GET=[];
    $choice=isset($override['refresh']) ? [] : ['choice'=>$form['props']['newsletter_choice']];
    $_POST=$_REQUEST=wp_slash($override+$choice+[
        'action'=>$action,'nonce'=>wp_create_nonce($action),'page'=>(string)$id,
        'hash'=>rc_activation_hash($id),'key'=>$form['props']['newsletter_key'],'target'=>$form['props']['newsletter_target'],
    ]);
    $status=200;
    $capture=static function($line,$code) use (&$status) { $status=(int)$code; return $line; };
    $stop=static fn()=>static function() { throw new RcActivationReply(); };
    add_filter('status_header',$capture,10,2);
    add_filter('wp_die_ajax_handler',$stop,PHP_INT_MAX);
    ob_start();
    try {
        do_action('wp_ajax_'.$action);
        throw new RuntimeException('Missing subscription activation response');
    } catch (RcActivationReply) {
        $data=json_decode(ob_get_contents(),true,flags:JSON_THROW_ON_ERROR);
        if ($status===200 && ($data['success']??null)===true) return true;
        if ($status>=400 && $status<500 && ($data['success']??null)===false) return false;
        throw new RuntimeException('Unexpected subscription activation response');
    } finally {
        ob_end_clean();
        remove_filter('status_header',$capture);
        remove_filter('wp_die_ajax_handler',$stop,PHP_INT_MAX);
        $_POST=$_REQUEST=[];
        $_SERVER=$server;
    }
}

/** Both the current plan and a token issued before the edit must still match. */
function rc_activation_same(int $page,string $key,array $before,string $token): bool {
    $active=newsletter_active_plan($page,$key);
    $cached=newsletter_resolve($token);
    return $active && $cached && $active['binding']===$before['binding']
        && $active['revision']===$before['revision'] && $cached['binding']===$before['binding']
        && $cached['notice']===$before['notice'];
}

wp_set_current_user(1);
$people=rc_counts();
$original=newsletter_entry($key);
$targets=array_values(newsletter_options());
rc_check('Private activation hook uses two existing published list choices',
    has_action('wp_ajax_ytf_newsletter_save') && !has_action('wp_ajax_nopriv_ytf_newsletter_save')
    && count($targets)>=2 && (int)$targets[0]===$list && (int)$targets[1]!==$list);
[$first,$second]=$targets;
$form=rc_activation_form($first);
$instance=$form['props']['newsletter_key'];
$document=rc_activation_page($form);
$refresh=['refresh'=>'1'];
rc_check('Publishing a page or refreshing an unapproved form cannot start a subscription',
    !newsletter_entry($instance) && !rc_activation_choice($document,$form,$refresh)
    && !newsletter_entry($instance) && !newsletter_active_plan($document,$instance));
$oldHash=rc_activation_hash($document);
rc_activation_update($document,rc_activation_content($form,'Updated layout'));
foreach ([['nonce'=>'bad'],['target'=>$second],['hash'=>$oldHash],['page'=>[$document]],['refresh'=>'0'],
          ['choice'=>bin2hex(random_bytes(16))],['choice'=>''],['refresh'=>'1','choice'=>$form['props']['newsletter_choice']],
          ['key'=>bin2hex(random_bytes(16))],['unexpected'=>'1']] as $index=>$bad) {
    rc_check('Reject a malformed or stale activation request '.($index+1),
        !rc_activation_choice($document,$form,$bad) && !newsletter_entry($instance));
}
$deny=static function(array $caps): array { unset($caps['edit_theme_options']); return $caps; };
add_filter('user_has_cap',$deny);
$denied=rc_activation_choice($document,$form);
remove_filter('user_has_cap',$deny);
rc_check('Missing theme permissions prevent activation despite a current nonce',!$denied && !newsletter_entry($instance));
rc_check('The explicit choice activates the published form without a separate review',
    rc_activation_choice($document,$form) && ($active=newsletter_active_plan($document,$instance))
    && $active['notice']['list']===$list && $active['mode']==='subscribe'
    && $active['email']==='f1' && $active['consent']==='f2');
$ticket=newsletter_token($active);
$path=newsletter_document($document)['nodes'][$instance]['path'];
$sameHash=rc_activation_hash($document);
$changeTime=static function(array $data): array {
    if ($data['post_type']==='page') $data['post_modified_gmt']='2021-05-01 12:00:00';
    return $data;
};
add_filter('wp_insert_post_data',$changeTime);
rc_activation_update($document,rc_activation_content($form,'Updated layout'));
remove_filter('wp_insert_post_data',$changeTime);
rc_check('A timestamp-only save and repeated selection keep the original connection',
    get_post_field('post_modified_gmt',$document,'raw')==='2021-05-01 12:00:00'
    && rc_activation_hash($document)===$sameHash && rc_activation_same($document,$instance,$active,$ticket)
    && rc_activation_choice($document,$form) && rc_activation_same($document,$instance,$active,$ticket));
rc_activation_update($document,rc_activation_content($form,'Unrelated article update'));
rc_check('Changing unrelated page copy preserves the binding and cached visitor token',
    rc_activation_same($document,$instance,$active,$ticket));
rc_activation_update($document,rc_activation_content($form,'Moved subscription section',true));
rc_check('Moving the section retains the same subscription and valid cached token',
    newsletter_document($document)['nodes'][$instance]['path']!==$path
    && rc_activation_same($document,$instance,$active,$ticket));
$copy=rc_activation_page($form);
rc_check('Copying an existing key to another page cannot transfer its binding',
    !rc_activation_choice($copy,$form) && !newsletter_active_plan($copy,$instance)
    && rc_activation_same($document,$instance,$active,$ticket));

$form['children'][0]['props']['label']='Email for newsletter delivery';
rc_activation_update($document,rc_activation_content($form,'Edited label',true));
rc_check('A field label edit invalidates the old token and an authorized refresh reconnects the same choice',
    !newsletter_active_plan($document,$instance) && !newsletter_resolve($ticket)
    && rc_activation_choice($document,$form,$refresh) && ($edited=newsletter_active_plan($document,$instance))
    && $edited['notice']===$active['notice'] && !newsletter_resolve($ticket));
$editedTicket=newsletter_token($edited);
rc_check('An administrator can disable a form activated on save',
    newsletter_revoke($document,$instance,$edited['revision']) && !newsletter_resolve($editedTicket));
$revoked=newsletter_entry($instance);
rc_activation_update($document,rc_activation_content($form,'Updated after disable'));
rc_check('Neither refresh nor selecting the list again can undo an explicit revocation',
    !rc_activation_choice($document,$form,$refresh) && !rc_activation_choice($document,$form)
    && !newsletter_active_plan($document,$instance) && !newsletter_resolve($editedTicket)
    && newsletter_entry($instance)===$revoked);

foreach (['form','ancestor','field'] as $part) {
    $dynamic=rc_activation_form($first);
    $source=['query'=>'post'];
    if ($part==='form') $dynamic['source']=$source;
    if ($part==='field') $dynamic['children'][0]['source']=$source;
    $id=rc_activation_page($dynamic);
    if ($part==='ancestor') rc_activation_update($id,rc_activation_content($dynamic,'Dynamic ancestor',false,true));
    rc_check('A dynamic source on the '.$part.' prevents activation',
        !rc_activation_choice($id,$dynamic) && !newsletter_entry($dynamic['props']['newsletter_key']));
}
$mixed=rc_activation_form($first);
$mixed['props']['newsletter_mode']='mixed';
$mixed['props']['recipient']='owner@example.org';
$mixed['children'][1]['props']['required']=false;
$id=rc_activation_page($mixed);
rc_check('Combined contact forms still need explicit manual authorization',
    !rc_activation_choice($id,$mixed) && !newsletter_entry($mixed['props']['newsletter_key']));
$draft=rc_activation_form($first);
rc_check('An unpublished page cannot activate a subscription',
    !rc_activation_choice(rc_activation_page($draft,'draft'),$draft) && !newsletter_entry($draft['props']['newsletter_key']));

// Start each case with a different working form. A preceding rejection cannot mask a failure.
foreach (['mapping','type','consent','list'] as $change) {
    $candidate=rc_activation_form($first);
    $identity=$candidate['props']['newsletter_key'];
    $id=rc_activation_page($candidate);
    if (!rc_activation_choice($id,$candidate) || !($plan=newsletter_active_plan($id,$identity)))
        throw new RuntimeException('Missing activation before change test');
    $cached=newsletter_token($plan);
    switch ($change) {
        case 'mapping': $candidate['props']['newsletter_email']='f2'; break;
        case 'type': $candidate['children'][0]['props']['field_type']='text'; break;
        case 'consent': $candidate['children'][1]['props']['required']=false; break;
        case 'list':
            $candidate['props']['newsletter_target']=$second;
            $candidate['props']['newsletter_choice']=bin2hex(random_bytes(16));
            break;
    }
    rc_activation_update($id,rc_activation_content($candidate,'Changed subscription'));
    rc_check('Changing the '.$change.' invalidates both the active plan and the old token',
        !newsletter_active_plan($id,$identity) && !newsletter_resolve($cached)
        && !rc_activation_choice($id,$candidate,$refresh) && !newsletter_active_plan($id,$identity));
    if ($change!=='list') {
        rc_check('A deliberate selection cannot authorize invalid '.$change.' settings',
            !rc_activation_choice($id,$candidate) && !newsletter_active_plan($id,$identity));
    }
}

rc_check('A new deliberate choice connects a different list and leaves the old token invalid',
    rc_activation_choice($id,$candidate) && ($current=newsletter_active_plan($id,$identity))
    && $current['notice']['list']===(int)$second && $current['binding']!==$plan['binding']
    && !newsletter_resolve($cached));
$prior=newsletter_token($current);
rc_check('Replacing the secondary notice disables the stale target and cached token',
    $p->publish((int)$second,$current['notice']['version'],'Updated subscription wording.','Test publisher','en')===true
    && !newsletter_active_plan($id,$identity) && !newsletter_resolve($prior)
    && !rc_activation_choice($id,$candidate,$refresh) && !rc_activation_choice($id,$candidate));
$replacement=array_values(newsletter_options())[1];
$candidate['props']['newsletter_target']=$replacement;
$candidate['props']['newsletter_choice']=bin2hex(random_bytes(16));
rc_activation_update($id,rc_activation_content($candidate,'Updated notice'));
rc_check('A different consent notice requires a deliberate choice even for the same list',
    (int)$replacement===(int)$second && $replacement!==$second && !rc_activation_choice($id,$candidate,$refresh)
    && rc_activation_choice($id,$candidate) && ($renewed=newsletter_active_plan($id,$identity))
    && $renewed['notice']['version']===$current['notice']['version']+1 && !newsletter_resolve($prior));
rc_check('Activation leaves the earlier binding, subscriber, membership, consent and delivery state untouched',
    newsletter_entry($key)===$original && rc_counts()===$people
    && get_option(Foundation::STATE)['dispatch_inhibited']===true && $GLOBALS['rc_mail_attempts']===0);
file_put_contents($work.'/activated-forms',json_encode([[$id,$identity],[$document,$instance]],JSON_THROW_ON_ERROR));
