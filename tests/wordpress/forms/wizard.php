<?php
/** Real dashboard markup and admin-post handlers on a separate fresh installation. */
declare(strict_types=1);
use YTNews\{Admin,Foundation,NewsletterDrafts,OptIn,VisitorContact};
use function YTForms\newsletter_options;
if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')
    || getenv('YT_NEWS_DISPOSABLE')!=='yes' || !in_array(getenv('RC_WIZARD'),['yes','later'],true)
    || !str_starts_with($table_prefix,'wiz_') || WP_HOME!=='https://rc1.example.invalid') exit(2);

// The plugins screen also asks WordPress.org for updates. Keep the fixture offline
// and exercise the real activation hook without invoking that unrelated request.
remove_action('load-plugins.php', 'wp_update_plugins');
ini_set('display_errors', 'stderr');

function rc_step(): string {
    return get_option('yt_news_first_newsletter_v1',[])['step']??'';
}
function rc_wizard_panel(string $step): string {
    global $f,$work;
    $_GET=['page'=>'yt-news'];
    ob_start();
    (new Admin($f))->overview();
    $html=ob_get_clean();
    $_GET=[];
    $tags=new WP_HTML_Tag_Processor($html);
    $visible=$tags->next_tag(['class_name'=>'ytn-wizard']);
    if (rc_step()!==$step || (in_array($step,['skipped','done'],true)
        ? $visible : (!$visible || $tags->get_attribute('data-step')!==$step))) {
        throw new RuntimeException('Unexpected dashboard step');
    }
    if (getenv('RC_LIST_BROWSER')==='yes' && getenv('RC_WIZARD')==='yes') file_put_contents($work.'/wizard-'.$step.'.html',$html);
    return $html;
}
function rc_wizard_fields(string $html,string $task): array {
    $css=in_array($task,['resume','skip','later'],true)?$task:'primary';
    $tags=new WP_HTML_Tag_Processor($html);
    if (!$tags->next_tag(['tag_name'=>'FORM','class_name'=>'ytn-wizard-'.$css])
        || $tags->get_attribute('method')!=='post' || $tags->get_attribute('action')!==admin_url('admin-post.php'))
        throw new RuntimeException('Missing wizard form');
    $fields=[];
    while ($tags->next_tag(['tag_closers'=>'visit'])) {
        if ($tags->get_tag()==='FORM') break;
        if ($tags->get_tag()!=='INPUT' || $tags->get_attribute('type')!=='hidden') continue;
        $key=$tags->get_attribute('name');
        if (!$key || isset($fields[$key])) throw new RuntimeException('Invalid wizard fields');
        $fields[$key]=(string)$tags->get_attribute('value');
    }
    if (($fields['action']??'')!=='yt_news_wizard' || ($fields['task']??'')!==$task || empty($fields['_wpnonce']))
        throw new RuntimeException('Missing wizard fields');
    return $fields;
}
class RcWizardReply extends RuntimeException {}
function rc_wizard_request(array $fields,string $method='POST',bool $activation=false): string {
    $die=static fn()=>static function($message,$title,$opts){
        throw new RcWizardReply('rejected-'.($opts['response']??0));
    };
    $redirect=static function(string $url,int $status) {
        if (!str_starts_with($url,WP_HOME.'/') || !in_array($status,[302,303],true)) throw new RuntimeException('Wrong redirect');
        parse_str((string)wp_parse_url($url,PHP_URL_QUERY),$args);
        if (isset($args['yt_news_editor'],$args['yt_news_guard'])) throw new RcWizardReply('editor');
        if (($args['page']??'')!=='yt-news') throw new RuntimeException('Unexpected wizard destination');
        throw new RcWizardReply(isset($args['setup_error'])?'invalid':'dashboard');
    };
    add_filter('wp_die_handler',$die);
    add_filter('wp_redirect',$redirect,10,2);
    $_SERVER['REQUEST_METHOD']=$method;
    $_REQUEST=wp_slash($fields);
    if ($method==='POST') $_POST=$_REQUEST;
    else $_GET=$_REQUEST;
    try {
        do_action($activation?'load-plugins.php':'admin_post_yt_news_wizard');
        return 'none';
    } catch (RcWizardReply $r) {
        return $r->getMessage();
    } finally {
        remove_filter('wp_die_handler',$die);
        remove_filter('wp_redirect',$redirect);
        $_SERVER['REQUEST_METHOD']='GET';
        $_GET=$_POST=$_REQUEST=[];
    }
}

if ($phase==='wizard_later') {
    rc_check('Bulk activation does not redirect',rc_wizard_request(['activate'=>'true'],'GET',true)==='none');
    rc_check('Bulk activation still offers setup on the dashboard',
        rc_wizard_request(rc_wizard_fields(rc_wizard_panel('welcome'),'begin'))==='dashboard' && rc_step()==='list');
    $list=['yt_news_title'=>'Monthly','controller'=>'Publisher','notice'=>'I agree to receive Monthly.','locale'=>'en'];
    rc_check('List creation works before installing the editor',
        rc_wizard_request($list+rc_wizard_fields(rc_wizard_panel('list'),'list'))==='dashboard' && rc_step()==='contact');
    rc_check('Deferring signup leaves the contact page unset',
        rc_wizard_request(rc_wizard_fields(rc_wizard_panel('contact'),'later'))==='dashboard'
        && VisitorContact::status()==='not_configured' && rc_step()==='draft');
    $html=rc_wizard_panel('draft');
    rc_check('Missing editor still allows exit without creating a draft',!str_contains($html,'name="layout"')
        && rc_wizard_request(rc_wizard_fields($html,'skip'))==='dashboard' && rc_step()==='skipped'
        && NewsletterDrafts::count()===0 && count($f->lists())===1);
    return;
}
if ($phase==='wizard_welcome') {
    rc_check('New site receives a single activation redirect',
        rc_wizard_request(['activate'=>'true'],'GET',true)==='dashboard'
        && rc_wizard_request(['activate'=>'true'],'GET',true)==='none');
    $html=rc_wizard_panel('welcome');
    $begin=rc_wizard_fields($html,'begin');
    $skip=rc_wizard_fields($html,'skip');
    rc_check('First load leaves newsletter storage uninitialized',!$f->readiness()['ready']
        && has_action('admin_post_yt_news_wizard') && !has_action('admin_post_nopriv_yt_news_wizard'));
    rc_check('Wizard rejects GET',rc_wizard_request($begin,'GET')==='rejected-403');
    rc_check('Wizard rejects an invalid nonce',rc_wizard_request(['_wpnonce'=>'bogus']+$begin)==='rejected-403');
    wp_set_current_user(0);
    rc_check('Wizard rejects unauthenticated changes',rc_wizard_request($skip)==='rejected-403');
    wp_set_current_user(1);
    rc_check('Skip without setup',rc_step()==='welcome' && rc_wizard_request($skip)==='dashboard'
        && rc_step()==='skipped' && !$f->readiness()['ready']);
    rc_check('Welcome page from before skip cannot start setup',rc_wizard_request($begin)==='rejected-403'
        && rc_step()==='skipped' && !$f->readiness()['ready']);
    switch_theme($stub?'rc-stub':'yootheme');
    deactivate_plugins([$forms,$news]);
    return;
}
if ($phase==='wizard_audience') {
    rc_check('Reactivation respects skip',rc_step()==='skipped' && !$f->readiness()['ready']
        && rc_wizard_request(['activate'=>'true'],'GET',true)==='none');
    rc_check('Resume from the regular dashboard',
        rc_wizard_request(rc_wizard_fields(rc_wizard_panel('skipped'),'resume'))==='dashboard' && rc_step()==='welcome');
    rc_check('Starting explicitly initializes storage',
        rc_wizard_request(rc_wizard_fields(rc_wizard_panel('welcome'),'begin'))==='dashboard' && $f->readiness()['ready']);
    $fields=rc_wizard_fields(rc_wizard_panel('list'),'list');
    $list=['yt_news_title'=>'Weekly','controller'=>'Publisher','notice'=>'I agree to receive Weekly.','locale'=>'en'];
    rc_check('Invalid consent cannot leave a partial list',
        rc_wizard_request(['notice'=>'']+$list+$fields)==='invalid' && rc_step()==='list' && $f->lists()===[]);
    $save=$list+rc_wizard_fields(rc_wizard_panel('list'),'list');
    rc_check('Wizard saves a list and notice together',rc_wizard_request($save)==='dashboard'
        && rc_step()==='contact' && count($f->lists())===1 && (int)$f->lists()[0]['purpose_version']===1);
    rc_check('Replaying a saved list creates no duplicate',rc_wizard_request($save)==='rejected-403' && count($f->lists())===1);
    $contact=wp_insert_post(['post_title'=>'Contact','post_type'=>'page','post_status'=>'publish']);
    $hidden=wp_insert_post(['post_title'=>'Private','post_type'=>'page','post_status'=>'private']);
    $html=rc_wizard_panel('contact');
    rc_check('A contact page may be deferred',!empty(rc_wizard_fields($html,'later')));
    rc_check('An unpublished contact page cannot enable signups',$hidden>0 &&
        rc_wizard_request(['page_id'=>(string)$hidden]+rc_wizard_fields($html,'contact'))==='invalid'
        && rc_step()==='contact' && VisitorContact::status()==='not_configured');
    rc_check('Skipping after the list preserves it',
        rc_wizard_request(rc_wizard_fields(rc_wizard_panel('contact'),'skip'))==='dashboard'
        && rc_step()==='skipped' && count($f->lists())===1);
    rc_check('Resume continues without a second list',
        rc_wizard_request(rc_wizard_fields(rc_wizard_panel('skipped'),'resume'))==='dashboard' && rc_step()==='contact');
    rc_check('Published page and confirmations enable the list in YT Forms',
        $contact>0 && rc_wizard_request(['page_id'=>(string)$contact]+rc_wizard_fields(rc_wizard_panel('contact'),'contact'))==='dashboard'
        && VisitorContact::status()==='ready' && (new OptIn($wpdb))->readiness()==='ready'
        && count(newsletter_options())===1 && rc_step()==='draft');
    return;
}
if ($phase!=='wizard_draft') throw new RuntimeException('Unexpected wizard phase');
$fields=rc_wizard_fields(rc_wizard_panel('draft'),'draft');
rc_check('Invalid draft title keeps wizard open',rc_wizard_request(['title'=>'','layout'=>'sample']+$fields)==='invalid'
    && rc_step()==='draft' && NewsletterDrafts::count()===0);
$draft=['title'=>'First edition','layout'=>'sample']+rc_wizard_fields(rc_wizard_panel('draft'),'draft');
rc_check('First draft produces an editor link',rc_wizard_request($draft)==='editor' && rc_step()==='done');
$id=(int)$wpdb->get_var("SELECT ID FROM {$wpdb->posts} WHERE post_type='yt_news_draft'");
rc_check('Draft stays private and retains its title',get_post_status($id)==='private'
    && (NewsletterDrafts::find($id)['title']??'')==='First edition');
rc_check('Replaying draft submission does not create a second draft',rc_wizard_request($draft)==='rejected-403'
    && NewsletterDrafts::count()===1 && rc_wizard_panel('done')!=='');
rc_check('Wizard creates no subscribers or messages',$s->subscriber_count()===0 && $GLOBALS['rc_mail_attempts']===0
    && get_option(Foundation::STATE)['dispatch_inhibited']===true);
