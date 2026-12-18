<?php
declare(strict_types=1);
use YTNews\{Foundation as F,Access,RetentionHold,SuppressionKeys,Subscribers};
if(PHP_SAPI!=='cli'||!function_exists('test_user')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}
[$who,$list]=fixture_scope('first@example.invalid');
t('P05 nondefault prefix and Unicode label round trip',$foundation->list_detail($list)['title']==='Één nieuwsbrief'&&get_option('other_plugin_keep')==='preserve');
test_user(2);t('S01 ordinary role denied reads and writes',err($sub->search())==='not_ready'&&err($sub->suppress($who))==='not_ready'&&err($recovery->checkpoint())==='recovery_permission');
test_user(3);t('S02 activity grant has no subscriber or privacy privilege',Access::can(Access::ACTIVITY)&&err($sub->detail($who))==='not_ready'&&err($sub->privacy_export($who))==='not_ready');
test_user(1);
do_action('deactivate_yt-news/yt-news.php');do_action('activate_yt-news/yt-news.php');
t('P11 S24 reactivate preserves association and inhibits dispatch',get_option(F::STATE)['dispatch_inhibited']===true&&count($sub->detail($who)['members'])===1);
$state=get_option(F::STATE);update_option(F::STATE,array_replace($state,['schema'=>99]));
t('P10 newer schema denies writes',err($foundation->initialize())==='schema_version'&&err($sub->create('later@example.invalid'))==='not_ready'&&get_option(F::STATE)['schema']===99);
update_option(F::STATE,$state);
$other=connect_db($pre);
$lock='ytnews_'.substr(hash('sha256',DB_NAME.':'.$pre.'yt_news_lists'),0,48);
$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$lock));
t('P09 competing migration owner fails safely',err($foundation->initialize())==='lock'&&get_option(F::STATE)===$state);
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$lock));
$peer=new SuppressionKeys($other);
t('P07 A20 competing writer cannot add duplicate identity',$peer->acquire()&&err($sub->create('first@example.invalid'))==='marker_busy');
$peer->release();
$plan=$recovery->retirement();
t('P13 eligible inventory is redacted',is_array($plan)&&!str_contains(json_encode($plan),'first@')&&!isset($plan['checkpoint']));
t('P13 no backup attestation blocks execution',err($recovery->retirement($plan['confirmation'],false,true,true))==='retirement_confirmation');
$before=$recovery->checkpoint();
$race=false;
$inject=static function($sql)use(&$race,$pre,$who,$other){
    if(!$race&&str_starts_with($sql,"SELECT * FROM `{$pre}yt_news_subscribers` ORDER BY")){
        $race=true;
        if($other->update($pre.'yt_news_subscribers',['status'=>'suppressed'],['id'=>$who])!==1){throw new RuntimeException('fixture race setup');}
    }
    return $sql;
};
add_filter('query',$inject,5);
$blocked=$recovery->retirement($plan['confirmation'],true,true,true);remove_filter('query',$inject,5);
t('P13 competing suppression committed during plan recheck survives',$race&&err($blocked)==='retirement_ineligible'&&$sub->detail($who)['row']['status']==='suppressed');
t('S24 protected reset refused',err($recovery->reset($before['checkpoint'],true,true))==='reset_ineligible');
$other->close();
// New isolated store for transaction and retirement checks. No records from any other site are eligible.
site();initialize_all();[$who,$list]=fixture_scope('retire@example.invalid');
$before=$recovery->checkpoint();$plan=$recovery->retirement();
$fail=false;
$inject=static function($sql)use(&$fail,$pre){
    if(!$fail&&str_starts_with($sql,"DELETE FROM `{$pre}yt_news_subscribers`")){
        $fail=true;
        return "DELETE FROM `{$pre}deliberately_missing`";
    }
    return $sql;
};
add_filter('query',$inject,5);$result=$recovery->retirement($plan['confirmation'],true,true,true);remove_filter('query',$inject,5);
t('P08 failed middle delete rolls back previous deletes',$fail&&err($result)==='retirement_storage'&&$recovery->checkpoint()===$before&&count($sub->detail($who)['members'])===1);
t('P13 modified settings invalidate plan',update_option('yt_news_contact_page','12')&&err($recovery->retirement($plan['confirmation'],true,true,true))==='retirement_changed');
$plan=$recovery->retirement();$result=$recovery->retirement($plan['confirmation'],true,true,true);
t('P13 disposable fixtures retired with matching counts',is_array($result)&&$result['removed_rows']===array_sum($plan['table_rows'])&&F::retired());
$remaining=0;foreach(array_keys($plan['table_rows']) as $name){$n=$wpdb->get_var("SELECT COUNT(*) FROM `{$pre}{$name}`");if($n!=='0'){$remaining++;}}
t('P13 S24 all ten structures empty and unrelated option preserved',$remaining===0&&get_option('other_plugin_keep')==='preserve'&&get_option('yt_news_contact_page')===false);
do_action('deactivate_yt-news/yt-news.php');do_action('activate_yt-news/yt-news.php');
t('S24 retirement fence survives reactivation',F::retired()&&err($foundation->initialize())==='retired'&&get_option(F::STATE)['dispatch_inhibited']===true);
site();initialize_all();
