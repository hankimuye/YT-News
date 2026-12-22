<?php
declare(strict_types=1);
use YTNews\{Foundation as F,RetentionHold as H,RetentionPolicy as R,DiagnosticsAdmin,SuppressionKeys,Subscribers,Recovery,LocalConsent};
if(PHP_SAPI!=='cli'||!function_exists('test_user')||getenv('YT_NEWS_DISPOSABLE')!=='yes'){exit(2);}
site();initialize_all();
[$who,$list]=fixture_scope('minimize@example.invalid');
[$another,$otherList]=fixture_scope('separate@example.invalid');
$request=static function($id,$kind)use($privacy){
    $suffix=$kind==='export'?'':'_'.$kind;
    $created=$privacy->action('create'.$suffix,$id);
    if(is_wp_error($created)){throw new RuntimeException('Request creation '.err($created));}
    foreach($privacy->inspect($id)['rows'] as $row){
        if($row['kind']===$kind&&$row['status']==='pending'){return $row['id'];}
    }
    throw new RuntimeException('No pending request');
};
$rid=$request($who,'export');
t('A21 unverified export denied',err($privacy->action('consume',$who,$rid))==='request_verify');
t('S03 wrong subject denied',err($privacy->action('verify',$another,$rid,true))==='request_unavailable');
$grants[4]=$grants[1];test_user(4);
t('S03 second administrator denied access to request',err($privacy->action('verify',$who,$rid,true))==='request_unavailable');
test_user(1);
t('A21 simulated identity attested explicitly',err($privacy->action('verify',$who,$rid,false))==='request_verify'&&is_array($privacy->action('verify',$who,$rid,true)));
$r=$privacy->action('consume',$who,$rid);
t('A21 S21 once-only retrieval',is_array($r)&&err($privacy->action('consume',$who,$rid))==='request_unavailable');
$export=$sub->privacy_export($who,$r['key']);$json=json_encode($export);
t('A21 P15 export scoped and redacted',is_array($export)&&count($export['list_associations'])===1&&!str_contains($json,'separate@')&&!str_contains($json,$r['key'])&&!str_contains($json,'token_digest')&&!$export['delivery_eligible']&&$export['consent_evidence']===[]);
t('A21 export key mismatch blocked',err($sub->privacy_export($another,$r['key']))==='privacy_read');
$rid=$request($another,'rectify');$privacy->action('verify_rectify',$another,$rid,true);
$failed=false;
$inject=static function($sql)use($pre,&$failed){
    if(!$failed&&str_starts_with($sql,"INSERT INTO `{$pre}yt_news_privacy_audit`")){
        $failed=true;return "INSERT INTO `{$pre}deliberately_missing` (id) VALUES (0)";
    }
    return $sql;
};
add_filter('query',$inject,5);
$bad=$privacy->rectify($another,$rid,'corrected@example.invalid',true);
remove_filter('query',$inject,5);
t('P08 A22 audit insert failure rolls back correction',$failed&&err($bad)==='audit_unavailable'&&subscriber_id('corrected@example.invalid')===null&&$sub->detail($another)['row']['status']==='unverified');
$corrected=$privacy->rectify($another,$rid,'corrected@example.invalid',true);
t('A22 S21 old identity blocked and no list/consent transferred',is_array($corrected)&&$sub->detail($another)['row']['status']==='suppressed'&&$sub->detail($corrected['id'])['row']['status']==='unverified'&&$sub->detail($corrected['id'])['members']===[]&&$local->inspect($corrected['id'])['history']===[]);
t('A23 private synthetic key initialization',$sub->initialize_markers()===true&&$sub->marker_status()==='ready');
t('A23 protected address cannot be re-added',$sub->suppress($who)===true&&err($sub->create('MINIMIZE@example.invalid'))==='subscriber_suppressed');
$rid=$request($who,'erase');
t('S21 erasure before verification denied',err($sub->erase_synthetic($who,$rid,true))==='request_unavailable');
$privacy->action('verify_erase',$who,$rid,true);
t('S22 site hold vetoes verified erasure',H::change($wpdb,'active','new',true)===true&&err($sub->erase_synthetic($who,$rid,true))==='retention_hold');
t('S22 scoped hold remains after site release',H::change_subject($wpdb,$who,true,'new',true)===true&&H::change($wpdb,'inactive',H::state($wpdb)['revision'],true)===true&&err($sub->erase_synthetic($who,$rid,true))==='subject_hold');
t('A23 erase after hold release',H::change_subject($wpdb,$who,false,H::subjects($wpdb)['revision'],true)===true&&$sub->erase_synthetic($who,$rid,true)===true);
$export=$sub->privacy_export($who);
t('A23 email and memberships removed, marker retained',$export['subscriber']['email']===null&&$export['list_associations']===[]&&$export['suppression_marker_kind']==='keyed_v1'&&!str_contains(json_encode($export),'minimize@'));
t('A23 folded variant of erased identity blocked',err($sub->create('MINIMIZE@example.invalid'))==='subscriber_suppressed');
$old=R::read($wpdb);$values=$old['values'];$values['pending_days']=7;
t('A24 earlier review policy persisted with journal',R::change($wpdb,$values,$old['revision'],true)===true&&R::read($wpdb)['values']===$values);
t('A24 S22 stale policy rejected',err(R::change($wpdb,$values,$old['revision'],true))==='policy_changed');
$rid=$request($corrected['id'],'export');
$wpdb->update($pre.'yt_news_privacy_requests',['expires_at'=>'2020-01-01 00:00:00'],['id'=>$rid]);
t('A24 S21 expired proof denied and cleanup idempotent',err($privacy->action('verify',$corrected['id'],$rid,true))==='request_unavailable'&&$privacy->close_expired()===1&&$privacy->close_expired()===0);
$diag=new DiagnosticsAdmin($wpdb,$foundation,$sub,$purpose);
$stats=(new ReflectionMethod($diag,'report'))->invoke($diag)['checks'];
t('P15 diagnostics show no stored mailboxes or tokens',!str_contains(json_encode($stats),'@')&&$stats['dispatch_inhibited']==='ready'&&$stats['erased_memberships']==='ready'&&$stats['test_consent_isolated']==='ready');
$journal=$wpdb->get_results("SELECT * FROM `{$pre}yt_news_privacy_audit`",ARRAY_A);
t('S20 redacted privacy journal',count($journal)>=7&&!str_contains(json_encode($journal),'@')&&!str_contains(json_encode($journal),$who)&&!str_contains(json_encode($journal),'digest'));
$before=$recovery->checkpoint();
t('P13 erased history bars retirement',!$before['fixture_reset_eligible']&&err($recovery->retirement())==='retirement_ineligible');
// Round trip the generated fixture into a separate database, with a matching site prefix.
// The original DB, SQL credentials and key content stay outside the saved evidence.
$origin=$wpdb;
$restore='m01_restore_'.bin2hex(random_bytes(6));
if(!$origin->query("CREATE DATABASE `$restore`")){throw new RuntimeException('fixture database creation failed');}
$tables=array_merge(['options'],array_keys($before['counts']));
$dump=[];
foreach($tables as $suffix){
    $tab=$pre.$suffix;
    $dump[$tab]=[$origin->get_row("SHOW CREATE TABLE `$tab`",ARRAY_N)[1],$origin->get_results("SELECT * FROM `$tab`",ARRAY_A)];
}
$wpdb=connect_db($pre);$wpdb->select($restore);
t('S22 recovery targets a distinct disposable schema',$wpdb->get_var('SELECT DATABASE()')===$restore);
foreach($dump as $tab=>[$sql,$rows]){
    if(!$wpdb->query($sql)){throw new RuntimeException('fixture restoration failed');}
    foreach($rows as $record){if($wpdb->insert($tab,$record)!==1){throw new RuntimeException('fixture data restore failed');}}
}
unset($dump);
$foundation=new F($wpdb);$sub=new Subscribers($wpdb,$foundation);$purpose=new YTNews\PurposeImport($wpdb,$sub);
$local=new LocalConsent($wpdb,$sub,$purpose);$recovery=new Recovery($wpdb,$foundation,$sub,$purpose);
$location=$hostbase.'/'.$sub->marker_backup_location();$backup=$hostbase.'/test-key.backup';
if(!rename($location,$backup)){throw new RuntimeException('isolating fixture key failed');}
t('S22 missing restore key blocks checkpoint and admission',err($recovery->checkpoint())==='recovery_storage'&&err($sub->create('MINIMIZE@example.invalid'))==='marker_storage');
file_put_contents($location,bin2hex(random_bytes(32)));chmod($location,0600);
t('S22 mismatched key blocks admission',err($sub->create('minimize@example.invalid'))==='marker_storage');
if(!rename($backup,$location)){throw new RuntimeException('fixture key restore failed');}
t('S22 restored data and correct key reproduce identical checkpoint',$before===$recovery->checkpoint());
t('A23 S22 restore preserves erasure and block',err($sub->create('MINIMIZE@example.invalid'))==='subscriber_suppressed'&&err($sub->create('separate@example.invalid'))==='subscriber_suppressed'&&get_option(F::STATE)['dispatch_inhibited']===true);
$origin->close();$wpdb->close();
