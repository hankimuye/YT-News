<?php
/** First and last list operations on the disposable paired site. */
declare(strict_types=1);

use YTNews\{Admin,Foundation};
use function YTForms\newsletter_options;

if (!defined('RC_ISOLATED') || !RC_ISOLATED || PHP_SAPI!=='cli' || function_exists('mail')) exit(2);

/** Use the real form action, nonce, request key and revision from the rendered admin screen. */
function rc_list_form(int $id=0): array {
    global $f;
    $_GET=$_REQUEST=$id ? ['edit_list'=>(string)$id] : [];
    ob_start();
    (new Admin($f))->list_page();
    $page=ob_get_clean();
    if (getenv('RC_LIST_BROWSER')==='yes' && !$id && $GLOBALS['phase']==='list_setup') {
        file_put_contents(getcwd().'/lists.html',$page);
    }
    $html=new WP_HTML_Tag_Processor($page);
    $_GET=$_REQUEST=[];
    if (!$html->next_tag('FORM')) throw new RuntimeException('List form missing');
    $fields=[];
    while ($html->next_tag() && $html->get_tag()!=='FORM') {
        $name=$html->get_attribute('name');
        if (is_string($name) && in_array($html->get_tag(),['INPUT','TEXTAREA','SELECT'],true))
            $fields[$name]=(string)$html->get_attribute('value');
    }
    if (($fields['action']??'')!==($id?'yt_news_edit_list':'yt_news_create_list')
        || empty($fields['_wpnonce']) || ($id && ($fields['list_id']??'')!==(string)$id))
        throw new RuntimeException('Wrong list form');
    return $fields;
}

class RcListRedirect extends RuntimeException {}
function rc_list_redirect(string $location): never {
    parse_str((string)wp_parse_url($location,PHP_URL_QUERY),$args);
    if (($args['page']??'')!=='yt-news-lists' || empty($args['yt_news_result']))
        throw new RuntimeException('Missing list result');
    throw new RcListRedirect($args['yt_news_result']);
}

function rc_list_post(array $fields): string {
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=$_REQUEST=wp_slash($fields);
    add_filter('wp_redirect','rc_list_redirect');
    try {
        do_action('admin_post_'.$fields['action']);
        throw new RuntimeException('No list response');
    } catch (RcListRedirect $result) {
        return $result->getMessage();
    } finally {
        remove_filter('wp_redirect','rc_list_redirect');
        $_SERVER['REQUEST_METHOD']='GET';
        $_POST=$_REQUEST=[];
    }
}

function rc_list_feedback(): string {
    global $f;
    $_GET=['yt_news_result'=>'created'];
    ob_start();
    (new Admin($f))->list_page();
    $_GET=[];
    return wp_strip_all_tags(ob_get_clean());
}

function rc_list_totals(): array {
    global $wpdb,$prefix;
    $row=$wpdb->get_row("SELECT (SELECT COUNT(*) FROM {$prefix}lists), (SELECT COUNT(*) FROM {$prefix}purposes)",ARRAY_N);
    if (!$row || $wpdb->last_error!=='') throw new RuntimeException('List count failed');
    return array_map('intval',$row);
}

// On the fresh install use the first admin-created list for actual paired signup tests.
// Upgrades seed the same audience via the prior release's two separate operations.
if ($phase==='setup') {
    $form=rc_list_form();
    rc_check('First admin form offers setup and leaves both stores uninitialized on GET',
        is_admin() && has_action('admin_post_yt_news_create_list') && has_action('admin_post_yt_news_edit_list')
        && ($form['yt_news_setup_storage']??'')==='yes'
        && $p->list_storage()==='initialize' && $s->readiness()['reason']==='uninitialized'
        && get_option(YTNews\PurposeImport::STATE,false)===false && $f->lists()===[]);
    $first=array_replace($form,[
        'yt_news_title'=>'Één nieuwsbrief','yt_news_description'=>'Test',
        'notice'=>'Ik ontvang deze testbrief.','controller'=>'Test','locale'=>'nl'
    ]);
    rc_check('A stale form cannot silently initialize storage',
        rc_list_post(array_diff_key($first,['yt_news_setup_storage'=>true]))==='not_ready'
        && $p->list_storage()==='initialize' && $f->lists()===[]);
    $result=rc_list_post($first);
    rc_check('First admin save initializes both stores and creates one audience and notice',
        $result==='created' && $p->readiness()['ready'] && rc_list_totals()===[1,1]);
    rc_check('Saved list flags a missing site contact page',str_contains(rc_list_feedback(),'Settings → Contact'));
    return;
}

$people=rc_counts();
[$lists,$notices]=rc_list_totals();
$create=rc_list_form();
$fields=['controller','notice','locale'];
rc_check('List creation includes its first consent notice',isset($create['yt_news_request_key'])
    && !array_diff($fields,array_keys($create)) && !isset($create['confirm_label']));
$create=array_replace($create,[
    'yt_news_title'=>"Editor's weekly", 'yt_news_description'=>'Test weekly list',
    'controller'=>'Weekly & Co', 'notice'=>"Send me the weekly news.\r\nI can unsubscribe.", 'locale'=>'en'
]);
rc_check('Incomplete and invalid notice inputs leave no list or notice',
    rc_list_post(array_diff_key($create,array_flip($fields)))==='purpose_invalid'
    && rc_list_post(['notice'=>'<b>Invalid</b>']+$create)==='purpose_invalid'
    && rc_list_post(['controller'=>'']+$create)==='purpose_invalid'
    && rc_list_post(['locale'=>'xx']+$create)==='purpose_invalid'
    && rc_list_totals()===[$lists,$notices]);

// Make the notice insert affect zero rows. Avoid injecting database errors into the fixture logs.
$intercepted=false;
$skipNotice=static function(string $sql) use ($prefix,&$intercepted): string {
    if (str_starts_with(ltrim($sql),'INSERT INTO `'.$prefix.'purposes`')) {
        $intercepted=true;
        return 'SELECT 1 WHERE 0';
    }
    return $sql;
};
add_filter('query',$skipNotice,PHP_INT_MAX);
$failed=rc_list_post($create);
remove_filter('query',$skipNotice,PHP_INT_MAX);
rc_check('Failed first notice rolls back list creation', $intercepted && $failed==='purpose_write'
    && rc_list_totals()===[$lists,$notices]);

rc_check('One admin submission saves the new list and notice',rc_list_post($create)==='created'
    && rc_list_totals()===[$lists+1,$notices+1]);
rc_check('Ready site prompts a builder refresh after save',str_contains(rc_list_feedback(),'Reopen the YOOtheme builder'));
$id=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$prefix}lists WHERE request_key=%s",$create['yt_news_request_key']));
$history=$p->history($id);
rc_check('Forms immediately offers the saved list with the correct notice',
    (int)$f->list_detail($id)['purpose_version']===1 && count($history)===1 && (int)$history[0]['version']===1
    && $history[0]['notice']===str_replace("\r\n","\n",$create['notice']) && $history[0]['controller']===$create['controller']
    && isset(newsletter_options()["Editor's weekly (#$id, v1, en)"]));
rc_check('Repeated create is idempotent and changed notice conflicts',rc_list_post($create)==='created'
    && rc_list_post(['notice'=>'Something else.']+$create)==='request_conflict'
    && rc_list_totals()===[$lists+1,$notices+1] && $p->history($id)===$history);

$key=wp_generate_uuid4();
if ($f->create_list('Existing weekly','Old description',$key)!==true) throw new RuntimeException('Legacy setup failed');
$legacy=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$prefix}lists WHERE request_key=%s",$key));
rc_list_form(); // Capture the incomplete list action in the browser fixture.
$edit=rc_list_form($legacy);
rc_check('Edit offers inline consent for an older list absent from Forms',!array_diff($fields,array_keys($edit))
    && !isset($edit['confirm_label']) && !array_filter(newsletter_options(),static fn($v)=>str_starts_with($v,$legacy.':')));
$edit=array_replace($edit,[
    'yt_news_title'=>'Bestaande weekbrief','yt_news_description'=>'Bijgewerkt',
    'controller'=>'Redactie','notice'=>'Ik ontvang de weekbrief.','locale'=>'nl'
]);
$before=$f->list_detail($legacy);
$intercepted=false;
add_filter('query',$skipNotice,PHP_INT_MAX);
$failed=rc_list_post($edit);
remove_filter('query',$skipNotice,PHP_INT_MAX);
rc_check('Failed first notice leaves the existing list unchanged', $intercepted && $failed==='purpose_write'
    && $f->list_detail($legacy)===$before && $p->history($legacy)===[]);
rc_check('Save the first notice and labels in place on an existing list',rc_list_post($edit)==='edited'
    && $f->list_detail($legacy)['description']==='Bijgewerkt' && isset(newsletter_options()["Bestaande weekbrief (#$legacy, v1, nl)"])
    && rc_list_totals()===[$lists+2,$notices+2]);
$history=$p->history($legacy);
rc_check('A stale setup form cannot replace the first notice or labels',
    rc_list_post(['notice'=>'Changed','yt_news_title'=>'Wrong']+$edit)==='list_edit_stale'
    && $p->history($legacy)===$history && $f->list_detail($legacy)['title']==='Bestaande weekbrief');
$labels=rc_list_form($legacy);
$labelEdit=['yt_news_title'=>'Weekbrief','yt_news_description'=>'Bijgewerkt']+$labels;
rc_check('Later label edits preserve the notice and require confirmation',!array_intersect($fields,array_keys($labels))
    && isset($labels['confirm_label'])
    && rc_list_post(array_diff_key($labelEdit,['confirm_label'=>true]))==='list_edit_confirm'
    && rc_list_post($labelEdit)==='list_edited'
    && $f->list_detail($legacy)['title']==='Weekbrief' && $p->history($legacy)===$history);
rc_check('A forged initial notice cannot replace the current version',
    rc_list_post(['notice'=>'Changed','controller'=>'Editor','locale'=>'en']+rc_list_form($legacy))==='list_edit_stale'
    && $p->history($legacy)===$history);
$archivedKey=wp_generate_uuid4();
if ($f->create_list('Archive during setup','',$archivedKey)!==true) throw new RuntimeException('Archive setup failed');
$archived=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$prefix}lists WHERE request_key=%s",$archivedKey));
$pendingEdit=rc_list_form($archived);
rc_check('Archiving an unfinished list prevents an outstanding form from completing it',
    $f->archive_list($archived)===true
    && rc_list_post(['notice'=>'Archived','controller'=>'Weekly','locale'=>'en']+$pendingEdit)==='list_missing'
    && $f->list_detail($archived)['status']==='archived' && rc_list_totals()===[$lists+3,$notices+2]);
rc_check('List setup creates no subscribers, memberships, consent evidence or email',rc_counts()===$people
    && $GLOBALS['rc_mail_attempts']===0 && get_option(Foundation::STATE)['dispatch_inhibited']===true);
