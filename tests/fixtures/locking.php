<?php
declare(strict_types=1);
use YTNews\{Foundation as F,Subscribers,PurposeImport,LocalConsent};
if(PHP_SAPI!=='cli'||!function_exists('test_user')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}
site();initialize_all();
// Connection 2 locks one row, signals acquisition with the first result and commits after expiry.
function held_until_expiry($table,$id,callable $exercise):array {
    global $pre,$runtime;
    if(!in_array($table,['local_consent','privacy_requests'],true)||!preg_match('/^[0-9a-f-]+$/D',(string)$id)){throw new RuntimeException('fixture lock target');}
    $db=new mysqli('127.0.0.1','root',trim(file_get_contents($runtime.'/test-password')),DB_NAME,35078);
    $name=$pre.'yt_news_'.$table;
    $until=gmdate('Y-m-d H:i:s',time()+2);
    if(!$db->query("UPDATE `$name` SET expires_at='$until' WHERE id='$id'")||$db->affected_rows!==1){throw new RuntimeException('fixture expiry setup');}
    $db->begin_transaction();
    if(!$db->multi_query("SELECT id FROM `$name` WHERE id='$id' FOR UPDATE; DO SLEEP(2.35); COMMIT")||$db->store_result()->num_rows!==1){throw new RuntimeException('fixture row lock');}
    $t=microtime(true);$r=$exercise();$duration=microtime(true)-$t;
    while($db->more_results()){$db->next_result();}$db->close();
    return [$duration>1.0&&gmdate('Y-m-d H:i:s')>=$until,err($r)];
}
[$who,$list]=fixture_scope('wait@example.invalid');$issue=$local->issue_confirmation($who,$list,1,true);
test_user(0);$token=$issue['confirmation_token'];$notice=$local->preview_confirmation($token);
[$waited,$result]=held_until_expiry('local_consent',$issue['intent'],fn()=>$local->redeem_confirmation($token,$notice['review']));
test_user(1);
t('A10 S07 token expires during InnoDB lock wait',$waited&&$result==='local_expired'&&!$local->inspect($who)['choices'][0]['fixture_granted']);
$privacy->action('create',$who);$rid=$privacy->inspect($who)['rows'][0]['id'];$privacy->action('verify',$who,$rid,true);
[$waited,$result]=held_until_expiry('privacy_requests',$rid,fn()=>$privacy->action('consume',$who,$rid));
t('A21 S21 expiring export does not survive request lock wait',$waited&&$result==='request_unavailable'&&$privacy->inspect($who)['rows'][0]['status']==='verified');
foreach(['rectify','erase'] as $kind){
    if($kind==='erase'){$sub->initialize_markers();$sub->suppress($who);}
    $privacy->action('create_'.$kind,$who);
    foreach($privacy->inspect($who)['rows'] as $row){if($row['kind']===$kind){$rid=$row['id'];break;}}
    $privacy->action('verify_'.$kind,$who,$rid,true);
    $op=$kind==='rectify'?fn()=>$privacy->rectify($who,$rid,'changed@example.invalid',true):fn()=>$sub->erase_synthetic($who,$rid,true);
    [$waited,$result]=held_until_expiry('privacy_requests',$rid,$op);
    t('S21 '.$kind.' denied after lock wait crosses deadline',$waited&&$result==='request_unavailable'&&subscriber_id('wait@example.invalid')===$who&&subscriber_id('changed@example.invalid')===null);
}
[$who,$list]=fixture_scope('concurrent@example.invalid');
$link=$local->issue_unsubscribe($who,$list)['unsubscribe_token'];
$token=$local->issue_confirmation($who,$list,1,true)['confirmation_token'];
$other=connect_db($pre);
$person=new Subscribers($other,new F($other));$concurrent=new LocalConsent($other,$person,new PurposeImport($other,$person));
test_user(0);$notice=$local->preview_confirmation($token);$winning=false;
$interleave=static function($sql)use($pre,$link,$concurrent,&$winning){
    if(!$winning&&str_starts_with($sql,"SELECT email,status FROM `{$pre}yt_news_subscribers`")&&str_ends_with($sql,'FOR UPDATE')){
        $winning=true;
        if(($concurrent->redeem_unsubscribe($link,'list')['state']??'')!=='withdrawn'){throw new RuntimeException('withdrawal setup');}
    }
    return $sql;
};
add_filter('query',$interleave,5);$result=$local->redeem_confirmation($token,$notice['review']);remove_filter('query',$interleave,5);
test_user(1);$view=$local->inspect($who);
t('A11 matching withdrawal wins before pending proof is locked',$winning&&is_wp_error($result)&&!$view['choices'][0]['fixture_granted']&&in_array('withdraw',array_column($view['history'],'kind'),true));
$other->close();

// Disconnect our own disposable writer during a delete. wpdb may retry it on another session.
site();initialize_all();[$who,$list]=fixture_scope('disconnect@example.invalid');
$plan=$recovery->retirement();$before=$recovery->checkpoint();
$old=$wpdb->get_var('SELECT CONNECTION_ID()');$peer=connect_db($pre);$disconnected=false;
$disconnect=static function($sql)use($pre,$old,$peer,&$disconnected){
    if(!$disconnected&&str_starts_with($sql,"DELETE FROM `{$pre}yt_news_subscribers`")){
        $disconnected=true;
        if(!ctype_digit((string)$old)||$peer->query('KILL CONNECTION '.(int)$old)===false){throw new RuntimeException('fixture disconnect');}
    }
    return $sql;
};
add_filter('query',$disconnect,5);
$interrupted=$recovery->retirement($plan['confirmation'],true,true,true);
remove_filter('query',$disconnect,5);$peer->close();
t('P08 P13 session change prevents a replayed delete after disconnect',$disconnected&&is_wp_error($interrupted)&&$wpdb->get_var('SELECT CONNECTION_ID()')!==$old&&$recovery->checkpoint()===$before&&subscriber_id('disconnect@example.invalid')===$who);
$proof=$recovery->checkpoint();$reset=$recovery->reset($proof['checkpoint'],true,true);
t('P13 offline fixture reset retains budget and logs a single audit entry',is_int($reset)&&$reset>0&&subscriber_id('disconnect@example.invalid')===null&&(int)$wpdb->get_var("SELECT COUNT(*) FROM `{$pre}yt_news_privacy_audit` WHERE action='fixture_reset'")===1&&(int)$wpdb->get_var("SELECT COUNT(*) FROM `{$pre}yt_news_request_budget`")===1);
